<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Tests\Fixtures\RecordedIdentityWorker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

abstract class LegacyAccountProfileGatewayFixture extends TestCase
{
    use RecordedIdentityWorker;

    /** @return iterable<string, array{array<string, mixed>, bool, bool, string}> worker result, ok, revoked, outcome */
    public static function logouts(): iterable
    {
        yield 'revoked' => [['status' => 'ok', 'revoked' => true], true, true, AuditEvent::SUCCEEDED];
        yield 'not revoked' => [['status' => 'ok', 'revoked' => false], true, false, AuditEvent::FAILED];
        yield 'worker failure' => [['status' => 'failed'], false, false, AuditEvent::FAILED];
    }

    /** @return iterable<string, array{array<string, mixed>, bool, bool}> worker answer, whether it ended well, revoked */
    public static function revocations(): iterable
    {
        foreach (self::logouts() as $name => [$result, $ok, $revoked]) {
            yield $name => [$result, $ok, $revoked];
        }
    }

    /** @return iterable<string, array{bool, int, string}> whether the database refuses to forget the browser, remembered logins left, the session's account */
    public static function endedSessions(): iterable
    {
        yield 'browser forgotten' => [false, 0, ''];
        yield 'refused by the database' => [true, 1, '19'];
    }

    /** @return iterable<string, array{\Closure(LegacyAccountProfileGateway): void, string, array<string, mixed>}> write, action, payload */
    public static function writes(): iterable
    {
        $name = str_repeat('é', 100);
        yield 'save' => [static fn($gateway) => $gateway->save(19, 'general', $name, 'alice@example.test', ['a' => 'b']), 'save',
            ['tab' => 'general', 'full_name' => $name, 'email_address' => 'alice@example.test', 'settings' => ['a' => 'b']]];
        yield 'save without an address' => [static fn($gateway) => $gateway->save(19, 'notify', 'Alice', '', []), 'save', ['tab' => 'notify', 'full_name' => 'Alice', 'email_address' => '', 'settings' => []]];
        yield 'reset all' => [static fn($gateway) => $gateway->resetAll(19, 'notify'), 'reset_all', ['tab' => 'notify']];
        yield 'reset one' => [static fn($gateway) => $gateway->resetSetting(19, 'general', 'selected_theme'), 'reset_setting', ['tab' => 'general', 'name' => 'selected_theme']];
        yield 'update one' => [static fn($gateway) => $gateway->updateSetting(19, 'general', 'selected_theme', 'dark'), 'update_setting', ['tab' => 'general', 'name' => 'selected_theme', 'value' => 'dark']];
    }

    /** @return iterable<string, array{\Closure(LegacyAccountProfileGateway): void, string, ?string, array<string, int>}> write, message, field, parameters */
    public static function invalidWrites(): iterable
    {
        yield 'long name' => [static fn($gateway) => $gateway->save(19, 'general', str_repeat('é', 101), '', []), 'Full Name must not exceed %max% characters.', 'full_name', ['%max%' => 100]];
        yield 'long address' => [static fn($gateway) => $gateway->save(19, 'general', '', str_repeat('a', 129), []), 'Email Address must not exceed %max% characters.', 'email_address', ['%max%' => 128]];
        yield 'malformed address' => [static fn($gateway) => $gateway->save(19, 'general', '', 'alice', []), 'Enter a valid Email Address.', 'email_address', []];
        // The credential generation is what ends a session when a password changes, so no form may set or clear it.
        foreach (['empty' => '', 'credential generation' => 'auth_credential_generation', 'long' => str_repeat('a', 65), 'markup' => 'a<b', 'line end' => "theme\n"] as $case => $name) {
            yield 'reset of a setting: ' . $case => [static fn($gateway) => $gateway->resetSetting(19, 'general', $name), 'Invalid user setting.', null, []];
            yield 'update of a setting: ' . $case => [static fn($gateway) => $gateway->updateSetting(19, 'general', $name, 'x'), 'Invalid user setting.', null, []];
        }
    }

    protected function gateway(): LegacyAccountProfileGateway
    {
        return new LegacyAccountProfileGateway($this->worker(), $this->session());
    }
}

pest()->extend(LegacyAccountProfileGatewayFixture::class);

dataset('logouts', LegacyAccountProfileGatewayFixture::logouts(...));

dataset('revocations', LegacyAccountProfileGatewayFixture::revocations(...));

dataset('ended sessions', LegacyAccountProfileGatewayFixture::endedSessions(...));

dataset('writes', LegacyAccountProfileGatewayFixture::writes(...));

dataset('invalid writes', LegacyAccountProfileGatewayFixture::invalidWrites(...));

/** @param array<string, mixed> $result */
test('every logout everywhere is audited', function (array $result, bool $ok, bool $revoked, string $outcome): void {
    $this->answer = $result;
    $this->processOk = $ok;

    expect($this->gateway()->logoutEverywhere(19))->toBe($revoked);
    expect($this->events)->toBe([['account_profile.logout_everywhere', '19', $outcome]]);
    expect($this->decisions)->toBe([[19, AuditEvent::ALLOWED]]);
})->with('logouts');

