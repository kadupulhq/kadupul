<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Tests\Fixtures\LegacyLoginParity;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/LegacyLoginParity.php';

/**
 * The ADR 0010 parity matrix for web server Basic authentication (auth_method
 * 2), pinned against the legacy include/auth.php, auth_login.php and lib/auth.php
 * as they are today, over HTTP and against a real MariaDB like
 * LocalLoginParityTest. The router stands in for the web server's
 * authentication module and sets REMOTE_USER or REDIRECT_REMOTE_USER on request.
 *
 * tests/Unit/Security/Auth/BasicAuthAuthorizationTest covers the same code with
 * a SQLite stub and stubbed logging: which server variables
 * get_basic_auth_username() reads, and the middleware's event order. This class
 * adds what that stub cannot show: the responses, user_log rows, AUTH lines,
 * session keys, created accounts and the client headers PHP turns into
 * PHP_AUTH_USER.
 *
 * Several pinned results contradict ADR 0010 section 8 or look wrong; their test
 * names say so. They are recorded, not endorsed, so that the Symfony
 * authenticator changes them on purpose or not at all.
 */
abstract class BasicLoginParityFixture extends TestCase
{
    use LegacyLoginParity;

    protected const string USER = 'basic-user';

    protected const int USER_ID = 10;

    protected const string OTHER = 'basic-other';

    protected const int OTHER_ID = 12;

    protected const int GUEST_ID = 3;

    protected const int TEMPLATE_ID = 4;

    // An unset password: the generation of a Basic account with no local password.
    protected const string EMPTY_PASSWORD_KEY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'; // gitleaks:allow generation for an empty password

    protected function setUp(): void
    {
        $this->bootLegacyLogin('basic_login_parity', ['settings', 'settings_user', 'settings_tree', 'user_auth', 'user_auth_cache', 'user_auth_perms', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms', 'user_auth_group_realm', 'user_log'], [
            'auth_method' => '2',
            'auth_cache_enabled' => 'on',
            'guest_user' => '0',
            'user_template' => '0',
            'secpass_lockfailed' => '3',
            'secpass_unlocktime' => '15',
            'log_destination' => '1',
            'log_verbosity' => '2',
            'ldap_tls_certificate' => '2',
        ], ['KADUPUL_PARITY_SERVER_IDENTITY' => '1']);
        // include/auth.php includes it at the end of the permission-denied page.
        file_put_contents($this->directory . '/include-path/global_session.php', "<?php\n");

        foreach ([[self::USER_ID, self::USER], [self::OTHER_ID, self::OTHER]] as [$id, $username]) {
            $this->database->insert('user_auth', ['id' => $id, 'username' => $username, 'password' => '', 'realm' => 2, 'login_opts' => 3, 'enabled' => 'on']);
            $this->database->insert('user_auth_realm', ['user_id' => $id, 'realm_id' => 7]);
        }
        // The guest and template rows cacti.sql ships, disabled as shipped.
        $this->database->insert('user_auth', ['id' => self::GUEST_ID, 'username' => 'guest', 'password' => '', 'realm' => 0, 'login_opts' => 3, 'enabled' => '']);
        $this->database->insert('user_auth_realm', ['user_id' => self::GUEST_ID, 'realm_id' => 7]);
        $this->database->insert('user_auth', ['id' => self::TEMPLATE_ID, 'username' => 'template-user', 'password' => '', 'realm' => 0, 'login_opts' => 3, 'enabled' => '']);
        $this->database->insert('user_auth_realm', ['user_id' => self::TEMPLATE_ID, 'realm_id' => 7]);
    }

    protected function tearDown(): void
    {
        $this->tearDownLegacyLogin();
    }

    /**
     * @param array<string, string> $server  REMOTE_USER and REDIRECT_REMOTE_USER as the web server would set them
     * @param array<string, string> $cookies
     * @param list<string>          $headers client request headers
     * @param array<string, string> $form
     * @return array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>, elapsed_ms: int, php_errors: list<string>}
     */
    protected function basic(string $path, array $server, array $cookies = [], array $headers = [], array $form = [], bool $phpErrorsExpected = false): array
    {
        if ($server !== []) {
            $headers[] = 'X-Kadupul-Test-Server-Identity: ' . base64_encode(json_encode($server, JSON_THROW_ON_ERROR));
        }

        return $this->request($path, $form, $cookies, $headers, $phpErrorsExpected);
    }

