<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimitDecision;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimiter;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalPasswordCredentialStore;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller\LogoutController;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller\PasswordChangeController;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The stage b sign-in firewall against MariaDB and the cacti.sql schema:
 * the legacy lockout, user_log and timing contracts it keeps, and the
 * session, CSRF and rate-limit behaviour it adds.
 */
abstract class LocalLoginNativeFixture extends NativeFirewallTestCase
{
    protected function sessionUser(): ?string
    {
        $this->request('GET', '/logout/confirm');

        return $this->response()->getStatusCode() === 200 ? 'signed in' : null;
    }

    protected function changePassword(string $current, string $password, string $confirm): void
    {
        $this->request('GET', '/account/password');
        self::assertSame(200, $this->response()->getStatusCode());
        $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');
        self::assertNotSame('', $token);
        $this->request('POST', '/account/password', [
            'current_password' => $current, 'password' => $password, 'password_confirm' => $confirm, '_csrf_token' => $token,
        ], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    protected function realmOptions(): array
    {
        $options = [];
        $nodes = $this->xpath()->query('//select[@name="realm"]/option');
        self::assertInstanceOf(\DOMNodeList::class, $nodes);
        foreach ($nodes as $node) {
            self::assertInstanceOf(\DOMElement::class, $node);
            $options[$node->getAttribute('value')] = trim($node->textContent);
        }

        return $options;
    }
}

pest()->extend(LocalLoginNativeFixture::class);

test('the form is private and carries the authenticate token', function (): void {
    $this->request('GET', '/login');

    $response = $this->response();
    expect($response->getStatusCode())->toBe(200);
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->nodes('//form[@id="login" and @action="/login" and @method="post"]'))->toBe(1);
    expect($this->nodes('//form[@id="login"]//input[@type="hidden" and @name="_csrf_token" and @value!=""]'))->toBe(1);
    expect($this->nodes('//form[@id="login"]//input[@name="login_username"]'))->toBe(1);
    expect($this->nodes('//select[@name="realm"]'))->toBe(0);
});

test('a successful login rotates the session audits and holds the floor', function (): void {
    // A failed attempt starts the session the login must replace.
    $this->login('admin', 'wrong');
    $before = $this->sessionId();
    self::assertNotNull($before);

    $started = hrtime(true);
    $this->login('admin', self::PASSWORD);
    $elapsed = (hrtime(true) - $started) / 1e6;

    $response = $this->response();
    expect($response->getStatusCode())->toBe(303);
    expect($response->headers->get('Location'))->toBe('/kadupul/index.php');
    self::assertGreaterThanOrEqual(1000, $elapsed);
    $after = $this->sessionId();
    self::assertNotNull($after);
    self::assertNotSame($before, $after);
    expect($this->userLog())->toBe([['admin', 1, 0], ['admin', 1, 1]]);
    // A success leaves the failure count to timed recovery, as legacy did.
    expect((int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'))->toBe(1);
    self::assertContains("AUTH LOGIN: User 'admin' authenticated from IP Address '127.0.0.1'", $this->log);
});

test('a user without the console realm lands on the graphs', function (): void {
    $this->addUser(2, 'viewer', [7]);

    $this->login('viewer', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/kadupul/graph_view.php');
});

test('an unknown user costs the floor and audits without an account', function (): void {
    $started = hrtime(true);
    $this->login('nobody', self::PASSWORD);
    $elapsed = (hrtime(true) - $started) / 1e6;

    expect($this->response()->getStatusCode())->toBe(303);
    expect($this->response()->headers->get('Location'))->toBe('/login');
    self::assertGreaterThanOrEqual(1000, $elapsed);
    expect($this->userLog())->toBe([['nobody', 0, 0]]);
    expect($this->followedError())->toBe('Access Denied!  Login Failed.');
    self::assertContains('AUTH LOGIN FAILED: Invalid user nobody specified.', $this->log);
});

test('the lockout locks at the limit and then refuses the right password', function (): void {
    for ($attempt = 1; $attempt <= 3; ++$attempt) {
        $this->login('admin', 'wrong-' . $attempt);
    }
    expect(array_values($this->lockState()))->toBe(['3', 'on']);
    self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.  Account is locked out.", $this->log);

    $this->login('admin', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe('Your account has been locked.  Please contact your Administrator.');
    // The verified password never reached admission.
    self::assertNotContains(['admin', 1, 1], $this->userLog());
    expect(array_values($this->lockState()))->toBe(['3', 'on']);
});

test('an error during sign in still holds the floor', function (): void {
    $this->database->executeStatement('DROP TABLE user_auth');

    $started = hrtime(true);
    $this->login('admin', self::PASSWORD);

    expect($this->response()->getStatusCode())->toBe(500);
    self::assertGreaterThanOrEqual(1000, (hrtime(true) - $started) / 1e6);
});

test('an empty password counts toward the lockout', function (): void {
    $this->login('admin', '');

    expect(array_values($this->lockState()))->toBe(['1', '']);
    expect($this->userLog())->toBe([['admin', 1, 0]]);
});

test('a disabled account is refused without counting a failure', function (): void {
    $this->database->executeStatement("UPDATE user_auth SET enabled = '' WHERE id = 1");

    $this->login('admin', self::PASSWORD);

    expect($this->followedError())->toBe('Access Denied!  Login Failed.');
    expect(array_values($this->lockState()))->toBe(['0', '']);
    expect($this->userLog())->toBe([['admin', 1, 0]]);
});

test('an account without any area is refused after its success row', function (): void {
    $this->addUser(2, 'nowhere', []);

    $this->login('nowhere', self::PASSWORD);

    expect($this->followedError())->toBe('You do not have access to any area of Kadupul.  Contact your administrator.');
    expect($this->userLog())->toBe([['nowhere', 2, 1]]);
    $this->request('GET', '/logout/confirm');
    expect($this->response()->headers->get('Location'))->toBe('/login', 'no session was authenticated');
});

test('the rate limiter refuses before the lockout and writes nothing', function (): void {
    $limiter = $this->createMock(LoginRateLimiter::class);
    $limiter->expects(self::once())->method('consume')->with('127.0.0.1', 'admin', 0)
        ->willReturn(LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ADDRESS, 90));
    $this->container->set(LoginRateLimiter::class, $limiter);

    $started = hrtime(true);
    $this->login('admin', self::PASSWORD);
    $elapsed = (hrtime(true) - $started) / 1e6;

    $response = $this->response();
    expect($response->getStatusCode())->toBe(429);
    expect($response->headers->get('Retry-After'))->toBe('90');
    expect((string) $response->getContent())->toContain('Too many login attempts. Wait 2 minutes and try again.');
    self::assertGreaterThanOrEqual(1000, $elapsed);
    expect($this->userLog())->toBe([]);
    expect(array_values($this->lockState()))->toBe(['0', '']);
});

test('a cross site login is refused before the account is read', function (): void {
    $this->login('admin', self::PASSWORD, 'cross-site');

    expect($this->response()->getStatusCode())->toBe(403);
    expect($this->userLog())->toBe([]);
    expect(array_values($this->lockState()))->toBe(['0', '']);
    expect((string) $this->response()->getContent())->toContain('This login form has expired. Sign in again.');
});

test('malformed fields are a bad request', function (): void {
    $this->request('POST', '/login', ['login_username' => ['admin'], 'login_password' => self::PASSWORD, '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    expect($this->response()->getStatusCode())->toBe(400);
    expect($this->userLog())->toBe([]);
});

test('logout needs a post with its token and ends the session', function (): void {
    $this->login('admin', self::PASSWORD);
    $signedIn = $this->sessionId();

    $this->request('GET', '/logout/confirm');
    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//form[@action="/logout" and @method="post"]//input[@name="_csrf_token"]'))->toBe(1);

    $this->request('POST', '/logout', ['_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
    expect($this->response()->getStatusCode())->toBe(403);
    $this->request('GET', '/logout/confirm');
    expect($this->response()->getStatusCode())->toBe(200, 'a refused logout keeps the session');

    $this->request('POST', '/logout', ['_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(302);
    expect($this->response()->headers->get('Location'))->toBe('http://localhost/login');
    self::assertNotSame($signedIn, $this->sessionId());
    $this->request('GET', '/logout/confirm');
    expect($this->response()->headers->get('Location'))->toBe('/login');
});

test('directory realms are offered but not signed in here', function (): void {
    $this->database->executeStatement("UPDATE settings SET value = '3' WHERE name = 'auth_method'");
    $this->request('GET', '/login');
    expect($this->realmOptions())->toBe(['1' => 'Local', '2' => 'LDAP']);
    expect($this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'))->toBe('2');

    $this->request('POST', '/login', ['login_username' => 'admin', 'login_password' => self::PASSWORD, 'realm' => '2', '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(403);
    expect($this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'))->toBe('2');
    expect($this->userLog())->toBe([], 'the LDAP authenticator of stage c owns realm 2');

    $this->login('admin', self::PASSWORD, self::SAME_ORIGIN, '1');
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
});

test('domains are offered with their default', function (): void {
    $this->database->executeStatement("UPDATE settings SET value = '4' WHERE name = 'auth_method'");
    $this->database->insert('user_domains', ['domain_id' => 3, 'domain_name' => 'Corp', 'type' => 1, 'enabled' => 'on', 'defdomain' => 1, 'user_id' => 0]);
    $this->database->insert('user_domains', ['domain_id' => 4, 'domain_name' => 'Off', 'type' => 1, 'enabled' => '', 'defdomain' => 0, 'user_id' => 0]);

    $this->request('GET', '/login');

    expect($this->realmOptions())->toBe(['0' => 'Local', '1003' => 'Corp']);
    expect($this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'))->toBe('1003');
    $this->login('admin', self::PASSWORD, self::SAME_ORIGIN, '0');
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
});

test('group login options and guest views keep legacy admission', function (): void {
    $this->setting('guest_user', 'guest');
    $this->addUser(2, 'viewer', []);
    $this->database->executeStatement("UPDATE user_auth SET show_tree = 'on' WHERE id = 2");
    $this->database->insert('user_auth_group', ['id' => 1, 'name' => 'Graphs', 'enabled' => '', 'login_opts' => 3]);
    $this->database->insert('user_auth_group_members', ['group_id' => 1, 'user_id' => 2]);

    $this->login('viewer', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/kadupul/graph_view.php');
    expect($this->userLog())->toBe([['viewer', 2, 1]]);
});

test('a signed in user is sent on from the form', function (): void {
    $this->login('admin', self::PASSWORD);

    $this->request('GET', '/login');

    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
});

test('a forced change closes every other route until the password changes', function (): void {
    $this->database->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");

    $this->login('admin', self::PASSWORD);
    expect($this->response()->headers->get('Location'))->toBe('/account/password');
    $this->request('GET', '/login');
    expect($this->response()->headers->get('Location'))->toBe('/account/password', 'the gate redirects a safe request');
    $this->login('admin', 'wrong');
    $this->request('GET', '/login');
    expect($this->response()->headers->get('Location'))->toBe('/account/password', 'a failed sign-in keeps the pending change');

    $this->request('GET', '/account/password');
    expect($this->response()->getStatusCode())->toBe(200);
    expect((string) $this->response()->getContent())->toContain('*** Forced password change ***');

    $this->changePassword(self::PASSWORD, 'Another-Horse-7', 'Another-Horse-7');
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
    expect($this->database->fetchOne('SELECT must_change_password FROM user_auth WHERE id = 1'))->toBe('');
    $this->request('GET', '/account/password');
    self::assertStringNotContainsString('Forced password change', (string) $this->response()->getContent());
});

test('a change keeps this session under a new id and ends the others', function (): void {
    $this->setting('secpass_history', '2');
    $this->setting('secpass_expirepass', '30');
    $this->login('admin', self::PASSWORD);
    $other = $this->cookies;
    $this->cookies = [];
    $this->login('admin', self::PASSWORD);
    $before = $this->sessionId();
    $this->database->insert('sessions', ['id' => 'native-session', 'remote_addr' => '', 'access' => 0, 'data' => '', 'user_id' => 1, 'user_agent' => '', 'start_time' => '2026-12-01 00:00:00', 'transactions' => 0]);
    $oldHash = $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1');

    $this->changePassword(self::PASSWORD, 'Another-Horse-7', 'Another-Horse-7');

    expect($this->response()->getStatusCode())->toBe(303);
    self::assertNotSame($before, $this->sessionId());
    $this->request('GET', '/account/password');
    expect($this->response()->getStatusCode())->toBe(200, 'this session stays signed in');
    $this->cookies = $other;
    $this->request('GET', '/account/password');
    expect($this->response()->headers->get('Location'))->toBe('/login', 'the other session is signed out');

    $row = $this->database->fetchAssociative('SELECT password, password_history, lastchange FROM user_auth WHERE id = 1');
    expect($row)->toBeArray();
    expect(password_verify('Another-Horse-7', (string) $row['password']))->toBeTrue();
    expect($row['password_history'])->toBe('-1|' . $oldHash);
    expect((int) $row['lastchange'])->toBeGreaterThan(0);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM sessions WHERE user_id = 1'))->toBe(0);
    self::assertContains(['admin', 0, 3], $this->userLog());
});

test('the change keeps the legacy rule order', function (): void {
    $this->setting('secpass_history', '1');
    $this->setting('secpass_minlen', '8');
    $this->setting('secpass_reqnum', 'on');
    $this->login('admin', self::PASSWORD);

    $this->changePassword(self::PASSWORD, 'short', 'different');
    expect($this->pageError())->toBe('Password must be at least 8 characters!', 'complexity before confirmation');
    $this->changePassword(self::PASSWORD, 'NoNumbersHere', 'NoNumbersHere');
    expect($this->pageError())->toBe('Your password must contain at least 1 numerical character!');
    $this->changePassword(self::PASSWORD, self::PASSWORD, self::PASSWORD);
    expect($this->pageError())->toBe('You cannot use a previously entered password!', 'history before reuse');
    $this->changePassword(self::PASSWORD, 'Another-Horse-7', 'Another-Horse-8');
    expect($this->pageError())->toBe('Your new passwords do not match, please retype.');
    expect($this->response()->getStatusCode())->toBe(422);
});

test('a wrong current password counts and a lock ends the session', function (): void {
    $this->setting('secpass_minlen', '8');
    $this->login('admin', self::PASSWORD);

    $this->changePassword('wrong-1', 'Another-Horse-7', 'Another-Horse-7');
    expect($this->pageError())->toBe('Your current password is not correct. Please try again.');
    expect(array_values($this->lockState()))->toBe(['1', '']);
    $this->changePassword('wrong-2', 'Another-Horse-7', 'Another-Horse-7');
    $this->changePassword('wrong-3', 'Another-Horse-7', 'Another-Horse-7');

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect(array_values($this->lockState()))->toBe(['3', 'on']);
    expect($this->followedError())->toBe('Your account has been locked.  Please contact your Administrator.');
    $this->request('GET', '/account/password');
    expect($this->response()->headers->get('Location'))->toBe('/login');
});

test('a cross site password change is refused', function (): void {
    // The password_change token is session-bound, and a cross-site request
    // is refused before the token is compared.
    $this->login('admin', self::PASSWORD);

    $this->request('POST', '/account/password', [
        'current_password' => self::PASSWORD, 'password' => 'Another-Horse-7', 'password_confirm' => 'Another-Horse-7',
        '_csrf_token' => 'csrf-token',
    ], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

    expect($this->response()->getStatusCode())->toBe(403);
    expect(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')))->toBeTrue();
    expect(array_values($this->lockState()))->toBe(['0', '']);
});

test('an account that may not change its password is told and signed out only by a valid post', function (): void {
    $this->login('admin', self::PASSWORD);
    $this->request('GET', '/account/password');
    $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');
    $this->database->executeStatement("UPDATE user_auth SET password_change = '' WHERE id = 1");

    $this->request('GET', '/account/password');
    expect($this->response()->getStatusCode())->toBe(403);
    expect($this->pageError())->toBe('You are not allowed to change your password.');
    $this->request('POST', '/account/password', ['_csrf_token' => 'forged'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(403);
    $this->request('GET', '/logout/confirm');
    expect($this->response()->getStatusCode())->toBe(200, 'neither request ended the session');

    $this->request('POST', '/account/password', ['_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe('You are not allowed to change your password.');
});

test('a blank username is throttled and a blank password counts', function (): void {
    $limiter = $this->createMock(LoginRateLimiter::class);
    $limiter->expects(self::once())->method('consume')->with('127.0.0.1', '', 0)
        ->willReturn(LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ADDRESS, 30));
    $this->container->set(LoginRateLimiter::class, $limiter);

    $this->login('()', self::PASSWORD);

    expect($this->response()->getStatusCode())->toBe(429);
    expect($this->userLog())->toBe([]);
});

test('a whitespace password is no password', function (): void {
    $this->login('admin', '   ');

    expect(array_values($this->lockState()))->toBe(['1', '']);
    self::assertContains('AUTH LOGIN FAILED: No password provided for user admin', $this->log);
    self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.", $this->log);
});

test('an empty username within the limit is a failed sign in', function (): void {
    $this->login('', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    self::assertContains('AUTH LOGIN FAILED: Empty Local Username provided', $this->log);
    expect(array_values($this->lockState()))->toBe(['0', '']);
});

test('a password that fails the rules is refused when the account may not change it', function (): void {
    $this->setting('secpass_forceold', 'on');
    $this->setting('secpass_minlen', '20');
    $this->database->executeStatement("UPDATE user_auth SET password_change = '' WHERE id = 1");

    $this->login('admin', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->sessionUser())->toBeNull();
    self::assertContains('AUTH LOGIN FAILED: User admin has a password that fails the complexity rules and may not change it.', $this->log);
    self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.", $this->log);
    expect($this->userLog())->toBe([['admin', 1, 0]], 'a verified password is logged as a failed attempt');
    expect(array_values($this->lockState()))->toBe(['0', ''], 'and does not count toward the lockout');
});

test('each complexity rule and reuse have their own message', function (): void {
    $this->login('admin', self::PASSWORD);

    $this->changePassword(self::PASSWORD, 'lowercase-horse-7', 'lowercase-horse-7');
    expect($this->pageError())->toBe('Your password must contain a mix of lower case and upper case characters!');
    $this->changePassword(self::PASSWORD, 'Lowercase7horse', 'Lowercase7horse');
    expect($this->pageError())->toBe('Your password must contain at least 1 special character!');
    $this->changePassword(self::PASSWORD, self::PASSWORD, self::PASSWORD);
    expect($this->pageError())->toBe('Your new password cannot be the same as the old password. Please try again.');
    expect($this->response()->getStatusCode())->toBe(422);
});

test('malformed password change fields are a bad request', function (): void {
    $this->login('admin', self::PASSWORD);
    $this->request('GET', '/account/password');
    $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');

    $this->request('POST', '/account/password', ['_csrf_token' => [$token]], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(400);
    $this->request('POST', '/account/password', [
        'current_password' => self::PASSWORD, 'password' => ['Another-Horse-7'], 'password_confirm' => 'Another-Horse-7', '_csrf_token' => $token,
    ], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(400);
    expect(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')))->toBeTrue();
});

test('permission withdrawn during a change signs the session out', function (): void {
    $armed = false;
    $store = new DbalPasswordCredentialStore($this->database);
    $decorated = $this->createStub(PasswordCredentialStore::class);
    foreach (get_class_methods(PasswordCredentialStore::class) as $method) {
        $decorated->method($method)->willReturnCallback(function (mixed ...$arguments) use ($store, $method, &$armed): mixed {
            $result = $store->{$method}(...$arguments);
            if ($method === 'findAccountById' && $armed) {
                // An administrator clears password_change between the page's read and the change's own.
                $armed = false;
                $this->database->executeStatement("UPDATE user_auth SET password_change = '' WHERE id = ?", [$arguments[0]]);
            }

            return $result;
        });
    }
    $this->container->set(PasswordCredentialStore::class, $decorated);
    $this->login('admin', self::PASSWORD);
    $this->request('GET', '/account/password');
    $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');

    $armed = true;
    $this->request('POST', '/account/password', [
        'current_password' => self::PASSWORD, 'password' => 'Another-Horse-7', 'password_confirm' => 'Another-Horse-7', '_csrf_token' => $token,
    ], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    expect($armed)->toBeFalse('the withdrawal happened');
    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe('You are not allowed to change your password.');
    expect(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')))->toBeTrue();
});

test('the password page fails closed when reached without an account session', function (): void {
    $controller = $this->container->get(PasswordChangeController::class);
    expect($controller)->toBeInstanceOf(PasswordChangeController::class);
    $generation = CredentialGeneration::fromHex(str_repeat('a', 64));

    $response = $controller($this->directRequest('GET', null));
    expect($response->headers->get('Location'))->toBe('/login');

    $guest = new AccountUser(2, 'guest', 0, '', true, false, true, $generation);
    $response = $controller($this->directRequest('GET', new PostAuthenticationToken($guest, 'main', $guest->getRoles())));
    expect($response->headers->get('Location'))->toBe('/kadupul/graph_view.php');

    $this->addUser(3, 'directory', [8]);
    $this->database->executeStatement('UPDATE user_auth SET realm = 3 WHERE id = 3');
    $directory = new AccountUser(3, 'directory', 3, '', true, false, false, $generation);
    $request = $this->directRequest('GET', new PostAuthenticationToken($directory, 'main', $directory->getRoles()));
    $response = $controller($request);
    expect($response->headers->get('Location'))->toBe('/kadupul/index.php');
    $session = $request->getSession();
    expect($session)->toBeInstanceOf(FlashBagAwareSessionInterface::class);
    expect($session->getFlashBag()->get('error'))->toBe(['LDAP/AD based password change not supported.']);
});

test('logout and token creation refuse to run outside the firewall', function (): void {
    $logout = $this->container->get(LogoutController::class);
    expect($logout)->toBeInstanceOf(LogoutController::class);
    try {
        $logout->logout();
        self::fail('the logout route is answered by the firewall');
    } catch (\LogicException $error) {
        expect($error->getMessage())->toBe('The firewall handles logout before this controller runs.');
    }

    $authenticator = $this->container->get(LocalLoginAuthenticator::class);
    expect($authenticator)->toBeInstanceOf(LocalLoginAuthenticator::class);
    $this->expectExceptionObject(new \LogicException('The login passport lost its account.'));
    $authenticator->createToken(new Passport(new UserBadge('admin'), new PasswordCredentials(self::PASSWORD)), 'main');
});
