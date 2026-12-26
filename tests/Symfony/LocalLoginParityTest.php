<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Tests\Fixtures\LegacyLoginParity;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/LegacyLoginParity.php';

/**
 * The ADR 0010 parity matrix for the local login method (auth_method 1) and the
 * remembered login, pinned against the legacy code as it is today. Each request
 * goes over HTTP to the real auth_login.php or include/auth.php running under
 * `php -S` against a throwaway MariaDB schema built from cacti.sql, so a Symfony
 * authenticator can later be held to the same response, user_log row, AUTH log
 * line, session keys, lockout counters and timing floor.
 *
 * Some pinned results look wrong; their test names say so. They are recorded,
 * not endorsed, so that the replacement changes them on purpose or not at all.
 */
abstract class LocalLoginParityFixture extends TestCase
{
    use LegacyLoginParity;

    protected const string USER = 'parity-user';

    // Obviously fake fixture credential; never a real secret.
    protected const string PASSWORD = 'Parity-Fixture-Only-1!';

    protected const int USER_ID = 10;

    protected const int GUEST_ID = 3;

    protected function setUp(): void
    {
        $this->bootLegacyLogin('local_login_parity', ['settings', 'settings_user', 'user_auth', 'user_auth_cache', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_log'], [
            'auth_method' => '1',
            'auth_cache_enabled' => 'on',
            'guest_user' => '0',
            'user_template' => '0',
            'secpass_lockfailed' => '3',
            'secpass_unlocktime' => '15',
            'secpass_forceold' => '',
            'secpass_minlen' => '8',
            'secpass_expireaccount' => '0',
            'log_destination' => '1',
            'log_verbosity' => '2',
            'ldap_tls_certificate' => '2',
        ]);
        $this->database->insert('user_auth', ['id' => self::USER_ID, 'username' => self::USER, 'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT), 'realm' => 0, 'login_opts' => 3, 'must_change_password' => '', 'password_change' => 'on', 'enabled' => 'on']);
        $this->database->insert('user_auth_realm', ['user_id' => self::USER_ID, 'realm_id' => 7]);
        // The guest row cacti.sql ships, disabled as shipped.
        $this->database->insert('user_auth', ['id' => self::GUEST_ID, 'username' => 'guest', 'password' => '', 'realm' => 0, 'login_opts' => 3, 'enabled' => '']);
        $this->database->insert('user_auth_realm', ['user_id' => self::GUEST_ID, 'realm_id' => 7]);
    }

    protected function tearDown(): void
    {
        $this->tearDownLegacyLogin();
    }

    /**
     * @param array<string, string> $extra
     * @return array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>, elapsed_ms: int}
     */
    protected function login(string $username, string $password, array $extra = []): array
    {
        // csrf_check() is replaced in the router; the field must still be present.
        return $this->request('/auth_login.php', ['__csrf_magic' => 'fixture', 'action' => 'login','login_username' => $username, 'login_password' => $password, 'realm' => '0'] + $extra);
    }

    /** @return array{failed_attempts: int, locked: string, must_change_password: string} */
    protected function account(int $id = self::USER_ID): array
    {
        $row = $this->database->fetchAssociative('SELECT failed_attempts, locked, must_change_password FROM user_auth WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return ['failed_attempts' => (int) $row['failed_attempts'], 'locked' => (string) $row['locked'], 'must_change_password' => (string) $row['must_change_password']];
    }

    protected function storedHash(int $id = self::USER_ID): string
    {
        return (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = ?', [$id]);
    }

    protected function assertFloor(array $response): void
    {
        self::assertGreaterThanOrEqual(1000, $response['elapsed_ms'], 'The local login returned before the 1000 ms floor.');
    }

    protected function versionedToken(string $generation): string
    {
        $secret = bin2hex(random_bytes(32));

        return 'v1.' . $secret . '.' . hash_hmac('sha256', $secret, $generation);
    }

    /** Store a token the way set_auth_cookie() does and return its cookie value. */
    protected function seedToken(string $token, string $hostname = '127.0.0.1', int $userId = self::USER_ID): string
    {
        $this->database->executeStatement('INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (?, ?, NOW(), ?)', [$userId, $hostname, hash('sha512', $token)]);

        return $userId . ',0,' . $token;
    }

    /** @return list<array{user_id: int, hostname: string, token: string}> */
    protected function cacheRows(): array
    {
        return array_map(
            static fn(array $row): array => ['user_id' => (int) $row['user_id'], 'hostname' => (string) $row['hostname'], 'token' => (string) $row['token']],
            $this->database->fetchAllAssociative('SELECT user_id, hostname, token FROM user_auth_cache ORDER BY id'),
        );
    }

    /** @param array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>, elapsed_ms: int} $response */
    protected function assertRestored(array $response, string $presented, string $generation): void
    {
        self::assertSame(200, $response['status']);
        self::assertSame('GATED:' . self::USER_ID, $response['body']);
        self::assertSame(self::USER_ID, $response['session']['sess_user_id'] ?? null);
        self::assertSame($generation, $response['session']['sess_user_credential'] ?? null);
        self::assertArrayNotHasKey('sess_cookie_credential', $response['session']);

        $rotated = $response['cookies']['cacti_remembers'] ?? '';
        self::assertSame(1, preg_match('/\A10,0,v1\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D', $rotated, $parts), 'The restore did not issue a v1 token.');
        self::assertSame(hash_hmac('sha256', $parts[1], $generation), $parts[2]);
        self::assertNotSame($presented, $rotated);
        $newToken = substr($rotated, strlen('10,0,'));
        self::assertSame([['user_id' => self::USER_ID, 'hostname' => '127.0.0.1', 'token' => hash('sha512', $newToken)]], $this->cacheRows(), 'The presented token survived the rotation.');
        self::assertSame(['user_id' => self::USER_ID, 'hash' => hash('sha512', $newToken)], $response['session']['sess_remember_token'] ?? null);

        self::assertSame([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 2, 'ip' => '127.0.0.1']], $this->userLog());
        self::assertSame(["LOGIN: User 'parity-user' with ID '10' Authenticated via Authentication Cookie"], $this->authLog());
    }

    /** @param array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>, elapsed_ms: int} $response */
    protected function assertRefused(array $response, int $priorRestores = 0): void
    {
        $cache = $this->cacheRows();
        self::assertSame(200, $response['status']);
        self::assertSame('', $this->loginError($response['body']), 'A refused token must fall through to the login page.');
        self::assertSame([], $response['session']);
        self::assertArrayNotHasKey('cacti_remembers', $response['cookies']);
        self::assertCount(1, $cache, 'A refused token must not rotate or delete the stored row.');
        self::assertSame($priorRestores, count(array_filter($this->userLog(), static fn(array $row): bool => $row['result'] === 2)));
        self::assertCount($priorRestores, array_filter($this->authLog(), static fn(string $line): bool => str_contains($line, 'Authentication Cookie')));
    }

    protected function assertFailureRowsOnly(string $username, int $userId): void
    {
        $rows = array_values(array_unique($this->userLog(), SORT_REGULAR));
        self::assertSame([['username' => $username, 'user_id' => $userId, 'result' => 0, 'ip' => '127.0.0.1']], $rows);
    }
}

pest()->extend(LocalLoginParityFixture::class);

// ---- Password login (auth_method 1) ----
test('success redirects to login option and binds the session to the credential', function (): void {
    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session'])->toBe(['sess_user_id' => self::USER_ID, 'sess_user_credential' => hash('sha256', $this->storedHash())]);
    self::assertArrayHasKey('Cacti', $response['cookies']);
    self::assertArrayNotHasKey('cacti_remembers', $response['cookies']);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe(["LOGIN: User 'parity-user' authenticated from IP Address '127.0.0.1'"]);
    expect($this->account())->toBe(['failed_attempts' => 0, 'locked' => '', 'must_change_password' => '']);
    $this->assertFloor($response);
});

test('success with remember me issues a token bound to the session generation', function (): void {
    $response = $this->login(self::USER, self::PASSWORD, ['remember_me' => 'on']);

    expect($response['status'])->toBe(302);
    // The token is MACed with the generation the new session was bound to.
    $generation = $response['session']['sess_user_credential'] ?? '';
    expect($generation)->toBe(hash('sha256', $this->storedHash()));
    expect(preg_match('/\A10,0,v1\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D', $response['cookies']['cacti_remembers'] ?? '', $parts))->toBe(1);
    expect($parts[2])->toBe(hash_hmac('sha256', $parts[1], $generation));
    $token = explode(',', $response['cookies']['cacti_remembers'])[2];
    expect($this->cacheRows())->toBe([['user_id' => self::USER_ID, 'hostname' => '127.0.0.1', 'token' => hash('sha512', $token)]]);
    expect($response['session']['sess_remember_token'])->toBe(['user_id' => self::USER_ID, 'hash' => hash('sha512', $token)]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
});

test('wrong password renders the login page and counts the failure', function (): void {
    $response = $this->login(self::USER, 'Wrong-Fixture-2!');

    expect($response['status'])->toBe(200);
    expect($response['location'])->toBeNull();
    expect($this->loginError($response['body']))->toBe('Access Denied!  Login Failed.');
    expect($response['session'])->toBe([]);
    expect($this->account()['failed_attempts'])->toBe(1);
    expect($this->account()['locked'])->toBe('');
    expect($this->authLog())->toBe([
        "LOGIN FAILED: User 'parity-user' failed authentication, incrementing lockout (1 of 3)",
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.",
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.",
    ]);
    $this->assertFailureRowsOnly(self::USER, self::USER_ID);
    $this->assertFloor($response);
});

/**
 * auth_process_lockout() and auth_login.php each insert a result 0 row for
 * one wrong password, about a timing floor apart. user_log's key is
 * (username, user_id, time) at one-second resolution and both use INSERT
 * IGNORE, so the attempt leaves one or two rows depending on where the
 * second boundary falls. Only the distinct row is stable.
 */
test('wrong password writes one or two identical failure rows depending on the clock', function (): void {
    $this->login(self::USER, 'Wrong-Fixture-2!');

    $rows = $this->userLog();
    self::assertContains(count($rows), [1, 2]);
    expect(array_values(array_unique($rows, SORT_REGULAR)))->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 0, 'ip' => '127.0.0.1']]);
});

test('third wrong password locks the account and says so', function (): void {
    $this->database->update('user_auth', ['failed_attempts' => 2, 'lastfail' => time()], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, 'Wrong-Fixture-2!');

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Your account has been locked.  Please contact your Administrator.');
    expect($this->account())->toBe(['failed_attempts' => 3, 'locked' => 'on', 'must_change_password' => '']);
    expect($this->authLog())->toBe([
        "LOGIN FAILED: User 'parity-user' failed authentication, incrementing lockout (3 of 3)",
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.  Account is locked out.",
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.",
    ]);
    $this->assertFailureRowsOnly(self::USER, self::USER_ID);
    $this->assertFloor($response);
});

test('unknown user gets the wrong password message and an anonymous failure row', function (): void {
    $response = $this->login('parity-nobody', 'Wrong-Fixture-2!');

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Access Denied!  Login Failed.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => 'parity-nobody', 'user_id' => 0, 'result' => 0, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        'LOGIN FAILED: Invalid user parity-nobody specified.',
        "LOGIN FAILED: Local Login Failed for user 'parity-nobody' from IP Address '127.0.0.1'.",
    ]);
    expect($this->account()['failed_attempts'])->toBe(0);
    $this->assertFloor($response);
});

