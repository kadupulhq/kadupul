<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Domain\TwoFactor\BaseThirtyTwo;
use Kadupul\IdentityAccess\Domain\TwoFactor\OtpAuthUri;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorPolicy;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** RFC 6238 and RFC 4648 vectors, clock skew, replay and the enrolment policy. */
final class TwoFactorDomainTest extends TestCase
{
    private const string RFC_SECRET = '12345678901234567890';

    /** @return iterable<string, array{int, string}> */
    public static function rfc6238(): iterable
    {
        yield '59' => [59, '94287082'];
        yield '1111111109' => [1111111109, '07081804'];
        yield '1111111111' => [1111111111, '14050471'];
        yield '1234567890' => [1234567890, '89005924'];
        yield '2000000000' => [2000000000, '69279037'];
        yield '20000000000' => [20000000000, '65353130'];
    }

    #[DataProvider('rfc6238')]
    public function testTheRfc6238Sha1VectorsMatch(int $time, string $code): void
    {
        self::assertSame($code, Totp::code(self::RFC_SECRET, Totp::step($time), 8));
        self::assertSame(substr($code, -6), Totp::code(self::RFC_SECRET, Totp::step($time)));
        self::assertSame(Totp::step($time), Totp::verify(self::RFC_SECRET, substr($code, -6), $time, null));
    }

    public function testOneStepOfSkewIsAcceptedAndTwoAreNot(): void
    {
        $time = 1111111111;
        $step = Totp::step($time);
        self::assertSame($step - 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 1), $time, null));
        self::assertSame($step + 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step + 1), $time, null));
        self::assertNull(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 2), $time, null));
        self::assertNull(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step + 2), $time, null));
    }

    public function testAUsedStepAndEveryEarlierStepAreRefused(): void
    {
        $time = 1234567890;
        $step = Totp::step($time);
        $code = Totp::code(self::RFC_SECRET, $step);
        self::assertSame($step, Totp::verify(self::RFC_SECRET, $code, $time, $step - 1));
        self::assertNull(Totp::verify(self::RFC_SECRET, $code, $time, $step), 'the same code again');
        self::assertNull(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 1), $time, $step), 'an older code');
        self::assertSame($step + 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step + 1), $time, $step));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'empty' => [''];
        yield 'five digits' => ['12345'];
        yield 'seven digits' => ['1234567'];
        yield 'letters' => ['12345a'];
        yield 'signed' => ['+12345'];
        yield 'unicode digits' => ["\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}"];
        yield 'NUL' => ["123\x00456"];
    }

    #[DataProvider('malformed')]
    public function testMalformedCodesAreRefused(string $code): void
    {
        self::assertNull(Totp::verify(self::RFC_SECRET, $code, 59, null));
    }

    public function testSpacesInACodeAreIgnoredAndAShortSecretIsRefused(): void
    {
        self::assertSame(1, Totp::verify(self::RFC_SECRET, '287 082', 59, null));
        self::assertNull(Totp::verify('short-secret', Totp::code('short-secret', 1), 59, null));
    }

    /** @return iterable<string, array{int, int}> */
    public static function impossibleCodes(): iterable
    {
        yield 'negative step' => [-1, 6];
        yield 'five digits' => [1, 5];
        yield 'ten digits' => [1, 10];
    }

    #[DataProvider('impossibleCodes')]
    public function testACodeIsNeverDerivedForANegativeStepOrAnUnsupportedLength(int $step, int $digits): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Totp::code(self::RFC_SECRET, $step, $digits);
    }

    public function testBase32MatchesRfc4648(): void
    {
        foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $encoded) {
            self::assertSame($encoded, BaseThirtyTwo::encode((string) $plain));
        }
    }

    public function testTheProvisioningUriEncodesTheLabelAndParameters(): void
    {
        $uri = new OtpAuthUri(self::RFC_SECRET, 'Kadupul', 'ops admin@example/1');

        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $uri->key);
        self::assertSame('otpauth://totp/Kadupul:ops%20admin%40example%2F1?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Kadupul&algorithm=SHA1&digits=6&period=30', $uri->uri);
        self::assertSame('GEZD GNBV GY3T QOJQ GEZD GNBV GY3T QOJQ', $uri->groupedKey());
    }

    public function testRecoveryCodesAreTenDistinctCodesThatNormalize(): void
    {
        $codes = RecoveryCodes::generate();

        self::assertCount(RecoveryCodes::COUNT, $codes);
        self::assertCount(RecoveryCodes::COUNT, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[A-Z2-7]{4}(?:-[A-Z2-7]{4}){3}\z/', $code);
            self::assertSame(str_replace('-', '', $code), RecoveryCodes::normalize(strtolower(str_replace('-', ' ', $code))));
        }
        self::assertNull(RecoveryCodes::normalize('123456'));
        self::assertNull(RecoveryCodes::normalize('ABCD-EFGH-IJKL-MNO1'));
        self::assertNull(RecoveryCodes::normalize('ABCD-EFGH-IJKL-MNOPQ'));
    }

    public function testThePolicyFixesOneDeadlineAndGrantsGraceUntilIt(): void
    {
        $now = 1_800_000_000;
        $none = new TwoFactorPolicy(null, []);
        self::assertNull($none->deadline());
        self::assertTrue($none->allowsRemoval());
        self::assertSame(TwoFactorRequirement::Optional, $none->requirement(false, false, $now));
        self::assertSame(TwoFactorRequirement::Verify, $none->requirement(true, false, $now));
        self::assertSame(TwoFactorRequirement::EnrolNow, $none->requirement(false, true, $now), 'an administrator reset enrols at once');

        $policy = new TwoFactorPolicy($now + 500, [$now + 100, $now + 900]);
        self::assertSame($now + 100, $policy->deadline(), 'the earliest policy that covers the account');
        self::assertFalse($policy->allowsRemoval());
        self::assertSame(TwoFactorRequirement::EnrolWithinGrace, $policy->requirement(false, false, $now + 99));
        self::assertSame(TwoFactorRequirement::EnrolNow, $policy->requirement(false, false, $now + 100));
        self::assertSame(TwoFactorRequirement::Verify, $policy->requirement(true, false, $now + 100));
    }
}