    /** @return array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>, elapsed_ms: int, php_errors: list<string>} */
    protected function gated(string $remoteUser, array $cookies = []): array
    {
        return $this->basic('/gated.php', ['REMOTE_USER' => $remoteUser], $cookies);
    }

    /** @return array{failed_attempts: int, locked: string, enabled: string} */
    protected function account(int $id = self::USER_ID): array
    {
        $row = $this->database->fetchAssociative('SELECT failed_attempts, locked, enabled FROM user_auth WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return ['failed_attempts' => (int) $row['failed_attempts'], 'locked' => (string) $row['locked'], 'enabled' => (string) $row['enabled']];
    }

    /** @return list<array{id: int, username: string, realm: int}> */
    protected function accounts(): array
    {
        return array_map(
            static fn(array $row): array => ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'realm' => (int) $row['realm']],
            $this->database->fetchAllAssociative('SELECT id, username, realm FROM user_auth ORDER BY id'),
        );
    }

    /** The full-page error auth_display_custom_error_message() prints; it is not the login form. */
    protected function failurePage(string $body): string
    {
        self::assertStringContainsString('<title>Kadupul Login Failure</title>', $body);
        self::assertSame(1, preg_match('#<div class="ui-state-error ui-corner-all"[^>]*><p>(.*?)</p><p>(.*?)</p></div>#s', $body, $match), 'The response is not the login failure page.');
        self::assertSame('', $match[2], 'basic_auth_fail_message is unset, so the second paragraph is empty.');
        self::assertStringNotContainsString('Login Again', $body, 'Method 2 offers no way back to a login form.');

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }

    /** @param array{cookies: array<string, string>, session: array<string, mixed>} $response */
    protected function assertCookiesCleared(array $response): void
    {
        self::assertSame(['Cacti' => 'deleted', 'cacti_remembers' => 'deleted'], $response['cookies']);
        self::assertSame([], $response['session']);
    }

    /** @param array{status: int, location: ?string, cookies: array<string, string>, body: string, session: array<string, mixed>} $response */
    protected function assertSignedIn(array $response, int $userId = self::USER_ID, string $credential = self::EMPTY_PASSWORD_KEY): void
    {
        self::assertSame(200, $response['status']);
        self::assertNull($response['location']);
        self::assertSame('GATED:' . $userId, $response['body']);
        self::assertSame(['sess_user_id' => $userId, 'sess_user_credential' => $credential], $response['session']);
        self::assertArrayHasKey('Cacti', $response['cookies']);
        self::assertNotSame('deleted', $response['cookies']['Cacti']);
        self::assertArrayNotHasKey('cacti_remembers', $response['cookies'], 'Basic never issues a remembered login.');
    }

    protected function basicLine(string $username): string
    {
        return "LOGIN: User '" . $username . "' authenticated via Basic Authentication from IP Address '127.0.0.1'";
    }

    /** Store a token the way set_auth_cookie() does; the cookie's realm field names the account's realm, 2. */
    protected function seedToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->database->executeStatement('INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (?, ?, NOW(), ?)', [$userId, '127.0.0.1', hash('sha512', $token)]);

        return $userId . ',2,' . $token;
    }
}

pest()->extend(BasicLoginParityFixture::class);

