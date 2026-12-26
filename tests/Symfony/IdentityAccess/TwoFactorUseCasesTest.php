<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\TwoFactorUseCases;

use Kadupul\IdentityAccess\Application\Command\BeginSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Command\ConfirmSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Command\RecordLocalLoginFailure;
use Kadupul\IdentityAccess\Application\Command\RotateSecondFactorKey;
use Kadupul\IdentityAccess\Application\Command\SecondFactorAccount;
use Kadupul\IdentityAccess\Application\Command\SecondFactorOutcome;
use Kadupul\IdentityAccess\Application\Command\SetSecondFactorPolicy;
use Kadupul\IdentityAccess\Application\Command\VerifySecondFactor;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutFailure;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\RecoveryCodeHasher;
use Kadupul\IdentityAccess\Application\Port\SecondFactorAttemptLimiter;
use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorKeyRing;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;
use Kadupul\IdentityAccess\Application\Port\TwoFactorRecord;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Application\Query\IsAccountLocked;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;

// The second-factor use cases against in-memory ports: the refusals and
// concurrent-change outcomes that the native sign-in tests do not reach.

const NOW = 1_800_000_000;
const USER = 7;

beforeEach(function (): void {
    $this->credentials = $this->createMock(TwoFactorCredentials::class);
    $this->limiter = $this->createMock(SecondFactorAttemptLimiter::class);
    $this->cipher = new class implements SecretCipher {
        public bool $keyLost = false;

        public function encrypt(#[\SensitiveParameter] string $plaintext, int $userId): string
        {
            return 'v2:' . $userId . ':' . bin2hex($plaintext);
        }

        public function decrypt(string $ciphertext, int $userId): string
        {
            if ($this->keyLost) {
                throw new TwoFactorUnavailable('The key file is missing.');
            }

            return (string) hex2bin(explode(':', $ciphertext, 3)[2]);
        }

        public function isCurrent(string $ciphertext): bool
        {
            return str_starts_with($ciphertext, 'v2:');
        }
    };
});

test('enrolment is refused for an enrolled account', function (): void {
    $this->credentials->method('find')->willReturn(new TwoFactorRecord(USER, $this->cipher->encrypt('secret', USER), true, false, null));
    $this->credentials->expects($this->never())->method('savePendingSecret');

    $this->expectException(\LogicException::class);
    (begin())(USER, 'admin');
});

test('a pending secret under a lost key is replaced', function (): void {
    $this->credentials->method('find')->willReturn(new TwoFactorRecord(USER, 'v1:7:00', false, false, null));
    $this->cipher->keyLost = true;
    $saved = null;
    $this->credentials->expects($this->once())->method('savePendingSecret')
        ->willReturnCallback(static function (int $userId, string $ciphertext) use (&$saved): bool {
            $saved = $ciphertext;

            return true;
        });

    $challenge = (begin())(USER, 'admin');

    expect($saved)->not->toBeNull()
        ->toStartWith('v2:7:')
        ->and($challenge->uri->uri)->toContain('secret=');
});

test('enrolment confirmed concurrently is refused instead of replaced', function (): void {
    $this->credentials->method('find')->willReturn(null);
    $this->credentials->expects($this->once())->method('savePendingSecret')->willReturn(false);

    $this->expectException(\LogicException::class);
    (begin())(USER, 'admin');
});

dataset('unconfirmable', function (): iterable {
    yield 'no record' => [null];
    yield 'reset, no secret' => [new TwoFactorRecord(USER, null, false, true, null)];
    yield 'already confirmed' => [new TwoFactorRecord(USER, 'v2:7:00', true, false, null)];
});

test('only a pending secret can be confirmed', function (?TwoFactorRecord $record): void {
    $this->credentials->method('find')->willReturn($record);
    $this->limiter->expects($this->never())->method('consume');

    expect((confirm())(USER, '123456')->outcome)->toBe(SecondFactorOutcome::NotEnrolled);
})->with('unconfirmable');

test('confirmation is rate limited before the secret is read', function (): void {
    $this->credentials->method('find')->willReturn(pending('pending-secret-of-twenty'));
    $this->limiter->method('consume')->willReturn(42);
    $this->cipher->keyLost = true;
    $this->credentials->expects($this->never())->method('confirm');

    $result = (confirm())(USER, '123456');

    expect($result->outcome)->toBe(SecondFactorOutcome::RateLimited)
        ->and($result->retryAfterSeconds)->toBe(42);
});

test('confirmation fails closed without the key', function (): void {
    $this->credentials->method('find')->willReturn(pending('pending-secret-of-twenty'));
    $this->cipher->keyLost = true;
    $this->credentials->expects($this->never())->method('confirm');

    expect((confirm())(USER, '123456')->outcome)->toBe(SecondFactorOutcome::Unavailable);
});

test('a confirmation that loses the race keeps the attempt count', function (): void {
    $secret = 'pending-secret-of-twenty';
    $this->credentials->method('find')->willReturn(pending($secret));
    $this->credentials->expects($this->once())->method('confirm')->willReturn(false);
    $this->limiter->expects($this->never())->method('reset');

    $result = (confirm())(USER, Totp::code($secret, Totp::step(NOW)));

    expect($result->outcome)->toBe(SecondFactorOutcome::NotEnrolled);
});

test('verification needs a confirmed factor', function (): void {
    $this->credentials->method('find')->willReturn(pending('pending-secret-of-twenty'));
    $this->limiter->expects($this->never())->method('consume');

    expect((verify(locked: false))(account(), '123456')->outcome)->toBe(SecondFactorOutcome::NotEnrolled);
});

test('a lock since the password step refuses before the limiter or a code', function (): void {
    $this->credentials->method('find')->willReturn(new TwoFactorRecord(USER, 'v2:7:00', true, false, null));
    $this->limiter->expects($this->never())->method('consume');
    $this->credentials->expects($this->never())->method('unusedRecoveryCodes');

    expect((verify(locked: true))(account(), '123456')->outcome)->toBe(SecondFactorOutcome::Locked);
});

test('a recovery code spent concurrently counts as a wrong code', function (): void {
    $code = RecoveryCodes::generate()[0];
    $this->credentials->method('find')->willReturn(new TwoFactorRecord(USER, 'v2:7:00', true, false, null));
    $this->credentials->method('unusedRecoveryCodes')->willReturn([3 => 'hash-of-first', 4 => 'hash-of-second']);
    $this->credentials->expects($this->once())->method('useRecoveryCode')->with(USER, 3, NOW)->willReturn(false);
    $this->limiter->expects($this->never())->method('reset');
    $failures = 0;

    $result = (verify(locked: false, failures: $failures))(account(), $code);

    expect($result->outcome)->toBe(SecondFactorOutcome::Wrong)
        ->and($failures)->toBe(1);
});

test('a rotation stops before dropping the old key while a secret is still under it', function (): void {
    $stored = [5 => 'v1:5:00', 9 => 'v1:9:00'];
    $this->credentials->method('secretsAfter')->willReturnCallback(static function (int $after, int $limit) use (&$stored): array {
        $rows = [];
        foreach ($stored as $userId => $ciphertext) {
            if ($userId > $after) {
                $rows[] = ['userId' => $userId, 'ciphertext' => $ciphertext];
            }
        }

        return array_slice($rows, 0, $limit);
    });
    // Account 9 changed its secret during the pass, so its replacement is refused.
    $this->credentials->method('replaceCiphertext')->willReturnCallback(static function (int $userId, string $old, string $new) use (&$stored): bool {
        if ($userId === 9) {
            return false;
        }
        $stored[$userId] = $new;

        return true;
    });
    $keys = $this->createMock(TwoFactorKeyRing::class);
    $keys->expects($this->once())->method('prepareRotation');
    $keys->expects($this->never())->method('completeRotation');

    expect(fn() => (new RotateSecondFactorKey($keys, $this->credentials, $this->cipher))())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The secret of account 9 is still under the old key; run the rotation again.');
    }, message: 'The rotation completed with a secret under the old key.');
    expect($stored[5])->toStartWith('v2:');
});