/** @param array<string, mixed> $result */
test('only a confirmed revocation ends the browsers own session', function (array $result, bool $ok, bool $revoked): void {
    \Kadupul\Tests\isolated(function () use ($result, $ok, $revoked): void {
        $directory = (string) realpath(sys_get_temp_dir()) . '/logout-everywhere-' . bin2hex(random_bytes(8));
        expect(mkdir($directory, 0700))->toBeTrue();
        try {
            session_save_path($directory);
            session_name('Cacti');
            session_start(['use_cookies' => false]);
            $credential = str_repeat('c', 64);
            $_SESSION = [
                'cacti_cwd' => '/srv/kadupul',
                'sess_user_id' => 19,
                'sess_user_credential' => $credential,
                'sess_remember_token' => ['user_id' => 19, 'hash' => hash('sha512', 'remembered')],
            ];
            $stored = $_SESSION;
            $file = $directory . '/sess_' . session_id();
            $_COOKIE = ['Cacti' => (string) session_id(), 'cacti_remembers' => '19,0,remembered'];
            session_write_close();

            $pdo = new \PDO('sqlite::memory:');
            $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT);
                CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT);
                INSERT INTO user_auth_cache VALUES (19, '" . hash('sha512', 'remembered') . "'), (19, 'another browser')");
            $database = $this->createStub(DatabaseConnection::class);
            $database->method('get')->willReturn($pdo);
            $configuration = $this->createStub(LegacyConfiguration::class);
            $configuration->method('values')->willReturn(['session_name' => 'Cacti', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '', 'root' => '/srv/kadupul']);
            $requests = new RequestStack();
            $requests->push(Request::create('https://example.test/account/profile/logout-everywhere', 'POST', [], $_COOKIE));
            $session = new SharedSession($requests, $configuration, new ReadOnlyDatabaseSessionHandler($database), $database);
            $commands = [];
            $runner = $this->createStub(LegacyWorkerRunner::class);
            $runner->method('run')->willReturnCallback(static function (mixed ...$arguments) use (&$commands, $result, $ok): array {
                $commands[] = json_encode($arguments, JSON_THROW_ON_ERROR);

                return ['output' => '', 'errors' => '', 'ok' => $ok, 'result' => $result];
            });
            $gateway = new LegacyAccountProfileGateway(new LegacyIdentityWorker($runner, $this->createStub(AuditTrail::class), $session, $requests), $session);

            expect($gateway->logoutEverywhere(19))->toBe($revoked);

            // The worker compares the session's own credential, so it has to be told which one that is.
            expect($commands)->toHaveCount(1);
            expect($commands[0])->toContain($credential);
            expect(is_file($file))->toBe(!$revoked);
            expect($_SESSION)->toBe($revoked ? [] : $stored);
            expect(isset($_COOKIE['cacti_remembers']))->toBe(!$revoked);
            expect($requests->getCurrentRequest()?->cookies->has('cacti_remembers'))->toBe(!$revoked);
            expect((int) $pdo->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn())->toBe($revoked ? 1 : 2);
            expect(session_status())->toBe(PHP_SESSION_NONE);
        } finally {
            $_COOKIE = [];
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    });
})->with('revocations');

/**
 * The worker has ended every session by the time the browser's own is
 * discarded, so a failure there does not make the logout a failed one.
 */
test('a logout everywhere also ends the session of this browser', function (bool $refused, int $left, string $account): void {
    \Kadupul\Tests\isolated(function () use ($refused, $left, $account): void {
        $database = $this->sessionDatabase();
        $database->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT)');
        $database->exec("INSERT INTO user_auth_cache VALUES (19, 'remembered-example')");
        if ($refused) {
            $database->exec("CREATE TRIGGER refusal BEFORE DELETE ON user_auth_cache BEGIN SELECT RAISE(ABORT, 'refused'); END");
        }
        $this->browserSession(static function (): void {
            $_SESSION['sess_user_id'] = 19;
            $_SESSION['sess_user_credential'] = 'credential-example';
            $_SESSION['sess_remember_token'] = ['user_id' => 19, 'hash' => 'remembered-example'];
        });
        $this->answer['revoked'] = true;

        expect($this->gateway()->logoutEverywhere(19))->toBeTrue();
        // The worker does not resume the session it is ending; it is given the credential to compare.
        expect([$this->commands[0]['session_id'], $this->commands[0]['payload']])->toBe(['', ['credential' => 'credential-example']]);
        expect($this->events)->toBe([['account_profile.logout_everywhere', '19', AuditEvent::SUCCEEDED]]);
        expect((int) $database->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn())->toBe($left);
        expect((string) ($_SESSION['sess_user_id'] ?? ''))->toBe($account);
    });
})->with('ended sessions');

/**
 * @param \Closure(LegacyAccountProfileGateway): void $write
 * @param array<string, mixed> $payload
 */
