<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\TwoFactorDomain;

use Kadupul\IdentityAccess\Domain\TwoFactor\BaseThirtyTwo;
use Kadupul\IdentityAccess\Domain\TwoFactor\OtpAuthUri;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorPolicy;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;

// RFC 6238 and RFC 4648 vectors, clock skew, replay and the enrolment policy.

const RFC_SECRET = '12345678901234567890';

dataset('rfc 6238', function (): iterable {
    yield '59' => [59, '94287082'];
    yield '1111111109' => [1111111109, '07081804'];
    yield '1111111111' => [1111111111, '14050471'];
    yield '1234567890' => [1234567890, '89005924'];
    yield '2000000000' => [2000000000, '69279037'];
    yield '20000000000' => [20000000000, '65353130'];
});

test('the rfc 6238 sha1 vectors match', function (int $time, string $code): void {
    expect(Totp::code(RFC_SECRET, Totp::step($time), 8))->toBe($code)
        ->and(Totp::code(RFC_SECRET, Totp::step($time)))->toBe(substr($code, -6))
        ->and(Totp::verify(RFC_SECRET, substr($code, -6), $time, null))->toBe(Totp::step($time));
})->with('rfc 6238');

test('one step of skew is accepted and two are not', function (): void {
    $time = 1111111111;
    $step = Totp::step($time);
    expect(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step - 1), $time, null))->toBe($step - 1)
        ->and(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step + 1), $time, null))->toBe($step + 1)
        ->and(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step - 2), $time, null))->toBeNull()
        ->and(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step + 2), $time, null))->toBeNull();
});

test('a used step and every earlier step are refused', function (): void {
    $time = 1234567890;
    $step = Totp::step($time);
    $code = Totp::code(RFC_SECRET, $step);
    expect(Totp::verify(RFC_SECRET, $code, $time, $step - 1))->toBe($step)
        ->and(Totp::verify(RFC_SECRET, $code, $time, $step))->toBeNull('the same code again')
        ->and(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step - 1), $time, $step))->toBeNull('an older code')
        ->and(Totp::verify(RFC_SECRET, Totp::code(RFC_SECRET, $step + 1), $time, $step))->toBe($step + 1);
});

dataset('malformed', function (): iterable {
    yield 'empty' => [''];
    yield 'five digits' => ['12345'];
    yield 'seven digits' => ['1234567'];
    yield 'letters' => ['12345a'];
    yield 'signed' => ['+12345'];
    yield 'unicode digits' => ["\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}"];
    yield 'NUL' => ["123\x00456"];
});

test('malformed codes are refused', function (string $code): void {
    expect(Totp::verify(RFC_SECRET, $code, 59, null))->toBeNull();
})->with('malformed');

test('spaces in a code are ignored and a short secret is refused', function (): void {
    expect(Totp::verify(RFC_SECRET, '287 082', 59, null))->toBe(1)
        ->and(Totp::verify('short-secret', Totp::code('short-secret', 1), 59, null))->toBeNull();
});

dataset('impossible codes', function (): iterable {
    yield 'negative step' => [-1, 6];
    yield 'five digits' => [1, 5];
    yield 'ten digits' => [1, 10];
});

test('a code is never derived for a negative step or an unsupported length', function (int $step, int $digits): void {
    $this->expectException(\InvalidArgumentException::class);
    Totp::code(RFC_SECRET, $step, $digits);
})->with('impossible codes');

test('base 32 matches rfc 4648', function (): void {
    foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $encoded) {
        expect(BaseThirtyTwo::encode((string) $plain))->toBe($encoded);
    }
});

test('the provisioning uri encodes the label and parameters', function (): void {
    $uri = new OtpAuthUri(RFC_SECRET, 'Kadupul', 'ops admin@example/1');

    expect($uri->key)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and($uri->uri)->toBe('otpauth://totp/Kadupul:ops%20admin%40example%2F1?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Kadupul&algorithm=SHA1&digits=6&period=30')
        ->and($uri->groupedKey())->toBe('GEZD GNBV GY3T QOJQ GEZD GNBV GY3T QOJQ');
});

test('recovery codes are ten distinct codes that normalize', function (): void {
    $codes = RecoveryCodes::generate();

    expect($codes)->toHaveCount(RecoveryCodes::COUNT)
        ->and(array_unique($codes))->toHaveCount(RecoveryCodes::COUNT);
    foreach ($codes as $code) {
        expect($code)->toMatch('/\A[A-Z2-7]{4}(?:-[A-Z2-7]{4}){3}\z/')
            ->and(RecoveryCodes::normalize(strtolower(str_replace('-', ' ', $code))))->toBe(str_replace('-', '', $code));
    }
    expect(RecoveryCodes::normalize('123456'))->toBeNull()
        ->and(RecoveryCodes::normalize('ABCD-EFGH-IJKL-MNO1'))->toBeNull()
        ->and(RecoveryCodes::normalize('ABCD-EFGH-IJKL-MNOPQ'))->toBeNull();
});

test('the policy fixes one deadline and grants grace until it', function (): void {
    $now = 1_800_000_000;
    $none = new TwoFactorPolicy(null, []);
    expect($none->deadline())->toBeNull()
        ->and($none->allowsRemoval())->toBeTrue()
        ->and($none->requirement(false, false, $now))->toBe(TwoFactorRequirement::Optional)
        ->and($none->requirement(true, false, $now))->toBe(TwoFactorRequirement::Verify)
        ->and($none->requirement(false, true, $now))->toBe(TwoFactorRequirement::EnrolNow, 'an administrator reset enrols at once');

    $policy = new TwoFactorPolicy($now + 500, [$now + 100, $now + 900]);
    expect($policy->deadline())->toBe($now + 100, 'the earliest policy that covers the account')
        ->and($policy->allowsRemoval())->toBeFalse()
        ->and($policy->requirement(false, false, $now + 99))->toBe(TwoFactorRequirement::EnrolWithinGrace)
        ->and($policy->requirement(false, false, $now + 100))->toBe(TwoFactorRequirement::EnrolNow)
        ->and($policy->requirement(true, false, $now + 100))->toBe(TwoFactorRequirement::Verify);
});