test('disabled account with the right password is refused like a wrong password', function (): void {
    $this->database->update('user_auth', ['enabled' => ''], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Access Denied!  Login Failed.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 0, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        'LOGIN FAILED: User parity-user, account disabled.',
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.",
    ]);
    expect($this->account()['failed_attempts'])->toBe(0);
    $this->assertFloor($response);
});

/** The locked message differs from the wrong-password one, so it tells a caller the account exists and is locked. */
test('locked account with the right password is refused with a distinct message', function (): void {
    $this->database->update('user_auth', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time()], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Your account has been locked.  Please contact your Administrator.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 0, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe(["LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'."]);
    expect($this->account())->toBe(['failed_attempts' => 3, 'locked' => 'on', 'must_change_password' => '']);
    $this->assertFloor($response);
});

test('lockout older than the unlock time is cleared and the login succeeds', function (): void {
    $this->database->update('user_auth', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time() - 16 * 60], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    expect($response['session']['sess_user_id'] ?? null)->toBe(self::USER_ID);
    expect($this->account())->toBe(['failed_attempts' => 0, 'locked' => '', 'must_change_password' => '']);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    $this->assertFloor($response);
});

/**
 * An expired password is the row poller_maintenance.php leaves behind
 * (secpass_check_expired sets must_change_password). The login completes and
 * the next gated request goes to the change page.
 */