// ---- Server identity ----
test('remote user for an enabled basic account signs in and binds the session to the credential', function (): void {
    $response = $this->gated(self::USER);

    $this->assertSignedIn($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
    expect($this->account())->toBe(['failed_attempts' => 0, 'locked' => '', 'enabled' => 'on']);
});

test('session is bound to the stored credential generation', function (): void {
    $generation = bin2hex(random_bytes(32));
    $this->database->insert('settings_user', ['user_id' => self::USER_ID, 'name' => 'auth_credential_generation', 'value' => self::EMPTY_PASSWORD_KEY . ':' . $generation]);

    $this->assertSignedIn($this->gated(self::USER), self::USER_ID, $generation);
});

test('redirect remote user signs in the same way', function (): void {
    $response = $this->basic('/gated.php', ['REDIRECT_REMOTE_USER' => self::USER]);

    $this->assertSignedIn($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
});

test('remote user takes precedence over redirect remote user', function (): void {
    $this->assertSignedIn($this->basic('/gated.php', ['REMOTE_USER' => self::OTHER, 'REDIRECT_REMOTE_USER' => self::USER]), self::OTHER_ID);
});

/**
 * ADR 0010 section 8: an Authorization header alone never authenticates.
 * PHP turns a client's Authorization: Basic header into PHP_AUTH_USER (here
 * the built-in server; other SAPIs do the same whenever the header reaches
 * PHP) without checking the password, so get_basic_auth_username() never
 * reads it. With no server identity the request gets the misconfiguration
 * page, exactly as if no header had been sent.
 */
test('client authorization header without remote user is refused as no identity', function (): void {
    $response = $this->basic('/gated.php', [], [], ['Authorization: Basic ' . base64_encode(self::USER . ':not-checked-fixture')]);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['ERROR: No username passed with Web Basic Authentication enabled.']);
    expect($this->account())->toBe(['failed_attempts' => 0, 'locked' => '', 'enabled' => 'on']);
});

/** Behind a server that sets REMOTE_USER itself (SSO, Kerberos), a client header cannot replace it. */
test('server remote user wins over a client authorization header', function (): void {
    $response = $this->basic('/gated.php', ['REMOTE_USER' => self::USER], [], ['Authorization: Basic ' . base64_encode(self::OTHER . ':not-checked-fixture')]);

    $this->assertSignedIn($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
});

test('client remote user header is ignored', function (): void {
    $response = $this->basic('/gated.php', [], [], ['Remote-User: ' . self::USER, 'X-Remote-User: ' . self::USER]);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
});

test('no server identity shows the misconfiguration page', function (): void {
    $response = $this->basic('/gated.php', []);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['ERROR: No username passed with Web Basic Authentication enabled.']);
});

test('empty remote user is treated as no identity', function (): void {
    $response = $this->gated('');

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['ERROR: No username passed with Web Basic Authentication enabled.']);
});

