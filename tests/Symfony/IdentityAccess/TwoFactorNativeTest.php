<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Application\Command\ResetSecondFactor;
use Kadupul\IdentityAccess\Application\Command\RotateSecondFactorKey;
use Kadupul\IdentityAccess\Application\Command\SetSecondFactorPolicy;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\RecoveryCodeHasher;
use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalTwoFactorCredentials;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller\AccountTwoFactorController;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller\TwoFactorController;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenIds;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The second factor on the session firewall (ADR 0015, decision 8): the
 * password step leaves a restricted token that is not authenticated, the
 * code completes the sign-in under a new session ID, and wrong codes,
 * replays, expiry, enrolment policy, administrator reset and key rotation
 * behave as decided.
 */
final class TwoFactorNativeTest extends NativeFirewallTestCase
{
    private const string SECRET = 'twenty-byte-secret!!';
    private const string TWO_FACTOR = '/login/two-factor';

    private string $keyDirectory;
    private \DateTimeImmutable $now;
    /** @var list<string> */
    private array $recoveryCodes = [];

    protected function setUp(): void
    {
        $this->keyDirectory = sys_get_temp_dir() . '/two-factor-native-' . bin2hex(random_bytes(6));
        mkdir($this->keyDirectory, 0o700);
        parent::setUp();
        $this->now = new \DateTimeImmutable('@' . time());
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturnCallback(fn(): \DateTimeImmutable => $this->now);
        $this->container->set(Clock::class, $clock);
        self::assertTrue($this->service(TwoFactorKeyFile::class)->generate());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove($this->keyDirectory);
    }

    #[\Override]
    protected function configurationValues(): array
    {
        return ['path_two_factor_key' => $this->keyDirectory . '/two-factor.key'] + parent::configurationValues();
    }