test('a write is one audited command for the account itself', function (\Closure $write, string $action, array $payload): void {
    $write($this->gateway());
    expect($this->commands)->toBe([['script' => 'legacy-account-profile.php', 'actor' => 19, 'action' => $action, 'database' => 'main', 'session_id' => '', 'session_path' => '', 'server' => [], 'payload' => $payload]]);
    expect($this->events)->toBe([['account_profile.' . $action, '19', AuditEvent::SUCCEEDED]]);

    // A browser whose session has ended starts no worker, and the attempt is audited.
    $this->browserRequest();
    $error = $this->failure(fn() => $write($this->gateway()));
    expect($error)->toBeInstanceOf(\RuntimeException::class);
    expect($error->getMessage())->toBe('Account session is unavailable.');
    expect($this->commands)->toHaveCount(1);
    expect($this->events[1])->toBe(['account_profile.' . $action, '19', AuditEvent::FAILED]);
})->with('writes');

/**
 * @param \Closure(LegacyAccountProfileGateway): void $write
 * @param array<string, int> $parameters
 */
test('an invalid write never reaches the worker', function (\Closure $write, string $message, ?string $field, array $parameters): void {
    $error = $this->failure(fn() => $write($this->gateway()));
    expect($error)->toBeInstanceOf(AccountProfileRejected::class);
    expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, $field, $parameters]);
    expect($this->commands)->toBe([]);
    expect($this->events)->toBe([]);
})->with('invalid writes');

test('the workers refusal is kept apart from its failure', function (): void {
    $reset = fn() => $this->gateway()->resetAll(19, 'general');
    $this->answer = ['status' => 'rejected', 'message' => 'Use at most %max%.', 'field' => 'full_name', 'parameters' => ['%max%' => 3]];
    $error = $this->failure($reset);
    expect($error)->toBeInstanceOf(AccountProfileRejected::class);
    expect([$error->getMessage(), $error->field, $error->parameters])->toBe(['Use at most %max%.', 'full_name', ['%max%' => 3]]);

    $this->answer = ['status' => 'rejected'];
    expect($this->failure($reset)->getMessage())->toBe('Invalid profile settings.');

    $this->answer = ['status' => 'conflict', 'message' => 'private detail'];
    $error = $this->failure($reset);
    self::assertNotInstanceOf(AccountProfileRejected::class, $error);
    expect($error->getMessage())->toBe('Account profile worker failed.');
    expect(array_column($this->events, 2))->toBe([AuditEvent::DENIED, AuditEvent::DENIED, AuditEvent::FAILED]);
});

/** Only a plugin's tab runs in the account's session; the General tab is a plain read. */
test('the plugin tabs are read in the accounts own session', function (): void {
    $this->browserRequest();
    $this->answer += ['user_id' => 19, 'username' => 'alice', 'tabs' => ['general' => 'General', 'notify' => 'Notifications'], 'current_tab' => 'general'];
    $state = $this->gateway()->find(19, 'general', false);
    expect([$state->userId, $state->username, $state->currentTab])->toBe([19, 'alice', 'general']);
    expect([$this->commands[0]['database'], $this->commands[0]['session_id'], $this->commands[0]['server']['HTTPS']])->toBe(['web', '', 'off']);
    expect($this->commands[0]['payload'])->toBe(['tab' => 'general', 'https' => false]);

    expect($this->failure(fn() => $this->gateway()->find(19, 'notify', true))->getMessage())->toBe('Account session is unavailable.');
    expect($this->commands)->toHaveCount(1);
    expect($this->events)->toBe([]);
});

test('gateway verifies randomized page tokens from shared session without leaving session active', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $randomizedHttpsToken = '';
        $this->browserSession(static function () use (&$randomizedHttpsToken): void {
            $_SESSION['sess_user_id'] = 19;
            $randomizedHttpsToken = new CsrfTokenManager(new UriSafeTokenGenerator(), new NativeSessionTokenStorage(), 'https-')->getToken('kadupul_page')->getValue();
        });
        expect(session_status())->toBe(PHP_SESSION_NONE);
        $gateway = $this->gateway();

        expect($gateway->verifyPageToken($randomizedHttpsToken, true))->toBeTrue();
        expect(session_status())->toBe(PHP_SESSION_NONE);
        expect($gateway->verifyPageToken($randomizedHttpsToken, false))->toBeFalse();
        expect($gateway->verifyPageToken('wrong-token', true))->toBeFalse();
        expect($gateway->verifyPageToken('', true))->toBeFalse();
        expect(session_status())->toBe(PHP_SESSION_NONE);
    });
});

/** Without a session there is no token to match, whatever the browser sends. */
test('no page token is valid without a session', function (): void {
    $this->browserRequest(['Cacti' => str_repeat('a', 32)]);
    foreach (['', 'any-token'] as $token) {
        expect($this->gateway()->verifyPageToken($token, true))->toBeFalse();
    }
});