/** Whitespace is not trimmed: it is looked up, and refused, as an unknown user named '  '. */
test('whitespace remote user is refused as an unknown user', function (): void {
    $response = $this->gated('  ');

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('   authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(["LOGIN FAILED: User '  ' authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.  Exiting."]);
});

/** MariaDB's PAD SPACE collation matches 'basic-user ' to 'basic-user'; user_log keeps the raw name. */
test('trailing space in remote user signs in the trimmed account and logs the raw name', function (): void {
    // MySQL 8+ utf8mb4_0900 collations are NO PAD, so the raw name names no account there.
    if ((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth WHERE username = ?', [self::USER . ' ']) === 0) {
        $response = $this->gated(self::USER . ' ');
        self::assertNotSame('GATED:' . self::USER_ID, $response['body']);
        self::assertArrayNotHasKey('sess_user_id', $response['session']);
        expect($this->userLog())->toBe([]);

        return;
    }
    $this->assertSignedIn($this->gated(self::USER . ' '));
    expect($this->userLog())->toBe([['username' => self::USER . ' ', 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
});

/** The case-insensitive collation matches; user_log keeps the presented spelling, cacti_log the stored one. */
test('username case is ignored and user log keeps the presented spelling', function (): void {
    $this->assertSignedIn($this->gated('Basic-User'));
    expect($this->userLog())->toBe([['username' => 'Basic-User', 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
});

test('realm suffix after at sign is stripped', function (): void {
    $this->assertSignedIn($this->gated(self::USER . '@EXAMPLE.ORG'));
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
});

/** get_basic_auth_username() doubles every backslash, so a DOMAIN\user account stored as such never matches. */
test('backslash in remote user is doubled and never matches the stored account', function (): void {
    $this->database->insert('user_auth', ['id' => 13, 'username' => 'EXAMPLE\\basic', 'password' => '', 'realm' => 2, 'login_opts' => 3, 'enabled' => 'on']);
    $this->database->insert('user_auth_realm', ['user_id' => 13, 'realm_id' => 7]);

    $response = $this->gated('EXAMPLE\\basic');

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('EXAMPLE\\\\basic authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(["LOGIN FAILED: User 'EXAMPLE\\\\basic' authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.  Exiting."]);
});

// ---- Unknown users, the template account and the guest ----
test('unknown user without template or guest is refused', function (): void {
    $response = $this->gated('basic-nobody');

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('basic-nobody authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(["LOGIN FAILED: User 'basic-nobody' authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.  Exiting."]);
    expect($this->accounts())->toHaveCount(4);
});

/**
 * The copy is enabled and realm 2 even though the shipped template is disabled
 * and realm 0. It gets a random password, so must_change_password is set but
 * never acted on under method 2. The login lands through auth_login.php, so
 * it redirects and logs the generic LOGIN line, not the Basic one.
 */
test('unknown user with a template creates an enabled basic account', function (): void {
    $this->database->update('settings', ['value' => 'template-user'], ['name' => 'user_template']);

    $response = $this->gated('basic-new');

    $created = $this->database->fetchAssociative("SELECT id, realm, enabled, must_change_password, password, login_opts FROM user_auth WHERE username = 'basic-new'");
    expect($created)->toBeArray();
    $id = (int) $created['id'];
    expect(['realm' => (int) $created['realm'], 'enabled' => $created['enabled'], 'must_change_password' => $created['must_change_password'], 'login_opts' => (int) $created['login_opts']])->toBe(['realm' => 2, 'enabled' => 'on', 'must_change_password' => 'on', 'login_opts' => 3]);
    self::assertNotNull(password_get_info((string) $created['password'])['algo'], 'The copy gets a random password hash.');
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT realm_id FROM user_auth_realm WHERE user_id = ?', [$id])))->toBe([7]);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session'])->toBe(['sess_user_id' => $id, 'sess_user_credential' => hash('sha256', (string) $created['password'])]);
    self::assertArrayNotHasKey('cacti_remembers', $response['cookies']);
    expect($this->userLog())->toBe([['username' => 'basic-new', 'user_id' => $id, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "NOTE: User 'basic-new' does not exist, copying template user",
        "LOGIN: User 'basic-new' authenticated from IP Address '127.0.0.1'",
    ]);

    $next = $this->basic('/gated.php', [], ['Cacti' => $response['cookies']['Cacti']]);
    expect($next['body'])->toBe('GATED:' . $id);
});

test('template takes precedence over the guest fallback', function (): void {
    $this->database->update('settings', ['value' => 'template-user'], ['name' => 'user_template']);
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);

    $response = $this->gated('basic-new');

    $id = (int) $this->database->fetchOne("SELECT id FROM user_auth WHERE username = 'basic-new' AND realm = 2");
    expect($id)->toBeGreaterThan(self::OTHER_ID);
    expect($response['session']['sess_user_id'] ?? null)->toBe($id);
    expect($this->userLog())->toBe([['username' => 'basic-new', 'user_id' => $id, 'result' => 1, 'ip' => '127.0.0.1']]);
});

/** The unknown name is logged in user_log against the guest's id. */
test('unknown user falls back to the guest when only a guest is configured', function (): void {
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);

    $response = $this->gated('basic-nobody');

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session'])->toBe(['sess_user_id' => self::GUEST_ID, 'sess_user_credential' => self::EMPTY_PASSWORD_KEY]);
    expect($this->userLog())->toBe([['username' => 'basic-nobody', 'user_id' => self::GUEST_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "LOGIN: Authenticated user 'basic-nobody' using guest account 'guest'",
        "LOGIN: Guest User 'guest' in use from IP Address '127.0.0.1'",
    ]);
    expect($this->accounts())->toHaveCount(4);
});

/**
 * On a page that does not allow the guest, include/auth.php drops the guest
 * session and auth_login.php signs the guest in again, so every such request
 * redirects to graph_view.php. The drop calls cacti_session_start(true) on a
 * destroyed session, which raises a PHP warning.
 */
test('guest fallback session is signed in again on every non guest page with a warning', function (): void {
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);
    $first = $this->gated('basic-nobody');
    file_put_contents($this->directory . '/cacti.log', '');

    $next = $this->basic('/gated.php', ['REMOTE_USER' => 'basic-nobody'], ['Cacti' => $first['cookies']['Cacti']], phpErrorsExpected: true);

    expect($next['status'])->toBe(302);
    expect($next['location'])->toBe('/graph_view.php');
    expect($next['session'])->toBe(['sess_user_id' => self::GUEST_ID, 'sess_user_credential' => self::EMPTY_PASSWORD_KEY]);
    expect($this->authLog())->toBe([
        "LOGIN: Authenticated user 'basic-nobody' using guest account 'guest'",
        "LOGIN: Guest User 'guest' in use from IP Address '127.0.0.1'",
    ]);
    expect($next['php_errors'])->toBe(['PHP Warning:  session_regenerate_id(): Session ID cannot be regenerated when there is no active session in lib/functions.php']);
});

test('remote user named guest without a configured guest is refused', function (): void {
    $response = $this->gated('guest');

    expect($this->failurePage($response['body']))->toBe("guest authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.");
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
});

/** The guest row is realm 0, so the name does not match it directly; the guest fallback admits it. */
test('remote user named guest with a configured guest uses the guest fallback', function (): void {
    $this->database->update('settings', ['value' => 'guest'], ['name' => 'guest_user']);

    $response = $this->gated('guest');

    expect($response['status'])->toBe(302);
    expect($response['session']['sess_user_id'] ?? null)->toBe(self::GUEST_ID);
    expect($this->userLog())->toBe([['username' => 'guest', 'user_id' => self::GUEST_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "LOGIN: Authenticated user 'guest' using guest account 'guest'",
        "LOGIN: Guest User 'guest' in use from IP Address '127.0.0.1'",
    ]);
});

// ---- Account state and realm ----
test('disabled account is refused with 403 and no user log row', function (): void {
    $this->database->update('user_auth', ['enabled' => ''], ['id' => self::USER_ID]);

    $response = $this->gated(self::USER);

    expect($response['status'])->toBe(403);
    expect($response['body'])->toBe('');
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['SECURITY: auth transition blocked for unavailable, disabled or locked user: 10 reason: basic_auth']);
    expect($this->account())->toBe(['failed_attempts' => 0, 'locked' => '', 'enabled' => '']);
});

/** Reached directly, auth_login.php records a result 1 (success) row before it refuses the disabled account. */
test('disabled account at the login page records a success row before refusing', function (): void {
    $this->database->update('user_auth', ['enabled' => ''], ['id' => self::USER_ID]);

    $response = $this->basic('/auth_login.php', ['REMOTE_USER' => self::USER]);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Access Denied!  User account disabled.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe(["LOGIN: User 'basic-user' authenticated from IP Address '127.0.0.1'"]);
});

/** Basic never counts failures or clears an expired lock: the lock stands whatever lastfail says. */
test('locked account is refused with 403 and the counters are untouched', function (): void {
    $this->database->update('user_auth', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time() - 16 * 60], ['id' => self::USER_ID]);

    $response = $this->gated(self::USER);

    expect($response['status'])->toBe(403);
    expect($response['session'])->toBe([]);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['SECURITY: auth transition blocked for unavailable, disabled or locked user: 10 reason: basic_auth']);
    expect($this->account())->toBe(['failed_attempts' => 3, 'locked' => 'on', 'enabled' => 'on']);
});

/** Reached directly, auth_login.php records a success row, then the transition refuses with a PHP warning. */
test('locked account at the login page records a success row and warns', function (): void {
    $this->database->update('user_auth', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time()], ['id' => self::USER_ID]);

    $response = $this->basic('/auth_login.php', ['REMOTE_USER' => self::USER], phpErrorsExpected: true);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('Access Denied! User account locked.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "LOGIN: User 'basic-user' authenticated from IP Address '127.0.0.1'",
        'SECURITY: auth transition blocked for unavailable, disabled or locked user: 10 reason: login',
    ]);
    expect($this->account())->toBe(['failed_attempts' => 3, 'locked' => 'on', 'enabled' => 'on']);
    expect($response['php_errors'])->toBe(['PHP Warning:  session_regenerate_id(): Session ID cannot be regenerated when there is no active session in lib/functions.php']);
});

/**
 * include/auth.php signs the user in before the page's realm check, so the
 * session survives the denial. With no Referer under method 2, $goBack is
 * never assigned and the denied page raises a PHP warning.
 */
test('no realm access keeps the session and denies the page with an undefined variable warning', function (): void {
    $this->database->delete('user_auth_realm', ['user_id' => self::USER_ID]);

    $response = $this->basic('/gated.php', ['REMOTE_USER' => self::USER], phpErrorsExpected: true);

    expect($response['status'])->toBe(200);
    expect($response['body'])->toContain("<h1 class='loginHeading'>Permission Denied</h1>");
    self::assertStringNotContainsString('GATED:', $response['body']);
    expect($response['session'])->toBe(['sess_user_id' => self::USER_ID, 'sess_user_credential' => self::EMPTY_PASSWORD_KEY]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([$this->basicLine(self::USER)]);
    expect($response['php_errors'])->toBe(['PHP Warning:  Undefined variable $goBack in include/auth.php']);
});

test('no realm access at the login page is refused after a success row', function (): void {
    $this->database->delete('user_auth_realm', ['user_id' => self::USER_ID]);

    $response = $this->basic('/auth_login.php', ['REMOTE_USER' => self::USER]);

    expect($response['status'])->toBe(200);
    expect($this->failurePage($response['body']))->toBe('You do not have access to any area of Kadupul.  Contact your administrator.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        "LOGIN: User 'basic-user' authenticated from IP Address '127.0.0.1'",
        'LOGIN FAILED: User basic-user with id 10 does not have access to any area of Kadupul.',
    ]);
});

/** Only realm 2 rows are Basic accounts; an enabled local (realm 0) account of the same name is not one. */
test('account whose realm is not basic is refused', function (): void {
    $this->database->update('user_auth', ['realm' => 0], ['id' => self::USER_ID]);

    $response = $this->gated(self::USER);

    expect($this->failurePage($response['body']))->toBe('basic-user authenticated by Web Server, but both Template and Guest Users are not defined in Kadupul.');
    $this->assertCookiesCleared($response);
    expect($this->userLog())->toBe([]);
});

/** With a template, the same name gets a second, realm 2 account beside the local one. */
test('account whose realm is not basic gets a separate basic copy from the template', function (): void {
    $this->database->update('user_auth', ['realm' => 0], ['id' => self::USER_ID]);
    $this->database->update('settings', ['value' => 'template-user'], ['name' => 'user_template']);

    $response = $this->gated(self::USER);

    $copies = array_values(array_filter($this->accounts(), static fn(array $row): bool => $row['username'] === self::USER));
    expect($copies)->toHaveCount(2);
    expect($copies[0])->toBe(['id' => self::USER_ID, 'username' => self::USER, 'realm' => 0]);
    expect($copies[1]['realm'])->toBe(2);
    expect($response['status'])->toBe(302);
    expect($response['session']['sess_user_id'] ?? null)->toBe($copies[1]['id']);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => $copies[1]['id'], 'result' => 1, 'ip' => '127.0.0.1']]);
});

