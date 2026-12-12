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
final class LocalLoginNativeTest extends NativeFirewallTestCase
{
    public function testTheFormIsPrivateAndCarriesTheAuthenticateToken(): void
    {
        $this->request('GET', '/login');

        $response = $this->response();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame(1, $this->nodes('//form[@id="login" and @action="/login" and @method="post"]'));
        self::assertSame(1, $this->nodes('//form[@id="login"]//input[@type="hidden" and @name="_csrf_token" and @value!=""]'));
        self::assertSame(1, $this->nodes('//form[@id="login"]//input[@name="login_username"]'));
        self::assertSame(0, $this->nodes('//select[@name="realm"]'));
    }

    public function testASuccessfulLoginRotatesTheSessionAuditsAndHoldsTheFloor(): void
    {
        // A failed attempt starts the session the login must replace.
        $this->login('admin', 'wrong');
        $before = $this->sessionId();
        self::assertNotNull($before);

        $started = hrtime(true);
        $this->login('admin', self::PASSWORD);
        $elapsed = (hrtime(true) - $started) / 1e6;

        $response = $this->response();
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/kadupul/index.php', $response->headers->get('Location'));
        self::assertGreaterThanOrEqual(1000, $elapsed);
        $after = $this->sessionId();
        self::assertNotNull($after);
        self::assertNotSame($before, $after);
        self::assertSame([['admin', 1, 0], ['admin', 1, 1]], $this->userLog());
        // A success leaves the failure count to timed recovery, as legacy did.
        self::assertSame(1, (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'));
        self::assertContains("AUTH LOGIN: User 'admin' authenticated from IP Address '127.0.0.1'", $this->log);
    }

    public function testAUserWithoutTheConsoleRealmLandsOnTheGraphs(): void
    {
        $this->addUser(2, 'viewer', [7]);

        $this->login('viewer', self::PASSWORD);

        self::assertSame('/kadupul/graph_view.php', $this->response()->headers->get('Location'));
    }

    public function testAnUnknownUserCostsTheFloorAndAuditsWithoutAnAccount(): void
    {
        $started = hrtime(true);
        $this->login('nobody', self::PASSWORD);
        $elapsed = (hrtime(true) - $started) / 1e6;

        self::assertSame(303, $this->response()->getStatusCode());
        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertGreaterThanOrEqual(1000, $elapsed);
        self::assertSame([['nobody', 0, 0]], $this->userLog());
        self::assertSame('Access Denied!  Login Failed.', $this->followedError());
        self::assertContains('AUTH LOGIN FAILED: Invalid user nobody specified.', $this->log);
    }

    public function testTheLockoutLocksAtTheLimitAndThenRefusesTheRightPassword(): void
    {
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $this->login('admin', 'wrong-' . $attempt);
        }
        self::assertSame(['3', 'on'], array_values($this->lockState()));
        self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.  Account is locked out.", $this->log);

        $this->login('admin', self::PASSWORD);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame('Your account has been locked.  Please contact your Administrator.', $this->followedError());
        // The verified password never reached admission.
        self::assertNotContains(['admin', 1, 1], $this->userLog());
        self::assertSame(['3', 'on'], array_values($this->lockState()));
    }

    public function testAnErrorDuringSignInStillHoldsTheFloor(): void
    {
        $this->database->executeStatement('DROP TABLE user_auth');

        $started = hrtime(true);
        $this->login('admin', self::PASSWORD);

        self::assertSame(500, $this->response()->getStatusCode());
        self::assertGreaterThanOrEqual(1000, (hrtime(true) - $started) / 1e6);
    }

    public function testAnEmptyPasswordCountsTowardTheLockout(): void
    {
        $this->login('admin', '');

        self::assertSame(['1', ''], array_values($this->lockState()));
        self::assertSame([['admin', 1, 0]], $this->userLog());
    }

    public function testADisabledAccountIsRefusedWithoutCountingAFailure(): void
    {
        $this->database->executeStatement("UPDATE user_auth SET enabled = '' WHERE id = 1");

        $this->login('admin', self::PASSWORD);

        self::assertSame('Access Denied!  Login Failed.', $this->followedError());
        self::assertSame(['0', ''], array_values($this->lockState()));
        self::assertSame([['admin', 1, 0]], $this->userLog());
    }

    public function testAnAccountWithoutAnyAreaIsRefusedAfterItsSuccessRow(): void
    {
        $this->addUser(2, 'nowhere', []);

        $this->login('nowhere', self::PASSWORD);

        self::assertSame('You do not have access to any area of Kadupul.  Contact your administrator.', $this->followedError());
        self::assertSame([['nowhere', 2, 1]], $this->userLog());
        $this->request('GET', '/logout/confirm');
        self::assertSame('/login', $this->response()->headers->get('Location'), 'no session was authenticated');
    }

    public function testTheRateLimiterRefusesBeforeTheLockoutAndWritesNothing(): void
    {
        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->expects(self::once())->method('consume')->with('127.0.0.1', 'admin', 0)
            ->willReturn(LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ADDRESS, 90));
        $this->container->set(LoginRateLimiter::class, $limiter);

        $started = hrtime(true);
        $this->login('admin', self::PASSWORD);
        $elapsed = (hrtime(true) - $started) / 1e6;

        $response = $this->response();
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('90', $response->headers->get('Retry-After'));
        self::assertStringContainsString('Too many login attempts. Wait 2 minutes and try again.', (string) $response->getContent());
        self::assertGreaterThanOrEqual(1000, $elapsed);
        self::assertSame([], $this->userLog());
        self::assertSame(['0', ''], array_values($this->lockState()));
    }