test('expired password logs in and sends the next request to the change page', function (): void {
    $this->database->update('user_auth', ['must_change_password' => 'on', 'lastchange' => time() - 400 * 86400], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session'])->toBe(['sess_user_id' => self::USER_ID, 'sess_user_credential' => hash('sha256', $this->storedHash()), 'sess_change_password' => true]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe(["LOGIN: User 'parity-user' authenticated from IP Address '127.0.0.1'"]);
    $this->assertFloor($response);

    $next = $this->request('/gated.php', [], ['Cacti' => $response['cookies']['Cacti']]);
    expect($next['status'])->toBe(302);
    expect($next['location'])->toBe('/auth_changepassword.php?ref=index.php');
});

/** must_change_password is ignored when the account may not change its password. */
test('expired password on an account that may not change it logs in without a forced change', function (): void {
    $this->database->update('user_auth', ['must_change_password' => 'on', 'password_change' => ''], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    self::assertArrayNotHasKey('sess_change_password', $response['session']);
    expect($response['session']['sess_user_id'] ?? null)->toBe(self::USER_ID);
});

test('forced change for a password failing the rules flags the account and the session', function (): void {
    $this->database->update('settings', ['value' => 'on'], ['name' => 'secpass_forceold']);
    $this->database->update('settings', ['value' => '32'], ['name' => 'secpass_minlen']);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session']['sess_change_password'] ?? null)->toBeTrue();
    expect($this->account()['must_change_password'])->toBe('on');
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    $this->assertFloor($response);
});

test('forced change on an account that may not change its password refuses the login', function (): void {
    $this->database->update('settings', ['value' => 'on'], ['name' => 'secpass_forceold']);
    $this->database->update('settings', ['value' => '32'], ['name' => 'secpass_minlen']);
    $this->database->update('user_auth', ['password_change' => ''], ['id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Access Denied!  Login Failed.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 0, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        'LOGIN FAILED: User parity-user has a password that fails the complexity rules and may not change it.',
        "LOGIN FAILED: Local Login Failed for user 'parity-user' from IP Address '127.0.0.1'.",
    ]);
    expect($this->account()['must_change_password'])->toBe('');
    $this->assertFloor($response);
});

/** With a guest configured, a failed local login still fails: the guest fallback needs a login without an error. */
test('failed local login does not fall back to the guest', function (): void {
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);

    $response = $this->login('parity-nobody', 'Wrong-Fixture-2!');

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('Access Denied!  Login Failed.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => 'parity-nobody', 'user_id' => 0, 'result' => 0, 'ip' => '127.0.0.1']]);
    $this->assertFloor($response);
});

/** The guest page fallback admits the shipped guest even though its row is disabled, and writes no user_log row. */
test('guest page without a session runs as the guest', function (): void {
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);

    $response = $this->request('/gated.php?guest=1');

    expect($response['status'])->toBe(200);
    expect($response['body'])->toBe('GATED:' . self::GUEST_ID);
    expect($response['session'])->toBe(['sess_user_id' => self::GUEST_ID, 'sess_user_credential' => hash('sha256', '')]);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe([]);
});

test('guest page without a configured guest shows the login page', function (): void {
    $response = $this->request('/gated.php?guest=1');

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('');
    expect($response['session'])->toBe([]);
});

/** A refused login is recorded as result 1 (success) in user_log before the access check fails. */
test('no realm access refuses the login but records a success row', function (): void {
    $this->database->delete('user_auth_realm', ['user_id' => self::USER_ID]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(200);
    expect($this->loginError($response['body']))->toBe('You do not have access to any area of Kadupul.  Contact your administrator.');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "LOGIN: User 'parity-user' authenticated from IP Address '127.0.0.1'",
        'LOGIN FAILED: User parity-user with id 10 does not have access to any area of Kadupul.',
    ]);
    expect($this->account()['failed_attempts'])->toBe(0);
    $this->assertFloor($response);
});