// ---- The login page, remembered logins and existing sessions ----
/** Method 2 needs no POST: the form fields and remember_me are ignored and no token is issued. */
test('login page signs in the server identity and ignores posted credentials and remember me', function (): void {
    $response = $this->basic('/auth_login.php', ['REMOTE_USER' => self::USER], form: ['action' => 'login', 'login_username' => self::OTHER, 'login_password' => 'Wrong-Fixture-2!', 'realm' => '0', 'remember_me' => 'on']);

    expect($response['status'])->toBe(302);
    expect($response['location'])->toBe('/graph_view.php');
    expect($response['session'])->toBe(['sess_user_id' => self::USER_ID, 'sess_user_credential' => self::EMPTY_PASSWORD_KEY]);
    self::assertArrayNotHasKey('cacti_remembers', $response['cookies']);
    expect($this->database->fetchAllAssociative('SELECT * FROM user_auth_cache'))->toBe([]);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe(["LOGIN: User 'basic-user' authenticated from IP Address '127.0.0.1'"]);
});

/**
 * include/auth.php skips the remembered-login check under method 2, so a
 * stored token that check_auth_cookie() would accept for this realm 2
 * account is neither used nor revoked.
 */
test('remembered cookie without remote user is ignored', function (): void {
    $cookie = $this->seedToken(self::USER_ID);

    $response = $this->basic('/gated.php', [], ['cacti_remembers' => $cookie]);

    expect($this->failurePage($response['body']))->toBe('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.');
    $this->assertCookiesCleared($response);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_cache'))->toBe(1);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe(['ERROR: No username passed with Web Basic Authentication enabled.']);
});

