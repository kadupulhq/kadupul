<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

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
use PHPUnit\Framework\TestCase;

/**
 * The second-factor use cases against in-memory ports: the refusals and
 * concurrent-change outcomes that the native sign-in tests do not reach.
 */
final class TwoFactorUseCasesTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const int USER = 7;

    private TwoFactorCredentials&\PHPUnit\Framework\MockObject\MockObject $credentials;
    private SecretCipher $cipher;
    private SecondFactorAttemptLimiter&\PHPUnit\Framework\MockObject\MockObject $limiter;

    protected function setUp(): void
    {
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
    }

    public function testEnrolmentIsRefusedForAnEnrolledAccount(): void
    {
        $this->credentials->method('find')->willReturn(new TwoFactorRecord(self::USER, $this->cipher->encrypt('secret', self::USER), true, false, null));
        $this->credentials->expects($this->never())->method('savePendingSecret');

        $this->expectException(\LogicException::class);
        ($this->begin())(self::USER, 'admin');
    }

    public function testAPendingSecretUnderALostKeyIsReplaced(): void
    {
        $this->credentials->method('find')->willReturn(new TwoFactorRecord(self::USER, 'v1:7:00', false, false, null));
        $this->cipher->keyLost = true;
        $saved = null;
        $this->credentials->expects($this->once())->method('savePendingSecret')
            ->willReturnCallback(static function (int $userId, string $ciphertext) use (&$saved): bool {
                $saved = $ciphertext;

                return true;
            });

        $challenge = ($this->begin())(self::USER, 'admin');

        self::assertNotNull($saved);
        self::assertStringStartsWith('v2:7:', $saved);
        self::assertStringContainsString('secret=', $challenge->uri->uri);
    }

    public function testEnrolmentConfirmedConcurrentlyIsRefusedInsteadOfReplaced(): void
    {
        $this->credentials->method('find')->willReturn(null);
        $this->credentials->expects($this->once())->method('savePendingSecret')->willReturn(false);

        $this->expectException(\LogicException::class);
        ($this->begin())(self::USER, 'admin');
    }

    /** @return iterable<string, array{?TwoFactorRecord}> */
    public static function unconfirmable(): iterable
    {
        yield 'no record' => [null];
        yield 'reset, no secret' => [new TwoFactorRecord(self::USER, null, false, true, null)];
        yield 'already confirmed' => [new TwoFactorRecord(self::USER, 'v2:7:00', true, false, null)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfirmable')]
    public function testOnlyAPendingSecretCanBeConfirmed(?TwoFactorRecord $record): void
    {
        $this->credentials->method('find')->willReturn($record);
        $this->limiter->expects($this->never())->method('consume');

        self::assertSame(SecondFactorOutcome::NotEnrolled, ($this->confirm())(self::USER, '123456')->outcome);
    }

    public function testConfirmationIsRateLimitedBeforeTheSecretIsRead(): void
    {
        $this->credentials->method('find')->willReturn($this->pending('pending-secret-of-twenty'));
        $this->limiter->method('consume')->willReturn(42);
        $this->cipher->keyLost = true;
        $this->credentials->expects($this->never())->method('confirm');

        $result = ($this->confirm())(self::USER, '123456');

        self::assertSame(SecondFactorOutcome::RateLimited, $result->outcome);
        self::assertSame(42, $result->retryAfterSeconds);
    }

    public function testConfirmationFailsClosedWithoutTheKey(): void
    {
        $this->credentials->method('find')->willReturn($this->pending('pending-secret-of-twenty'));
        $this->cipher->keyLost = true;
        $this->credentials->expects($this->never())->method('confirm');

        self::assertSame(SecondFactorOutcome::Unavailable, ($this->confirm())(self::USER, '123456')->outcome);
    }

    public function testAConfirmationThatLosesTheRaceKeepsTheAttemptCount(): void
    {
        $secret = 'pending-secret-of-twenty';
        $this->credentials->method('find')->willReturn($this->pending($secret));
        $this->credentials->expects($this->once())->method('confirm')->willReturn(false);
        $this->limiter->expects($this->never())->method('reset');

        $result = ($this->confirm())(self::USER, Totp::code($secret, Totp::step(self::NOW)));

        self::assertSame(SecondFactorOutcome::NotEnrolled, $result->outcome);
    }

    public function testVerificationNeedsAConfirmedFactor(): void
    {
        $this->credentials->method('find')->willReturn($this->pending('pending-secret-of-twenty'));
        $this->limiter->expects($this->never())->method('consume');

        self::assertSame(SecondFactorOutcome::NotEnrolled, ($this->verify(locked: false))($this->account(), '123456')->outcome);
    }

    public function testALockSinceThePasswordStepRefusesBeforeTheLimiterOrACode(): void
    {
        $this->credentials->method('find')->willReturn(new TwoFactorRecord(self::USER, 'v2:7:00', true, false, null));
        $this->limiter->expects($this->never())->method('consume');
        $this->credentials->expects($this->never())->method('unusedRecoveryCodes');

        self::assertSame(SecondFactorOutcome::Locked, ($this->verify(locked: true))($this->account(), '123456')->outcome);
    }

    public function testARecoveryCodeSpentConcurrentlyCountsAsAWrongCode(): void
    {
        $code = RecoveryCodes::generate()[0];
        $this->credentials->method('find')->willReturn(new TwoFactorRecord(self::USER, 'v2:7:00', true, false, null));
        $this->credentials->method('unusedRecoveryCodes')->willReturn([3 => 'hash-of-first', 4 => 'hash-of-second']);
        $this->credentials->expects($this->once())->method('useRecoveryCode')->with(self::USER, 3, self::NOW)->willReturn(false);
        $this->limiter->expects($this->never())->method('reset');
        $failures = 0;

        $result = ($this->verify(locked: false, failures: $failures))($this->account(), $code);

        self::assertSame(SecondFactorOutcome::Wrong, $result->outcome);
        self::assertSame(1, $failures);
    }

    public function testARotationStopsBeforeDroppingTheOldKeyWhileASecretIsStillUnderIt(): void
    {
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

        try {
            (new RotateSecondFactorKey($keys, $this->credentials, $this->cipher))();
            self::fail('The rotation completed with a secret under the old key.');
        } catch (\RuntimeException $error) {
            self::assertSame('The secret of account 9 is still under the old key; run the rotation again.', $error->getMessage());
        }
        self::assertStringStartsWith('v2:', $stored[5]);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRangeGrace(): iterable
    {
        yield 'negative' => [-1];
        yield 'beyond the maximum' => [SetSecondFactorPolicy::MAX_GRACE_DAYS + 1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outOfRangeGrace')]
    public function testAGracePeriodOutsideTheRangeChangesNoPolicy(int $days): void
    {
        $policies = $this->createMock(TwoFactorPolicies::class);
        $policies->expects($this->never())->method('setSiteDeadline');

        $this->expectException(\InvalidArgumentException::class);
        (new SetSecondFactorPolicy($policies, $this->clock()))->site(true, $days);
    }

    private function begin(): BeginSecondFactorEnrolment
    {
        return new BeginSecondFactorEnrolment($this->credentials, $this->cipher);
    }

    private function confirm(): ConfirmSecondFactorEnrolment
    {
        return new ConfirmSecondFactorEnrolment($this->credentials, $this->cipher, $this->hasher(), $this->limiter, $this->clock());
    }

    private function verify(bool $locked, int &$failures = 0): VerifySecondFactor
    {
        $status = $this->createStub(AccountLockoutStatus::class);
        $status->method('failureLimit')->willReturn(5);
        $status->method('hasLockedEnabledAccount')->willReturn($locked);
        $failure = $this->createStub(AccountLockoutFailure::class);
        $failure->method('find')->willReturn(['id' => self::USER, 'enabled' => 'on', 'locked' => '']);
        $failure->method('increment')->willReturnCallback(static function () use (&$failures): void {
            $failures++;
        });
        $failure->method('failedAttempts')->willReturnCallback(static function () use (&$failures): int {
            return $failures;
        });

        return new VerifySecondFactor(
            $this->credentials,
            $this->cipher,
            $this->hasher(),
            $this->limiter,
            new RecordLocalLoginFailure($status, $failure),
            $this->clock(),
            new IsAccountLocked($status)
        );
    }

    private function pending(string $secret): TwoFactorRecord
    {
        return new TwoFactorRecord(self::USER, $this->cipher->encrypt($secret, self::USER), false, false, null);
    }

    private function account(): SecondFactorAccount
    {
        return new SecondFactorAccount(self::USER, 'admin', 0, '192.0.2.1');
    }

    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));

        return $clock;
    }

    /** Every recovery code verifies against the first stored hash only. */
    private function hasher(): RecoveryCodeHasher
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
}
