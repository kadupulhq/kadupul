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
abstract class TwoFactorNativeFixture extends NativeFirewallTestCase
{
    protected const string SECRET = 'twenty-byte-secret!!';

    protected const string TWO_FACTOR = '/login/two-factor';

    protected string $keyDirectory;

    protected \DateTimeImmutable $now;

    /** @var list<string> */
    protected array $recoveryCodes = [];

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

    protected function account(string $action, string $code, string $token): void
    {
        $this->request('POST', '/account/two-factor', ['action' => $action, 'code' => $code, '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    protected function enrol(int $user): void
    {
        $cipher = $this->service(SecretCipher::class);
        $credentials = $this->service(TwoFactorCredentials::class);
        $hasher = $this->service(RecoveryCodeHasher::class);
        $this->recoveryCodes = RecoveryCodes::generate();
        $ciphertext = $cipher->encrypt(self::SECRET, $user);
        self::assertTrue($credentials->savePendingSecret($user, $ciphertext));
        self::assertTrue($credentials->confirm($user, $ciphertext, 1, array_map(static fn(string $code): string => $hasher->hash((string) RecoveryCodes::normalize($code)), $this->recoveryCodes)));
    }

    protected function storedSecret(int $user): string
    {
        $ciphertext = $this->database->fetchOne('SELECT secret FROM user_auth_two_factor WHERE user_id = ?', [$user]);
        self::assertIsString($ciphertext);

        return $this->service(SecretCipher::class)->decrypt($ciphertext, $user);
    }

    protected function code(): string
    {
        return Totp::code(self::SECRET, Totp::step($this->now->getTimestamp()));
    }

    protected function signIn(string $code): void
    {
        $this->login('admin', self::PASSWORD);
        self::assertSame(self::TWO_FACTOR, $this->response()->headers->get('Location'));
        $this->secondFactor($code);
    }

    protected function secondFactor(string $code): void
    {
        $this->request('GET', self::TWO_FACTOR);
        $this->request('POST', self::TWO_FACTOR, ['code' => $code, 'action' => 'verify', '_csrf_token' => $this->formToken('two_factor', false)], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    protected function formToken(string $form, bool $required = true): string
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
    protected function service(string $class): object
    {
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}

pest()->extend(TwoFactorNativeFixture::class);

test('the password alone does not sign in and the code completes under a new session', function (): void {
    $this->enrol(1);
    $this->login('admin', 'wrong');
    $anonymous = $this->sessionId();

    $this->login('admin', self::PASSWORD);

    expect($this->response()->getStatusCode())->toBe(303);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);
    $pending = $this->sessionId();
    self::assertNotNull($pending);
    self::assertNotSame($anonymous, $pending, 'the password step rotates the session');
    foreach (['/account/password', '/account/two-factor'] as $protected) {
        $this->request('GET', $protected);
        expect($this->response()->getStatusCode())->toBe(303, $protected);
        expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, $protected . ' is not reachable half signed in');
    }
    $this->request('GET', '/login');
    expect($this->response()->getStatusCode())->toBe(200, 'the login form does not treat the pending step as signed in');

    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="verify"]'))->toBe(1);
    expect($this->nodes('//form[@id="two_factor_skip"]'))->toBe(0);
    $this->secondFactor($this->code());

    expect($this->response()->getStatusCode())->toBe(303);
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
    self::assertNotSame($pending, $this->sessionId(), 'the second step rotates the session again');
    $this->request('GET', '/account/two-factor');
    expect($this->response()->getStatusCode())->toBe(200);
    self::assertContains("AUTH LOGIN: User 'admin' verified the second factor from IP Address '127.0.0.1'", $this->log);
});

test('a code is accepted once and each recovery code once', function (): void {
    $this->enrol(1);
    $code = $this->code();
    $this->signIn($code);
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');

    $this->cookies = [];
    $this->signIn($code);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'a replayed code is refused');
    $this->request('GET', self::TWO_FACTOR);
    expect($this->pageError())->toBe(TwoFactorAuthenticator::WRONG_CODE);

    $this->secondFactor(strtolower($this->recoveryCodes[0]));
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1 AND used IS NOT NULL'))->toBe(1);

    $this->cookies = [];
    $this->signIn($this->recoveryCodes[0]);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'a used recovery code is refused');
});

test('wrong codes count toward the lockout and the sixth within fifteen minutes is rate limited', function (): void {
    $this->database->update('settings', ['value' => '10'], ['name' => 'secpass_lockfailed']);
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);
    $failures = (int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1');

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->secondFactor('000000');
        expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);
    }
    expect((int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'))->toBe($failures + 5);

    $this->secondFactor($this->code());
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'the right code is refused while limited');
    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->getStatusCode())->toBe(429);
    expect((int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'))->toBe($failures + 5, 'a limited attempt is not counted');

    $this->now = $this->now->modify('+4 minutes');
    $this->secondFactor($this->code());
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'the window is fifteen minutes, not the step lifetime');
});