test('group realm counts as access', function (): void {
    $this->database->delete('user_auth_realm', ['user_id' => self::USER_ID]);
    $this->database->insert('user_auth_group', ['id' => 5, 'name' => 'parity-group', 'enabled' => 'on', 'login_opts' => 3]);
    $this->database->insert('user_auth_group_members', ['group_id' => 5, 'user_id' => self::USER_ID]);
    $this->database->insert('user_auth_group_realm', ['group_id' => 5, 'realm_id' => 7]);

    $response = $this->login(self::USER, self::PASSWORD);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session']['sess_user_id'] ?? null)->toBe(self::USER_ID);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
});

// ---- Remembered login (cacti_remembers) through include/auth.php ----
test('remember me login token restores and rotates while its generation is current', function (): void {
    $issued = $this->login(self::USER, self::PASSWORD, ['remember_me' => 'on']);
    $cookie = $issued['cookies']['cacti_remembers'] ?? '';
    $this->database->executeStatement('DELETE FROM user_log');
    file_put_contents($this->directory . '/cacti.log', '');

    $response = $this->request('/gated.php', [], ['cacti_remembers' => $cookie]);

    $this->assertRestored($response, $cookie, hash('sha256', $this->storedHash()));
});

test('remember me login racing logout everywhere cannot be restored', function (): void {
    $issued = $this->login(self::USER, self::PASSWORD, ['remember_me' => 'on']);
    $cookie = $issued['cookies']['cacti_remembers'] ?? '';
    self::assertNotSame('', $cookie);
    $this->database->executeStatement('DELETE FROM user_log');
    file_put_contents($this->directory . '/cacti.log', '');
    // Logout Everywhere commits a new generation after the login bound its
    // session but before the token row was written, so the row survives.
    $this->database->insert('settings_user', ['user_id' => self::USER_ID, 'name' => 'auth_credential_generation', 'value' => hash('sha256', $this->storedHash()) . ':' . bin2hex(random_bytes(32))]);

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});