dataset('out of range grace', function (): iterable {
    yield 'negative' => [-1];
    yield 'beyond the maximum' => [SetSecondFactorPolicy::MAX_GRACE_DAYS + 1];
});

test('a grace period outside the range changes no policy', function (int $days): void {
    $policies = $this->createMock(TwoFactorPolicies::class);
    $policies->expects($this->never())->method('setSiteDeadline');

    $this->expectException(\InvalidArgumentException::class);
    (new SetSecondFactorPolicy($policies, clock()))->site(true, $days);
})->with('out of range grace');

function begin(): BeginSecondFactorEnrolment
{
    return new BeginSecondFactorEnrolment(test()->credentials, test()->cipher);
}

function confirm(): ConfirmSecondFactorEnrolment
{
    return new ConfirmSecondFactorEnrolment(test()->credentials, test()->cipher, hasher(), test()->limiter, clock());
}

function verify(bool $locked, int &$failures = 0): VerifySecondFactor
{
    $status = test()->createStub(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(5);
    $status->method('hasLockedEnabledAccount')->willReturn($locked);
    $failure = test()->createStub(AccountLockoutFailure::class);
    $failure->method('find')->willReturn(['id' => USER, 'enabled' => 'on', 'locked' => '']);
    $failure->method('increment')->willReturnCallback(static function () use (&$failures): void {
        $failures++;
    });
    $failure->method('failedAttempts')->willReturnCallback(static function () use (&$failures): int {
        return $failures;
    });

    return new VerifySecondFactor(
        test()->credentials,
        test()->cipher,
        hasher(),
        test()->limiter,
        new RecordLocalLoginFailure($status, $failure),
        clock(),
        new IsAccountLocked($status)
    );
}

function pending(string $secret): TwoFactorRecord
{
    return new TwoFactorRecord(USER, test()->cipher->encrypt($secret, USER), false, false, null);
}

function account(): SecondFactorAccount
{
    return new SecondFactorAccount(USER, 'admin', 0, '192.0.2.1');
}

function clock(): Clock
{
    $clock = test()->createStub(Clock::class);
    $clock->method('now')->willReturn(new \DateTimeImmutable('@' . NOW));

    return $clock;
}

/** Every recovery code verifies against the first stored hash only. */
function hasher(): RecoveryCodeHasher
{
    return new class implements RecoveryCodeHasher {
        public function hash(#[\SensitiveParameter] string $normalizedCode): string
        {
            return 'hash-of-' . $normalizedCode;
        }

        public function verify(#[\SensitiveParameter] string $normalizedCode, string $hash): bool
        {
            return $hash === 'hash-of-first';
        }
    };
}