test('reaching the lockout with codes ends the half signed in step', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $this->secondFactor('000000');
    }

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->database->fetchOne('SELECT `locked` FROM user_auth WHERE id = 1'))->toBe('on');
    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->headers->get('Location'))->toBe('/login', 'the pending token is gone');
});

test('a credential change between the steps ends the half signed in step', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    $token = $this->formToken('two_factor');
    $this->database->update('user_auth', ['password' => password_hash('Another-Horse-7', PASSWORD_DEFAULT)], ['id' => 1]);

    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    $this->request('GET', '/account/two-factor');
    expect($this->response()->headers->get('Location'))->toBe('/login', 'the pending token was dropped');
});

test('a lock since the password step keeps the recovery code', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    $token = $this->formToken('two_factor');
    $this->database->update('user_auth', ['locked' => 'on'], ['id' => 1]);

    $this->request('POST', self::TWO_FACTOR, ['code' => $this->recoveryCodes[0], 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE used IS NOT NULL'))->toBe(0);
});

test('the half signed in step expires after five minutes', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    $token = $this->formToken('two_factor');

    $this->now = $this->now->modify('+301 seconds');
    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe(TwoFactorAuthenticator::EXPIRED);
    $this->request('GET', '/account/password');
    expect($this->response()->headers->get('Location'))->toBe('/login');
});

test('the code needs the session bound token and the matching action', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);

    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);
    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->getStatusCode())->toBe(422);
    expect($this->pageError())->toBe('This form has expired. Submit it again.');
    $token = $this->formToken('two_factor');
    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'skip', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(400, 'an enrolled account cannot skip');
    $this->request('POST', self::TWO_FACTOR, ['code' => [$this->code()], 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    self::assertNotSame('/kadupul/index.php', $this->response()->headers->get('Location'));
    $this->request('GET', '/account/two-factor');
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'none of these signed in');
    expect(TwoFactorAuthenticator::CSRF_TOKEN_ID)->toBe(CsrfTokenIds::TWO_FACTOR);

    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
});

