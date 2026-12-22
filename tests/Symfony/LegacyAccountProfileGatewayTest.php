<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\Tests\Fixtures\RecordedIdentityWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

final class LegacyAccountProfileGatewayTest extends TestCase
{
    use RecordedIdentityWorker;

    /** @return iterable<string, array{array<string, mixed>, bool, bool, string}> worker result, ok, revoked, outcome */
    public static function logouts(): iterable
    {
        yield 'revoked' => [['status' => 'ok', 'revoked' => true], true, true, AuditEvent::SUCCEEDED];
        yield 'not revoked' => [['status' => 'ok', 'revoked' => false], true, false, AuditEvent::FAILED];
        yield 'worker failure' => [['status' => 'failed'], false, false, AuditEvent::FAILED];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('logouts')]
    public function testEveryLogoutEverywhereIsAudited(array $result, bool $ok, bool $revoked, string $outcome): void
    {
        $this->answer = $result;
        $this->processOk = $ok;

        self::assertSame($revoked, $this->gateway()->logoutEverywhere(19));
        self::assertSame([['account_profile.logout_everywhere', '19', $outcome]], $this->events);
        self::assertSame([[19, AuditEvent::ALLOWED]], $this->decisions);
    }

    /** @return iterable<string, array{bool, int, string}> whether the database refuses to forget the browser, remembered logins left, the session's account */
    public static function endedSessions(): iterable
    {
        yield 'browser forgotten' => [false, 0, ''];
        yield 'refused by the database' => [true, 1, '19'];
    }

    /**
     * The worker has ended every session by the time the browser's own is
     * discarded, so a failure there does not make the logout a failed one.
     */
    #[DataProvider('endedSessions')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALogoutEverywhereAlsoEndsTheSessionOfThisBrowser(bool $refused, int $left, string $account): void
    {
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

        self::assertTrue($this->gateway()->logoutEverywhere(19));
        // The worker does not resume the session it is ending; it is given the credential to compare.
        self::assertSame(['', ['credential' => 'credential-example']], [$this->commands[0]['session_id'], $this->commands[0]['payload']]);
        self::assertSame([['account_profile.logout_everywhere', '19', AuditEvent::SUCCEEDED]], $this->events);
        self::assertSame($left, (int) $database->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn());
        self::assertSame($account, (string) ($_SESSION['sess_user_id'] ?? ''));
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

    /**
     * @param \Closure(LegacyAccountProfileGateway): void $write
     * @param array<string, mixed> $payload
     */
    #[DataProvider('writes')]
    public function testAWriteIsOneAuditedCommandForTheAccountItself(\Closure $write, string $action, array $payload): void
    {
        $write($this->gateway());
        self::assertSame([['script' => 'legacy-account-profile.php', 'actor' => 19, 'action' => $action, 'database' => 'main', 'session_id' => '', 'session_path' => '', 'server' => [], 'payload' => $payload]], $this->commands);
        self::assertSame([['account_profile.' . $action, '19', AuditEvent::SUCCEEDED]], $this->events);

        // A browser whose session has ended starts no worker, and the attempt is audited.
        $this->browserRequest();
        $error = $this->failure(fn() => $write($this->gateway()));
        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame('Account session is unavailable.', $error->getMessage());
        self::assertCount(1, $this->commands);
        self::assertSame(['account_profile.' . $action, '19', AuditEvent::FAILED], $this->events[1]);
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

    /**
     * @param \Closure(LegacyAccountProfileGateway): void $write
     * @param array<string, int> $parameters
     */
    #[DataProvider('invalidWrites')]
    public function testAnInvalidWriteNeverReachesTheWorker(\Closure $write, string $message, ?string $field, array $parameters): void
    {
        $error = $this->failure(fn() => $write($this->gateway()));
        self::assertInstanceOf(AccountProfileRejected::class, $error);
        self::assertSame([$message, $field, $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        self::assertSame([], $this->commands);
        self::assertSame([], $this->events);
    }

    public function testTheWorkersRefusalIsKeptApartFromItsFailure(): void
    {
        $reset = fn() => $this->gateway()->resetAll(19, 'general');
        $this->answer = ['status' => 'rejected', 'message' => 'Use at most %max%.', 'field' => 'full_name', 'parameters' => ['%max%' => 3]];
        $error = $this->failure($reset);
        self::assertInstanceOf(AccountProfileRejected::class, $error);
        self::assertSame(['Use at most %max%.', 'full_name', ['%max%' => 3]], [$error->getMessage(), $error->field, $error->parameters]);

        $this->answer = ['status' => 'rejected'];
        self::assertSame('Invalid profile settings.', $this->failure($reset)->getMessage());

        $this->answer = ['status' => 'conflict', 'message' => 'private detail'];
        $error = $this->failure($reset);
        self::assertNotInstanceOf(AccountProfileRejected::class, $error);
        self::assertSame('Account profile worker failed.', $error->getMessage());
        self::assertSame([AuditEvent::DENIED, AuditEvent::DENIED, AuditEvent::FAILED], array_column($this->events, 2));
    }

    /** Only a plugin's tab runs in the account's session; the General tab is a plain read. */
    public function testThePluginTabsAreReadInTheAccountsOwnSession(): void
    {
        $this->browserRequest();
        $this->answer += ['user_id' => 19, 'username' => 'alice', 'tabs' => ['general' => 'General', 'notify' => 'Notifications'], 'current_tab' => 'general'];
        $state = $this->gateway()->find(19, 'general', false);
        self::assertSame([19, 'alice', 'general'], [$state->userId, $state->username, $state->currentTab]);
        self::assertSame(['web', '', 'off'], [$this->commands[0]['database'], $this->commands[0]['session_id'], $this->commands[0]['server']['HTTPS']]);
        self::assertSame(['tab' => 'general', 'https' => false], $this->commands[0]['payload']);

        self::assertSame('Account session is unavailable.', $this->failure(fn() => $this->gateway()->find(19, 'notify', true))->getMessage());
        self::assertCount(1, $this->commands);
        self::assertSame([], $this->events);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGatewayVerifiesRandomizedPageTokensFromSharedSessionWithoutLeavingSessionActive(): void
    {
        $randomizedHttpsToken = '';
        $this->browserSession(static function () use (&$randomizedHttpsToken): void {
            $_SESSION['sess_user_id'] = 19;
            $randomizedHttpsToken = new CsrfTokenManager(new UriSafeTokenGenerator(), new NativeSessionTokenStorage(), 'https-')->getToken('kadupul_page')->getValue();
        });
        self::assertSame(PHP_SESSION_NONE, session_status());
        $gateway = $this->gateway();

        self::assertTrue($gateway->verifyPageToken($randomizedHttpsToken, true));
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertFalse($gateway->verifyPageToken($randomizedHttpsToken, false));
        self::assertFalse($gateway->verifyPageToken('wrong-token', true));
        self::assertFalse($gateway->verifyPageToken('', true));
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    /** Without a session there is no token to match, whatever the browser sends. */
    public function testNoPageTokenIsValidWithoutASession(): void
    {
        $this->browserRequest(['Cacti' => str_repeat('a', 32)]);
        foreach (['', 'any-token'] as $token) {
            self::assertFalse($this->gateway()->verifyPageToken($token, true));
        }
    }

    private function gateway(): LegacyAccountProfileGateway
    {
        return new LegacyAccountProfileGateway($this->worker(), $this->session());
    }
}