    public function testThePasswordAloneDoesNotSignInAndTheCodeCompletesUnderANewSession(): void
    {
        $this->enrol(1);
        $this->login('admin', 'wrong');
        $anonymous = $this->sessionId();

        $this->login('admin', self::PASSWORD);

        self::assertSame(303, $this->response()->getStatusCode());
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        $pending = $this->sessionId();
        self::assertNotNull($pending);
        self::assertNotSame($anonymous, $pending, 'the password step rotates the session');
        foreach (['/account/password', '/account/two-factor'] as $protected) {
            $this->request('GET', $protected);
            self::assertSame(303, $this->response()->getStatusCode(), $protected);
            self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), $protected . ' is not reachable half signed in');
        }
        $this->request('GET', '/login');
        self::assertSame(200, $this->response()->getStatusCode(), 'the login form does not treat the pending step as signed in');

        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(1, $this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="verify"]'));
        self::assertSame(0, $this->nodes('//form[@id="two_factor_skip"]'));
        $this->secondFactor($this->code());

        self::assertSame(303, $this->response()->getStatusCode());
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        self::assertNotSame($pending, $this->sessionId(), 'the second step rotates the session again');
        $this->request('GET', '/account/two-factor');
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertContains("AUTH LOGIN: User 'admin' verified the second factor from IP Address '127.0.0.1'", $this->log);
    }

    public function testACodeIsAcceptedOnceAndEachRecoveryCodeOnce(): void
    {
        $this->enrol(1);
        $code = $this->code();
        $this->signIn($code);
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));

        $this->cookies = [];
        $this->signIn($code);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'a replayed code is refused');
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(TwoFactorAuthenticator::WRONG_CODE, $this->pageError());

        $this->secondFactor(strtolower($this->recoveryCodes[0]));
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1 AND used IS NOT NULL'));

        $this->cookies = [];
        $this->signIn($this->recoveryCodes[0]);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'a used recovery code is refused');
    }

    public function testWrongCodesCountTowardTheLockoutAndTheSixthWithinFifteenMinutesIsRateLimited(): void
    {
        $this->database->update('settings', ['value' => '10'], ['name' => 'secpass_lockfailed']);
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);
        $failures = (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->secondFactor('000000');
            self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        }
        self::assertSame($failures + 5, (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'));

        $this->secondFactor($this->code());
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'the right code is refused while limited');
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(429, $this->response()->getStatusCode());
        self::assertSame($failures + 5, (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'), 'a limited attempt is not counted');

        $this->now = $this->now->modify('+4 minutes');
        $this->secondFactor($this->code());
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'the window is fifteen minutes, not the step lifetime');
    }

    public function testReachingTheLockoutWithCodesEndsTheHalfSignedInStep(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->secondFactor('000000');
        }

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame('on', $this->database->fetchOne('SELECT `locked` FROM user_auth WHERE id = 1'));
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame('/login', $this->response()->headers->get('Location'), 'the pending token is gone');
    }

    public function testACredentialChangeBetweenTheStepsEndsTheHalfSignedInStep(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        $token = $this->formToken('two_factor');
        $this->database->update('user_auth', ['password' => password_hash('Another-Horse-7', PASSWORD_DEFAULT)], ['id' => 1]);

        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        $this->request('GET', '/account/two-factor');
        self::assertSame('/login', $this->response()->headers->get('Location'), 'the pending token was dropped');
    }

    public function testALockSinceThePasswordStepKeepsTheRecoveryCode(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        $token = $this->formToken('two_factor');
        $this->database->update('user_auth', ['locked' => 'on'], ['id' => 1]);

        $this->request('POST', self::TWO_FACTOR, ['code' => $this->recoveryCodes[0], 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE used IS NOT NULL'));
    }

    public function testTheHalfSignedInStepExpiresAfterFiveMinutes(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        $token = $this->formToken('two_factor');

        $this->now = $this->now->modify('+301 seconds');
        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame(TwoFactorAuthenticator::EXPIRED, $this->followedError());
        $this->request('GET', '/account/password');
        self::assertSame('/login', $this->response()->headers->get('Location'));
    }

    public function testTheCodeNeedsTheSessionBoundTokenAndTheMatchingAction(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);

        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(422, $this->response()->getStatusCode());
        self::assertSame('This form has expired. Submit it again.', $this->pageError());
        $token = $this->formToken('two_factor');
        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'skip', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(400, $this->response()->getStatusCode(), 'an enrolled account cannot skip');
        $this->request('POST', self::TWO_FACTOR, ['code' => [$this->code()], 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        $this->request('GET', '/account/two-factor');
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'none of these signed in');
        self::assertSame(CsrfTokenIds::TWO_FACTOR, TwoFactorAuthenticator::CSRF_TOKEN_ID);

        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    }

    public function testAfterTheDeadlineAnUnenrolledAccountMustEnrolAndGetsItsRecoveryCodes(): void
    {
        $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
        $this->login('admin', self::PASSWORD);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));

        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(0, $this->nodes('//form[@id="two_factor_skip"]'));
        $uri = trim($this->xpath()->evaluate('string(//*[@id="two_factor_uri"])'));
        self::assertMatchesRegularExpression('#\Aotpauth://totp/Kadupul:admin\?secret=[A-Z2-7]{32}&issuer=Kadupul&algorithm=SHA1&digits=6&period=30\z#', $uri);
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame($uri, trim($this->xpath()->evaluate('string(//*[@id="two_factor_uri"])')), 'reloading keeps the pending key');
        $token = $this->formToken('two_factor');
        $this->request('POST', self::TWO_FACTOR, ['action' => 'skip', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'), 'no grace after the deadline');

        $secret = $this->storedSecret(1);
        $this->request('POST', self::TWO_FACTOR, ['code' => Totp::code($secret, Totp::step($this->now->getTimestamp())), 'action' => 'enrol', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(RecoveryCodes::COUNT, $this->nodes('//ol[@id="recovery_codes"]/li'));
        self::assertSame(RecoveryCodes::COUNT, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1 AND used IS NULL'));
        self::assertStringNotContainsString((string) $this->xpath()->evaluate('string(//ol[@id="recovery_codes"]/li[1])'), implode('', $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery')));
        self::assertStringContainsString('no-store', (string) $this->response()->headers->get('Cache-Control'));
        $this->request('GET', '/account/two-factor');
        self::assertSame(200, $this->response()->getStatusCode());
    }

    public function testWithinTheGracePeriodEnrolmentCanWait(): void
    {
        $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() + 86400));
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(1, $this->nodes('//form[@id="two_factor_skip"]'));

        $this->request('POST', self::TWO_FACTOR, ['action' => 'skip', '_csrf_token' => $this->formToken('two_factor_skip')], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
        self::assertContains("AUTH LOGIN: User 'admin' postponed second-factor enrolment from IP Address '127.0.0.1'", $this->log);
        self::assertNotContains("AUTH LOGIN: User 'admin' verified the second factor from IP Address '127.0.0.1'", $this->log);
        $this->request('GET', '/account/two-factor');
        self::assertSame(200, $this->response()->getStatusCode());
    }

    public function testWithoutAPolicyAnUnenrolledAccountSignsInWithThePassword(): void
    {
        $this->login('admin', self::PASSWORD);

        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    }

    public function testAnAdministratorResetMakesTheAccountEnrolAgain(): void
    {
        $this->enrol(1);
        $this->service(ResetSecondFactor::class)(1);

        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);

        self::assertSame(1, $this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'));
        self::assertSame(0, $this->nodes('//form[@id="two_factor_skip"]'));
        self::assertNotSame(self::SECRET, $this->storedSecret(1), 'a new key is issued');
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'));
    }

    public function testWithoutItsKeyTheSecondFactorFailsClosed(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        $token = $this->formToken('two_factor');
        rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
        $this->service(TwoFactorKeyFile::class)->reload();

        $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(503, $this->response()->getStatusCode());
        $this->request('GET', '/account/password');
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
    }

    public function testAnInterruptedRotationKeepsEverySecretReadableAndResumes(): void
    {
        $this->addUser(2, 'second', [8]);
        $this->addUser(3, 'third', [8]);
        foreach ([1, 2, 3] as $user) {
            $this->enrol($user);
        }
        $rotate = $this->service(RotateSecondFactorKey::class);

        self::assertSame(['reencrypted' => 1, 'completed' => false], $rotate(1));
        self::assertFileExists($this->keyDirectory . '/two-factor.key.next');
        $this->signIn($this->code());
        self::assertSame('/kadupul/index.php', $this->response()->headers->get('Location'), 'sign-in works mid-rotation');

        self::assertSame(['reencrypted' => 2, 'completed' => true], $rotate());
        self::assertFileDoesNotExist($this->keyDirectory . '/two-factor.key.next');
        $this->service(TwoFactorKeyFile::class)->reload();
        foreach ([1, 2, 3] as $user) {
            self::assertSame(self::SECRET, $this->storedSecret($user));
        }
        self::assertSame(['reencrypted' => 3, 'completed' => true], $rotate(), 'each completed run is a new rotation');
    }

    public function testTurningAPolicyOnFixesOneDeadlineThatTurningItOnAgainKeeps(): void
    {
        $policy = $this->service(SetSecondFactorPolicy::class);
        $deadline = $policy->site(true, 7);
        self::assertSame($this->now->getTimestamp() + 7 * 86400, $deadline);
        $this->now = $this->now->modify('+1 day');
        self::assertSame($deadline, $policy->site(true, 30));
        self::assertNull($policy->site(false, 0));
        self::assertFalse($this->database->fetchOne("SELECT value FROM settings WHERE name = 'two_factor_enrol_by'"));

        self::assertFalse($policy->group(99, true, 1), 'an unknown group');
        $this->database->insert('user_auth_group', ['id' => 5, 'name' => 'Operators', 'enabled' => '']);
        $this->database->insert('user_auth_group_members', ['group_id' => 5, 'user_id' => 1]);
        self::assertSame($this->now->getTimestamp(), $policy->group(5, true, 0));
        $this->login('admin', self::PASSWORD);
        $this->request('GET', self::TWO_FACTOR);
        self::assertSame(1, $this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'), 'a disabled group still carries its policy');
    }

    public function testAnAccountEnrolsReplacesItsCodesAndRemovesTheSecondFactorFromItsPage(): void
    {
        $this->login('admin', self::PASSWORD);
        $this->request('GET', '/account/two-factor');
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(1, $this->nodes('//form[@id="two_factor_enrol"]'));
        $token = $this->formToken('two_factor_enrol');
        $secret = $this->storedSecret(1);
        $code = fn(): string => Totp::code($secret, Totp::step($this->now->getTimestamp()));

        $this->account('enrol', $code(), 'csrf-token');
        self::assertSame(403, $this->response()->getStatusCode());
        $this->account('enrol', '000000', $token);
        self::assertSame(422, $this->response()->getStatusCode());
        self::assertSame(0, (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'), 'a wrong enrolment code is not a sign-in failure');
        $this->account('enrol', $code(), $token);
        self::assertSame(RecoveryCodes::COUNT, $this->nodes('//ol[@id="recovery_codes"]/li'));
        $first = $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery WHERE user_id = 1');
        self::assertContains("AUTH User 'admin' enrolled a second factor.", $this->log);

        $this->now = $this->now->modify('+30 seconds');
        $this->account('regenerate', '000000', $token);
        self::assertSame(422, $this->response()->getStatusCode(), 'a change needs a current code');
        $this->account('regenerate', $code(), $token);
        self::assertSame(RecoveryCodes::COUNT, $this->nodes('//ol[@id="recovery_codes"]/li'));
        self::assertSame([], array_intersect($first, $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery WHERE user_id = 1')));
        self::assertSame(RecoveryCodes::COUNT, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'));

        $this->now = $this->now->modify('+30 seconds');
        $this->account('remove', $code(), $token);
        self::assertSame(200, $this->response()->getStatusCode());
        self::assertSame(1, $this->nodes('//form[@id="two_factor_enrol"]'));
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'));
        self::assertNull($this->database->fetchOne('SELECT confirmed FROM user_auth_two_factor WHERE user_id = 1 AND confirmed = 1') ?: null);
    }

    public function testAPolicyKeepsTheSecondFactorFromBeingRemoved(): void
    {
        $this->enrol(1);
        $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() + 86400));
        $this->signIn($this->code());
        $this->request('GET', '/account/two-factor');
        self::assertSame(0, $this->nodes('//form[@id="two_factor_remove"]'));
        self::assertSame(1, $this->nodes('//form[@id="two_factor_regenerate"]'));
        $token = $this->formToken('two_factor_regenerate');

        $this->now = $this->now->modify('+30 seconds');
        $this->account('remove', $this->code(), $token);

        self::assertSame(403, $this->response()->getStatusCode());
        self::assertSame('1', (string) $this->database->fetchOne('SELECT confirmed FROM user_auth_two_factor WHERE user_id = 1'));
    }

    public function testOpeningAnExpiredStepStartsAgainFromThePassword(): void
    {
        $this->enrol(1);
        $this->login('admin', self::PASSWORD);

        $this->now = $this->now->modify('+301 seconds');
        $this->request('GET', self::TWO_FACTOR);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame(TwoFactorAuthenticator::EXPIRED, $this->followedError());
    }

    public function testAnEnrolmentStepWithoutItsKeyIsReportedAndLogged(): void
    {
        $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
        $this->login('admin', self::PASSWORD);
        rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
        $this->service(TwoFactorKeyFile::class)->reload();

        $this->request('GET', self::TWO_FACTOR);

        self::assertSame(503, $this->response()->getStatusCode());
        self::assertSame(TwoFactorAuthenticator::UNAVAILABLE, $this->pageError());
        self::assertSame(0, $this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'));
        self::assertCount(1, array_filter($this->log, static fn(string $line): bool => str_starts_with($line, "AUTH LOGIN FAILED: The second factor of user 'admin' is unavailable: ")));
    }

    public function testAnAccountEnrolledSinceThePasswordStepStartsAgainToVerify(): void
    {
        $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
        $this->login('admin', self::PASSWORD);
        $this->enrol(1);

        $this->request('GET', self::TWO_FACTOR);

        self::assertSame('/login', $this->response()->headers->get('Location'));
        self::assertSame(TwoFactorAuthenticator::EXPIRED, $this->followedError());
    }

    public function testAForcedPasswordChangeOutlastsTheSecondFactor(): void
    {
        $this->database->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");
        $this->enrol(1);

        $this->signIn($this->code());

        self::assertSame('/account/password', $this->response()->headers->get('Location'));
        $this->request('GET', '/account/two-factor');
        self::assertSame('/account/password', $this->response()->headers->get('Location'));
    }

    public function testTheAccountPageRefusesMalformedFieldsAndReportsAMissingKey(): void
    {
        $this->login('admin', self::PASSWORD);
        $this->request('GET', '/account/two-factor');
        $token = $this->formToken('two_factor_enrol');

        $this->request('POST', '/account/two-factor', ['action' => ['enrol'], 'code' => '000000', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertSame(400, $this->response()->getStatusCode());
        $this->account('verify', '000000', $token);
        self::assertSame(400, $this->response()->getStatusCode(), 'only enrol, regenerate and remove are account actions');
        self::assertSame(1, $this->nodes('//form[@id="two_factor_enrol"]'));

        rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
        $this->service(TwoFactorKeyFile::class)->reload();
        $this->database->delete('user_auth_two_factor', ['user_id' => 1]);
        $this->request('GET', '/account/two-factor');
        self::assertSame(503, $this->response()->getStatusCode());
        self::assertSame(TwoFactorAuthenticator::UNAVAILABLE, $this->pageError());
        self::assertSame(0, $this->nodes('//form[@id="two_factor_enrol"]'));
    }

    public function testRecoveryCodesAreNotIssuedForAFactorRemovedMeanwhile(): void
    {
        $armed = false;
        $credentials = new DbalTwoFactorCredentials($this->database);
        $racing = $this->createStub(TwoFactorCredentials::class);
        foreach (get_class_methods(TwoFactorCredentials::class) as $method) {
            $racing->method($method)->willReturnCallback(static function (mixed ...$arguments) use ($credentials, $method, &$armed): mixed {
                if ($method === 'replaceRecoveryCodes' && $armed) {
                    // Another session removed the factor after this one verified its code.
                    $credentials->remove($arguments[0]);
                }

                return $credentials->{$method}(...$arguments);
            });
        }
        $this->container->set(TwoFactorCredentials::class, $racing);
        $this->enrol(1);
        $this->signIn($this->code());
        $this->request('GET', '/account/two-factor');
        $token = $this->formToken('two_factor_regenerate');

        $armed = true;
        $this->now = $this->now->modify('+30 seconds');
        $this->account('regenerate', $this->code(), $token);

        self::assertSame(409, $this->response()->getStatusCode());
        self::assertSame(0, $this->nodes('//ol[@id="recovery_codes"]/li'));
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'));
        self::assertNotContains("AUTH User 'admin' replaced the second-factor recovery codes.", $this->log);
    }

    public function testTheSecondFactorRoutesFailClosedWithoutTheFirewall(): void
    {
        $account = $this->service(AccountTwoFactorController::class);
        try {
            $account($this->directRequest('GET', null));
            self::fail('the account page needs a signed-in account');
        } catch (\LogicException $error) {
            self::assertSame('The firewall admits only a signed-in account here.', $error->getMessage());
        }

        $user = new AccountUser(1, 'admin', 0, '', true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
        $pending = new TwoFactorPendingToken($user, 'main', $this->now->getTimestamp(), false);
        $step = $this->service(TwoFactorController::class);
        $response = $step($this->directRequest('POST', $pending), $this->service(AuthenticationUtils::class));
        self::assertSame(self::TWO_FACTOR, $response->headers->get('Location'), 'a code is only ever checked by the authenticator');

        $this->expectExceptionObject(new \LogicException('No second factor is pending.'));
        $this->service(TwoFactorAuthenticator::class)->authenticate($this->directRequest('POST', null));
    }

    private function account(string $action, string $code, string $token): void
    {
        $this->request('POST', '/account/two-factor', ['action' => $action, 'code' => $code, '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    private function enrol(int $user): void
    {
        $cipher = $this->service(SecretCipher::class);
        $credentials = $this->service(TwoFactorCredentials::class);
        $hasher = $this->service(RecoveryCodeHasher::class);
        $this->recoveryCodes = RecoveryCodes::generate();
        $ciphertext = $cipher->encrypt(self::SECRET, $user);
        self::assertTrue($credentials->savePendingSecret($user, $ciphertext));
        self::assertTrue($credentials->confirm($user, $ciphertext, 1, array_map(static fn(string $code): string => $hasher->hash((string) RecoveryCodes::normalize($code)), $this->recoveryCodes)));
    }

    private function storedSecret(int $user): string
    {
        $ciphertext = $this->database->fetchOne('SELECT secret FROM user_auth_two_factor WHERE user_id = ?', [$user]);
        self::assertIsString($ciphertext);

        return $this->service(SecretCipher::class)->decrypt($ciphertext, $user);
    }

    private function code(): string
    {
        return Totp::code(self::SECRET, Totp::step($this->now->getTimestamp()));
    }

    private function signIn(string $code): void
    {
        $this->login('admin', self::PASSWORD);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        $this->secondFactor($code);
    }

    private function secondFactor(string $code): void
    {
        $this->request('GET', self::TWO_FACTOR);
        $this->request('POST', self::TWO_FACTOR, ['code' => $code, 'action' => 'verify', '_csrf_token' => $this->formToken('two_factor', false)], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    private function formToken(string $form, bool $required = true): string
    {
        $token = (string) $this->xpath()->evaluate('string(//form[@id="' . $form . '"]//input[@name="_csrf_token"]/@value)');
        if ($required) {
            self::assertNotSame('', $token);
        }

        return $token;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