test('remembered cookie does not choose the identity when remote user is present', function (): void {
    $cookie = $this->seedToken(self::USER_ID);
    $stored = $this->database->fetchAllAssociative('SELECT * FROM user_auth_cache');

    $response = $this->gated(self::OTHER, ['cacti_remembers' => $cookie]);

    $this->assertSignedIn($response, self::OTHER_ID);
    expect($this->database->fetchAllAssociative('SELECT * FROM user_auth_cache'))->toBe($stored, 'The token was neither rotated nor revoked.');
    expect($this->userLog())->toBe([['username' => self::OTHER, 'user_id' => self::OTHER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
});

test('established session survives without remote user', function (): void {
    $first = $this->gated(self::USER);
    $this->database->executeStatement('DELETE FROM user_log');
    file_put_contents($this->directory . '/cacti.log', '');

    $next = $this->basic('/gated.php', [], ['Cacti' => $first['cookies']['Cacti']]);

    expect($next['body'])->toBe('GATED:' . self::USER_ID);
    expect($next['session'])->toBe(['sess_user_id' => self::USER_ID, 'sess_user_credential' => self::EMPTY_PASSWORD_KEY]);
    expect($next['cookies'])->toBe([]);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe([]);
});

/** The session is not compared with the server identity again: a different REMOTE_USER keeps the first user. */
test('established session ignores a changed remote user', function (): void {
    $first = $this->gated(self::USER);
    $this->database->executeStatement('DELETE FROM user_log');
    file_put_contents($this->directory . '/cacti.log', '');

    $next = $this->gated(self::OTHER, ['Cacti' => $first['cookies']['Cacti']]);

    expect($next['body'])->toBe('GATED:' . self::USER_ID);
    expect($next['session']['sess_user_id'] ?? null)->toBe(self::USER_ID);
    expect($this->userLog())->toBe([]);
    expect($this->authLog())->toBe([]);
});

/** Logout Everywhere ends the session, but the next request with REMOTE_USER signs straight back in. */
test('stale generation session is replaced by a fresh basic login', function (): void {
    $first = $this->gated(self::USER);
    $generation = bin2hex(random_bytes(32));
    $this->database->insert('settings_user', ['user_id' => self::USER_ID, 'name' => 'auth_credential_generation', 'value' => self::EMPTY_PASSWORD_KEY . ':' . $generation]);
    $this->database->executeStatement('DELETE FROM user_log');
    file_put_contents($this->directory . '/cacti.log', '');

    $next = $this->gated(self::USER, ['Cacti' => $first['cookies']['Cacti']]);

    $this->assertSignedIn($next, self::USER_ID, $generation);
    self::assertNotSame($first['cookies']['Cacti'], $next['cookies']['Cacti']);
    expect($this->userLog())->toBe([['username' => self::USER, 'user_id' => self::USER_ID, 'result' => 1, 'ip' => '127.0.0.1']]);
    expect($this->authLog())->toBe([
        'NOTE: Session for user id 10 ended because its password binding is missing or changed',
        $this->basicLine(self::USER),
    ]);
});