    public function testACrossSiteLoginIsRefusedBeforeTheAccountIsRead(): void
    {
        $this->login('admin', self::PASSWORD, 'cross-site');

        self::assertSame(403, $this->response()->getStatusCode());
        self::assertSame([], $this->userLog());
        self::assertSame(['0', ''], array_values($this->lockState()));
        self::assertStringContainsString('This login form has expired. Sign in again.', (string) $this->response()->getContent());
    }

    public function testMalformedFieldsAreABadRequest(): void
    {
        $this->request('POST', '/login', ['login_username' => ['admin'], 'login_password' => self::PASSWORD, '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertSame(400, $this->response()->getStatusCode());
        self::assertSame([], $this->userLog());
    }

    public function testLogoutNeedsAPostWithItsTokenAndEndsTheSession(): void
    {
        $this->login('admin', self::PASSWORD);
        $signedIn = $this->sessionId();

        $this->request('GET', '/logout/confirm');
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(1, $this->nodes('//form[@action="/logout" and @method="post"]//input[@name="_csrf_token"]'));

        $this->request('POST', '/logout', ['_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertSame(403, $this->response()->getStatusCode());
        $this->request('GET', '/logout/confirm');
        self::assertSame(200, $this->response()->getStatusCode(), 'a refused logout keeps the session');

        $this->request('POST', '/logout', ['_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(302, $this->response()->getStatusCode());
        self::assertSame('http://localhost/login', $this->response()->headers->get('Location'));
        self::assertNotSame($signedIn, $this->sessionId());
        $this->request('GET', '/logout/confirm');
        self::assertSame('/login', $this->response()->headers->get('Location'));
    }

    public function testDirectoryRealmsAreOfferedButNotSignedInHere(): void
    {
        $this->database->executeStatement("UPDATE settings SET value = '3' WHERE name = 'auth_method'");
        $this->request('GET', '/login');
        self::assertSame(['1' => 'Local', '2' => 'LDAP'], $this->realmOptions());
        self::assertSame('2', $this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'));

        $this->request('POST', '/login', ['login_username' => 'admin', 'login_password' => self::PASSWORD, 'realm' => '2', '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(403, $this->response()->getStatusCode());
        self::assertSame('2', $this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'));
        self::assertSame([], $this->userLog(), 'the LDAP authenticator of stage c owns realm 2');

        $this->login('admin', self::PASSWORD, self::SAME_ORIGIN, '1');
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    }

    public function testDomainsAreOfferedWithTheirDefault(): void
    {
        $this->database->executeStatement("UPDATE settings SET value = '4' WHERE name = 'auth_method'");
        $this->database->insert('user_domains', ['domain_id' => 3, 'domain_name' => 'Corp', 'type' => 1, 'enabled' => 'on', 'defdomain' => 1, 'user_id' => 0]);
        $this->database->insert('user_domains', ['domain_id' => 4, 'domain_name' => 'Off', 'type' => 1, 'enabled' => '', 'defdomain' => 0, 'user_id' => 0]);

        $this->request('GET', '/login');

        self::assertSame(['0' => 'Local', '1003' => 'Corp'], $this->realmOptions());
        self::assertSame('1003', $this->xpath()->evaluate('string(//select[@name="realm"]/option[@selected]/@value)'));
        $this->login('admin', self::PASSWORD, self::SAME_ORIGIN, '0');
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    }

    public function testGroupLoginOptionsAndGuestViewsKeepLegacyAdmission(): void
    {
        $this->setting('guest_user', 'guest');
        $this->addUser(2, 'viewer', []);
        $this->database->executeStatement("UPDATE user_auth SET show_tree = 'on' WHERE id = 2");
        $this->database->insert('user_auth_group', ['id' => 1, 'name' => 'Graphs', 'enabled' => '', 'login_opts' => 3]);
        $this->database->insert('user_auth_group_members', ['group_id' => 1, 'user_id' => 2]);

        $this->login('viewer', self::PASSWORD);

        self::assertSame('/kadupul/graph_view.php', $this->response()->headers->get('Location'));
        self::assertSame([['viewer', 2, 1]], $this->userLog());
    }

    public function testASignedInUserIsSentOnFromTheForm(): void
    {
        $this->login('admin', self::PASSWORD);

        $this->request('GET', '/login');

        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    }

    public function testAForcedChangeClosesEveryOtherRouteUntilThePasswordChanges(): void
    {
        $this->database->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");

        $this->login('admin', self::PASSWORD);
        self::assertSame('/account/password', $this->response()->headers->get('Location'));
        $this->request('GET', '/login');
        self::assertSame('/account/password', $this->response()->headers->get('Location'), 'the gate redirects a safe request');
        $this->login('admin', 'wrong');
        $this->request('GET', '/login');
        self::assertSame('/account/password', $this->response()->headers->get('Location'), 'a failed sign-in keeps the pending change');

        $this->request('GET', '/account/password');
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertStringContainsString('*** Forced password change ***', (string) $this->response()->getContent());

        $this->changePassword(self::PASSWORD, 'Another-Horse-7', 'Another-Horse-7');
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        self::assertSame('', $this->database->fetchOne('SELECT must_change_password FROM user_auth WHERE id = 1'));
        $this->request('GET', '/account/password');
        self::assertStringNotContainsString('Forced password change', (string) $this->response()->getContent());
    }

    public function testAChangeKeepsThisSessionUnderANewIdAndEndsTheOthers(): void
    {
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

        self::assertSame(303, $this->response()->getStatusCode());
        self::assertNotSame($before, $this->sessionId());
        $this->request('GET', '/account/password');
        self::assertSame(200, $this->response()->getStatusCode(), 'this session stays signed in');
        $this->cookies = $other;
        $this->request('GET', '/account/password');
        self::assertSame('/login', $this->response()->headers->get('Location'), 'the other session is signed out');

        $row = $this->database->fetchAssociative('SELECT password, password_history, lastchange FROM user_auth WHERE id = 1');
        self::assertIsArray($row);
        self::assertTrue(password_verify('Another-Horse-7', (string) $row['password']));
        self::assertSame('-1|' . $oldHash, $row['password_history']);
        self::assertGreaterThan(0, (int) $row['lastchange']);
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM sessions WHERE user_id = 1'));
        self::assertContains(['admin', 0, 3], $this->userLog());
    }

    public function testTheChangeKeepsTheLegacyRuleOrder(): void
    {
        $this->setting('secpass_history', '1');
        $this->setting('secpass_minlen', '8');
        $this->setting('secpass_reqnum', 'on');
        $this->login('admin', self::PASSWORD);

        $this->changePassword(self::PASSWORD, 'short', 'different');
        self::assertSame('Password must be at least 8 characters!', $this->pageError(), 'complexity before confirmation');
        $this->changePassword(self::PASSWORD, 'NoNumbersHere', 'NoNumbersHere');
        self::assertSame('Your password must contain at least 1 numerical character!', $this->pageError());
        $this->changePassword(self::PASSWORD, self::PASSWORD, self::PASSWORD);
        self::assertSame('You cannot use a previously entered password!', $this->pageError(), 'history before reuse');
        $this->changePassword(self::PASSWORD, 'Another-Horse-7', 'Another-Horse-8');
        self::assertSame('Your new passwords do not match, please retype.', $this->pageError());
        self::assertSame(422, $this->response()->getStatusCode());
    }

    public function testAWrongCurrentPasswordCountsAndALockEndsTheSession(): void
    {
        $this->setting('secpass_minlen', '8');
        $this->login('admin', self::PASSWORD);

        $this->changePassword('wrong-1', 'Another-Horse-7', 'Another-Horse-7');
        self::assertSame('Your current password is not correct. Please try again.', $this->pageError());
        self::assertSame(['1', ''], array_values($this->lockState()));
        $this->changePassword('wrong-2', 'Another-Horse-7', 'Another-Horse-7');
        $this->changePassword('wrong-3', 'Another-Horse-7', 'Another-Horse-7');

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame(['3', 'on'], array_values($this->lockState()));
        self::assertSame('Your account has been locked.  Please contact your Administrator.', $this->followedError());
        $this->request('GET', '/account/password');
        self::assertSame('/login', $this->response()->headers->get('Location'));
    }

    public function testACrossSitePasswordChangeIsRefused(): void
    {
        // The password_change token is session-bound, and a cross-site request
        // is refused before the token is compared.
        $this->login('admin', self::PASSWORD);

        $this->request('POST', '/account/password', [
            'current_password' => self::PASSWORD, 'password' => 'Another-Horse-7', 'password_confirm' => 'Another-Horse-7',
            '_csrf_token' => 'csrf-token',
        ], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertSame(403, $this->response()->getStatusCode());
        self::assertTrue(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')));
        self::assertSame(['0', ''], array_values($this->lockState()));
    }

    public function testAnAccountThatMayNotChangeItsPasswordIsToldAndSignedOutOnlyByAValidPost(): void
    {
        $this->login('admin', self::PASSWORD);
        $this->request('GET', '/account/password');
        $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');
        $this->database->executeStatement("UPDATE user_auth SET password_change = '' WHERE id = 1");

        $this->request('GET', '/account/password');
        self::assertSame(403, $this->response()->getStatusCode());
        self::assertSame('You are not allowed to change your password.', $this->pageError());
        $this->request('POST', '/account/password', ['_csrf_token' => 'forged'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(403, $this->response()->getStatusCode());
        $this->request('GET', '/logout/confirm');
        self::assertSame(200, $this->response()->getStatusCode(), 'neither request ended the session');

        $this->request('POST', '/account/password', ['_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame('You are not allowed to change your password.', $this->followedError());
    }

    public function testABlankUsernameIsThrottledAndABlankPasswordCounts(): void
    {
        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->expects(self::once())->method('consume')->with('127.0.0.1', '', 0)
            ->willReturn(LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ADDRESS, 30));
        $this->container->set(LoginRateLimiter::class, $limiter);

        $this->login('()', self::PASSWORD);

        self::assertSame(429, $this->response()->getStatusCode());
        self::assertSame([], $this->userLog());
    }

    public function testAWhitespacePasswordIsNoPassword(): void
    {
        $this->login('admin', '   ');

        self::assertSame(['1', ''], array_values($this->lockState()));
        self::assertContains('AUTH LOGIN FAILED: No password provided for user admin', $this->log);
        self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.", $this->log);
    }

    public function testAnEmptyUsernameWithinTheLimitIsAFailedSignIn(): void
    {
        $this->login('', self::PASSWORD);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertContains('AUTH LOGIN FAILED: Empty Local Username provided', $this->log);
        self::assertSame(['0', ''], array_values($this->lockState()));
    }

    public function testAPasswordThatFailsTheRulesIsRefusedWhenTheAccountMayNotChangeIt(): void
    {
        $this->setting('secpass_forceold', 'on');
        $this->setting('secpass_minlen', '20');
        $this->database->executeStatement("UPDATE user_auth SET password_change = '' WHERE id = 1");

        $this->login('admin', self::PASSWORD);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertNull($this->sessionUser());
        self::assertContains('AUTH LOGIN FAILED: User admin has a password that fails the complexity rules and may not change it.', $this->log);
        self::assertContains("AUTH LOGIN FAILED: Local Login Failed for user 'admin' from IP Address '127.0.0.1'.", $this->log);
        self::assertSame([['admin', 1, 0]], $this->userLog(), 'a verified password is logged as a failed attempt');
        self::assertSame(['0', ''], array_values($this->lockState()), 'and does not count toward the lockout');
    }

    public function testEachComplexityRuleAndReuseHaveTheirOwnMessage(): void
    {
        $this->login('admin', self::PASSWORD);

        $this->changePassword(self::PASSWORD, 'lowercase-horse-7', 'lowercase-horse-7');
        self::assertSame('Your password must contain a mix of lower case and upper case characters!', $this->pageError());
        $this->changePassword(self::PASSWORD, 'Lowercase7horse', 'Lowercase7horse');
        self::assertSame('Your password must contain at least 1 special character!', $this->pageError());
        $this->changePassword(self::PASSWORD, self::PASSWORD, self::PASSWORD);
        self::assertSame('Your new password cannot be the same as the old password. Please try again.', $this->pageError());
        self::assertSame(422, $this->response()->getStatusCode());
    }

    public function testMalformedPasswordChangeFieldsAreABadRequest(): void
    {
        $this->login('admin', self::PASSWORD);
        $this->request('GET', '/account/password');
        $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');

        $this->request('POST', '/account/password', ['_csrf_token' => [$token]], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(400, $this->response()->getStatusCode());
        $this->request('POST', '/account/password', [
            'current_password' => self::PASSWORD, 'password' => ['Another-Horse-7'], 'password_confirm' => 'Another-Horse-7', '_csrf_token' => $token,
        ], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(400, $this->response()->getStatusCode());
        self::assertTrue(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')));
    }

    public function testPermissionWithdrawnDuringAChangeSignsTheSessionOut(): void
    {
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

        self::assertFalse($armed, 'the withdrawal happened');
        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame('You are not allowed to change your password.', $this->followedError());
        self::assertTrue(password_verify(self::PASSWORD, (string) $this->database->fetchOne('SELECT password FROM user_auth WHERE id = 1')));
    }

    public function testThePasswordPageFailsClosedWhenReachedWithoutAnAccountSession(): void
    {
        $controller = $this->container->get(PasswordChangeController::class);
        self::assertInstanceOf(PasswordChangeController::class, $controller);
        $generation = CredentialGeneration::fromHex(str_repeat('a', 64));

        $response = $controller($this->directRequest('GET', null));
        self::assertSame('/login', $response->headers->get('Location'));

        $guest = new AccountUser(2, 'guest', 0, '', true, false, true, $generation);
        $response = $controller($this->directRequest('GET', new PostAuthenticationToken($guest, 'main', $guest->getRoles())));
        self::assertSame('/kadupul/graph_view.php', $response->headers->get('Location'));

        $this->addUser(3, 'directory', [8]);
        $this->database->executeStatement('UPDATE user_auth SET realm = 3 WHERE id = 3');
        $directory = new AccountUser(3, 'directory', 3, '', true, false, false, $generation);
        $request = $this->directRequest('GET', new PostAuthenticationToken($directory, 'main', $directory->getRoles()));
        $response = $controller($request);
        self::assertSame('/kadupul/index.php', $response->headers->get('Location'));
        $session = $request->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame(['LDAP/AD based password change not supported.'], $session->getFlashBag()->get('error'));
    }

    public function testLogoutAndTokenCreationRefuseToRunOutsideTheFirewall(): void
    {
        $logout = $this->container->get(LogoutController::class);
        self::assertInstanceOf(LogoutController::class, $logout);
        try {
            $logout->logout();
            self::fail('the logout route is answered by the firewall');
        } catch (\LogicException $error) {
            self::assertSame('The firewall handles logout before this controller runs.', $error->getMessage());
        }

        $authenticator = $this->container->get(LocalLoginAuthenticator::class);
        self::assertInstanceOf(LocalLoginAuthenticator::class, $authenticator);
        $this->expectExceptionObject(new \LogicException('The login passport lost its account.'));
        $authenticator->createToken(new Passport(new UserBadge('admin'), new PasswordCredentials(self::PASSWORD)), 'main');
    }

    private function sessionUser(): ?string
    {
        $this->request('GET', '/logout/confirm');

        return $this->response()->getStatusCode() === 200 ? 'signed in' : null;
    }

    private function changePassword(string $current, string $password, string $confirm): void
    {
        $this->request('GET', '/account/password');
        self::assertSame(200, $this->response()->getStatusCode());
        $token = $this->xpath()->evaluate('string(//form[@id="password_change"]//input[@name="_csrf_token"]/@value)');
        self::assertNotSame('', $token);
        $this->request('POST', '/account/password', [
            'current_password' => $current, 'password' => $password, 'password_confirm' => $confirm, '_csrf_token' => $token,
        ], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    private function realmOptions(): array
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