test('after the deadline an unenrolled account must enrol and gets its recovery codes', function (): void {
    $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
    $this->login('admin', self::PASSWORD);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);

    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//form[@id="two_factor_skip"]'))->toBe(0);
    $uri = trim($this->xpath()->evaluate('string(//*[@id="two_factor_uri"])'));
    self::assertMatchesRegularExpression('#\Aotpauth://totp/Kadupul:admin\?secret=[A-Z2-7]{32}&issuer=Kadupul&algorithm=SHA1&digits=6&period=30\z#', $uri);
    $this->request('GET', self::TWO_FACTOR);
    expect(trim($this->xpath()->evaluate('string(//*[@id="two_factor_uri"])')))->toBe($uri, 'reloading keeps the pending key');
    $token = $this->formToken('two_factor');
    $this->request('POST', self::TWO_FACTOR, ['action' => 'skip', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR, 'no grace after the deadline');

    $secret = $this->storedSecret(1);
    $this->request('POST', self::TWO_FACTOR, ['code' => Totp::code($secret, Totp::step($this->now->getTimestamp())), 'action' => 'enrol', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//ol[@id="recovery_codes"]/li'))->toBe(RecoveryCodes::COUNT);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1 AND used IS NULL'))->toBe(RecoveryCodes::COUNT);
    self::assertStringNotContainsString((string) $this->xpath()->evaluate('string(//ol[@id="recovery_codes"]/li[1])'), implode('', $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery')));
    expect((string) $this->response()->headers->get('Cache-Control'))->toContain('no-store');
    $this->request('GET', '/account/two-factor');
    expect($this->response()->getStatusCode())->toBe(200);
});

test('within the grace period enrolment can wait', function (): void {
    $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() + 86400));
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    expect($this->nodes('//form[@id="two_factor_skip"]'))->toBe(1);

    $this->request('POST', self::TWO_FACTOR, ['action' => 'skip', '_csrf_token' => $this->formToken('two_factor_skip')], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
    self::assertContains("AUTH LOGIN: User 'admin' postponed second-factor enrolment from IP Address '127.0.0.1'", $this->log);
    self::assertNotContains("AUTH LOGIN: User 'admin' verified the second factor from IP Address '127.0.0.1'", $this->log);
    $this->request('GET', '/account/two-factor');
    expect($this->response()->getStatusCode())->toBe(200);
});

test('without a policy an unenrolled account signs in with the password', function (): void {
    $this->login('admin', self::PASSWORD);

    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php');
});

test('an administrator reset makes the account enrol again', function (): void {
    $this->enrol(1);
    $this->service(ResetSecondFactor::class)(1);

    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);

    expect($this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'))->toBe(1);
    expect($this->nodes('//form[@id="two_factor_skip"]'))->toBe(0);
    self::assertNotSame(self::SECRET, $this->storedSecret(1), 'a new key is issued');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'))->toBe(0);
});

test('without its key the second factor fails closed', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    $token = $this->formToken('two_factor');
    rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
    $this->service(TwoFactorKeyFile::class)->reload();

    $this->request('POST', self::TWO_FACTOR, ['code' => $this->code(), 'action' => 'verify', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);
    $this->request('GET', self::TWO_FACTOR);
    expect($this->response()->getStatusCode())->toBe(503);
    $this->request('GET', '/account/password');
    expect($this->response()->headers->get('Location'))->toBe(self::TWO_FACTOR);
});

test('an interrupted rotation keeps every secret readable and resumes', function (): void {
    $this->addUser(2, 'second', [8]);
    $this->addUser(3, 'third', [8]);
    foreach ([1, 2, 3] as $user) {
        $this->enrol($user);
    }
    $rotate = $this->service(RotateSecondFactorKey::class);

    expect($rotate(1))->toBe(['reencrypted' => 1, 'completed' => false]);
    self::assertFileExists($this->keyDirectory . '/two-factor.key.next');
    $this->signIn($this->code());
    expect($this->response()->headers->get('Location'))->toBe('/kadupul/index.php', 'sign-in works mid-rotation');

    expect($rotate())->toBe(['reencrypted' => 2, 'completed' => true]);
    self::assertFileDoesNotExist($this->keyDirectory . '/two-factor.key.next');
    $this->service(TwoFactorKeyFile::class)->reload();
    foreach ([1, 2, 3] as $user) {
        expect($this->storedSecret($user))->toBe(self::SECRET);
    }
    expect($rotate())->toBe(['reencrypted' => 3, 'completed' => true], 'each completed run is a new rotation');
});

test('turning a policy on fixes one deadline that turning it on again keeps', function (): void {
    $policy = $this->service(SetSecondFactorPolicy::class);
    $deadline = $policy->site(true, 7);
    expect($deadline)->toBe($this->now->getTimestamp() + 7 * 86400);
    $this->now = $this->now->modify('+1 day');
    expect($policy->site(true, 30))->toBe($deadline);
    expect($policy->site(false, 0))->toBeNull();
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'two_factor_enrol_by'"))->toBeFalse();

    expect($policy->group(99, true, 1))->toBeFalse('an unknown group');
    $this->database->insert('user_auth_group', ['id' => 5, 'name' => 'Operators', 'enabled' => '']);
    $this->database->insert('user_auth_group_members', ['group_id' => 5, 'user_id' => 1]);
    expect($policy->group(5, true, 0))->toBe($this->now->getTimestamp());
    $this->login('admin', self::PASSWORD);
    $this->request('GET', self::TWO_FACTOR);
    expect($this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'))->toBe(1, 'a disabled group still carries its policy');
});

test('an account enrols replaces its codes and removes the second factor from its page', function (): void {
    $this->login('admin', self::PASSWORD);
    $this->request('GET', '/account/two-factor');
    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//form[@id="two_factor_enrol"]'))->toBe(1);
    $token = $this->formToken('two_factor_enrol');
    $secret = $this->storedSecret(1);
    $code = fn(): string => Totp::code($secret, Totp::step($this->now->getTimestamp()));

    $this->account('enrol', $code(), 'csrf-token');
    expect($this->response()->getStatusCode())->toBe(403);
    $this->account('enrol', '000000', $token);
    expect($this->response()->getStatusCode())->toBe(422);
    expect((int) $this->database->fetchOne('SELECT failed_attempts FROM user_auth WHERE id = 1'))->toBe(0, 'a wrong enrolment code is not a sign-in failure');
    $this->account('enrol', $code(), $token);
    expect($this->nodes('//ol[@id="recovery_codes"]/li'))->toBe(RecoveryCodes::COUNT);
    $first = $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery WHERE user_id = 1');
    self::assertContains("AUTH User 'admin' enrolled a second factor.", $this->log);

    $this->now = $this->now->modify('+30 seconds');
    $this->account('regenerate', '000000', $token);
    expect($this->response()->getStatusCode())->toBe(422, 'a change needs a current code');
    $this->account('regenerate', $code(), $token);
    expect($this->nodes('//ol[@id="recovery_codes"]/li'))->toBe(RecoveryCodes::COUNT);
    expect(array_intersect($first, $this->database->fetchFirstColumn('SELECT code_hash FROM user_auth_two_factor_recovery WHERE user_id = 1')))->toBe([]);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'))->toBe(RecoveryCodes::COUNT);

    $this->now = $this->now->modify('+30 seconds');
    $this->account('remove', $code(), $token);
    expect($this->response()->getStatusCode())->toBe(200);
    expect($this->nodes('//form[@id="two_factor_enrol"]'))->toBe(1);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'))->toBe(0);
    expect($this->database->fetchOne('SELECT confirmed FROM user_auth_two_factor WHERE user_id = 1 AND confirmed = 1') ?: null)->toBeNull();
});

test('a policy keeps the second factor from being removed', function (): void {
    $this->enrol(1);
    $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() + 86400));
    $this->signIn($this->code());
    $this->request('GET', '/account/two-factor');
    expect($this->nodes('//form[@id="two_factor_remove"]'))->toBe(0);
    expect($this->nodes('//form[@id="two_factor_regenerate"]'))->toBe(1);
    $token = $this->formToken('two_factor_regenerate');

    $this->now = $this->now->modify('+30 seconds');
    $this->account('remove', $this->code(), $token);

    expect($this->response()->getStatusCode())->toBe(403);
    expect((string) $this->database->fetchOne('SELECT confirmed FROM user_auth_two_factor WHERE user_id = 1'))->toBe('1');
});

test('opening an expired step starts again from the password', function (): void {
    $this->enrol(1);
    $this->login('admin', self::PASSWORD);

    $this->now = $this->now->modify('+301 seconds');
    $this->request('GET', self::TWO_FACTOR);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe(TwoFactorAuthenticator::EXPIRED);
});

test('an enrolment step without its key is reported and logged', function (): void {
    $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
    $this->login('admin', self::PASSWORD);
    rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
    $this->service(TwoFactorKeyFile::class)->reload();

    $this->request('GET', self::TWO_FACTOR);

    expect($this->response()->getStatusCode())->toBe(503);
    expect($this->pageError())->toBe(TwoFactorAuthenticator::UNAVAILABLE);
    expect($this->nodes('//form[@id="two_factor"]//input[@name="action" and @value="enrol"]'))->toBe(0);
    expect(array_filter($this->log, static fn(string $line): bool => str_starts_with($line, "AUTH LOGIN FAILED: The second factor of user 'admin' is unavailable: ")))->toHaveCount(1);
});

test('an account enrolled since the password step starts again to verify', function (): void {
    $this->setting('two_factor_enrol_by', (string) ($this->now->getTimestamp() - 1));
    $this->login('admin', self::PASSWORD);
    $this->enrol(1);

    $this->request('GET', self::TWO_FACTOR);

    expect($this->response()->headers->get('Location'))->toBe('/login');
    expect($this->followedError())->toBe(TwoFactorAuthenticator::EXPIRED);
});

test('a forced password change outlasts the second factor', function (): void {
    $this->database->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");
    $this->enrol(1);

    $this->signIn($this->code());

    expect($this->response()->headers->get('Location'))->toBe('/account/password');
    $this->request('GET', '/account/two-factor');
    expect($this->response()->headers->get('Location'))->toBe('/account/password');
});

test('the account page refuses malformed fields and reports a missing key', function (): void {
    $this->login('admin', self::PASSWORD);
    $this->request('GET', '/account/two-factor');
    $token = $this->formToken('two_factor_enrol');

    $this->request('POST', '/account/two-factor', ['action' => ['enrol'], 'code' => '000000', '_csrf_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    expect($this->response()->getStatusCode())->toBe(400);
    $this->account('verify', '000000', $token);
    expect($this->response()->getStatusCode())->toBe(400, 'only enrol, regenerate and remove are account actions');
    expect($this->nodes('//form[@id="two_factor_enrol"]'))->toBe(1);

    rename($this->keyDirectory . '/two-factor.key', $this->keyDirectory . '/moved.key');
    $this->service(TwoFactorKeyFile::class)->reload();
    $this->database->delete('user_auth_two_factor', ['user_id' => 1]);
    $this->request('GET', '/account/two-factor');
    expect($this->response()->getStatusCode())->toBe(503);
    expect($this->pageError())->toBe(TwoFactorAuthenticator::UNAVAILABLE);
    expect($this->nodes('//form[@id="two_factor_enrol"]'))->toBe(0);
});

test('recovery codes are not issued for a factor removed meanwhile', function (): void {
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

    expect($this->response()->getStatusCode())->toBe(409);
    expect($this->nodes('//ol[@id="recovery_codes"]/li'))->toBe(0);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_two_factor_recovery WHERE user_id = 1'))->toBe(0);
    self::assertNotContains("AUTH User 'admin' replaced the second-factor recovery codes.", $this->log);
});

test('the second factor routes fail closed without the firewall', function (): void {
    $account = $this->service(AccountTwoFactorController::class);
    try {
        $account($this->directRequest('GET', null));
        self::fail('the account page needs a signed-in account');
    } catch (\LogicException $error) {
        expect($error->getMessage())->toBe('The firewall admits only a signed-in account here.');
    }

    $user = new AccountUser(1, 'admin', 0, '', true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
    $pending = new TwoFactorPendingToken($user, 'main', $this->now->getTimestamp(), false);
    $step = $this->service(TwoFactorController::class);
    $response = $step($this->directRequest('POST', $pending), $this->service(AuthenticationUtils::class));
    expect($response->headers->get('Location'))->toBe(self::TWO_FACTOR, 'a code is only ever checked by the authenticator');

    $this->expectExceptionObject(new \LogicException('No second factor is pending.'));
    $this->service(TwoFactorAuthenticator::class)->authenticate($this->directRequest('POST', null));
});