test('legacy issued unversioned token restores and is converted and rotated', function (): void {
    // Tokens issued before generation binding remain valid until revoked.
    $old = $this->seedToken(bin2hex(random_bytes(32)));

    $response = $this->request('/gated.php', [], ['cacti_remembers' => $old]);

    $generation = hash('sha256', $this->storedHash());
    $this->assertRestored($response, $old, $generation);
});

test('versioned token of the current generation restores and rotates', function (): void {
    $generation = bin2hex(random_bytes(32));
    $this->database->insert('settings_user', ['user_id' => self::USER_ID, 'name' => 'auth_credential_generation', 'value' => hash('sha256', $this->storedHash()) . ':' . $generation]);
    $cookie = $this->seedToken($this->versionedToken($generation));

    $response = $this->request('/gated.php', [], ['cacti_remembers' => $cookie]);

    $this->assertRestored($response, $cookie, $generation);
});

test('rotated token cannot be replayed', function (): void {
    $cookie = $this->seedToken(bin2hex(random_bytes(32)));
    expect($this->request('/gated.php', [], ['cacti_remembers' => $cookie])['body'])->toBe('GATED:' . self::USER_ID);

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]), 1);
});

test('stale generation token is refused', function (): void {
    // Logout Everywhere wrote a new generation; the token was MACed with the old one.
    $old = hash('sha256', $this->storedHash());
    $this->database->insert('settings_user', ['user_id' => self::USER_ID, 'name' => 'auth_credential_generation', 'value' => $old . ':' . bin2hex(random_bytes(32))]);
    $cookie = $this->seedToken($this->versionedToken($old));

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});

test('token from another client address is refused', function (): void {
    $cookie = $this->seedToken(bin2hex(random_bytes(32)), '192.0.2.10');

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});

test('token for the guest account is refused', function (): void {
    // An enabled guest, so the guest check is the only reason to refuse.
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);
    $this->database->update('user_auth', ['enabled' => 'on', 'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)], ['id' => self::GUEST_ID]);
    $cookie = $this->seedToken(bin2hex(random_bytes(32)), '127.0.0.1', self::GUEST_ID);

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});

test('token for a locked account is refused', function (): void {
    $this->database->update('user_auth', ['locked' => 'on'], ['id' => self::USER_ID]);
    $cookie = $this->seedToken(bin2hex(random_bytes(32)));

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});

test('token for a disabled account is refused', function (): void {
    $this->database->update('user_auth', ['enabled' => ''], ['id' => self::USER_ID]);
    $cookie = $this->seedToken(bin2hex(random_bytes(32)));

    $this->assertRefused($this->request('/gated.php', [], ['cacti_remembers' => $cookie]));
});
