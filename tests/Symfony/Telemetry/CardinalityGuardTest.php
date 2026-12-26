<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\CardinalityGuard;

use Kadupul\Telemetry\Domain\CardinalityGuard;
use Kadupul\Telemetry\Domain\CardinalityLimitExceeded;

test('admits series up to the limit', function (): void {
    $guard = new CardinalityGuard(2);

    $guard->admit('interface.in_octets', 'a');
    $guard->admit('interface.in_octets', 'b');

    expect($guard->count('interface.in_octets'))->toBe(2);
});

test('rejects the series beyond the limit with an explicit error', function (): void {
    $guard = new CardinalityGuard(1);
    $guard->admit('interface.in_octets', 'a');

    expect(fn() => $guard->admit('interface.in_octets', 'b'))->toThrow(function (CardinalityLimitExceeded $error): void {
        expect($error->getMessage())->toContain('interface.in_octets')
            ->and($error->getMessage())->toContain('1');
    }, message: 'Expected the limit to be enforced.');
    expect($guard->count('interface.in_octets'))->toBe(1);
});

test('an already admitted series is still accepted at the limit', function (): void {
    $guard = new CardinalityGuard(1);
    $guard->admit('interface.in_octets', 'a');

    $guard->admit('interface.in_octets', 'a');

    expect($guard->count('interface.in_octets'))->toBe(1);
});

test('the limit applies per metric', function (): void {
    $guard = new CardinalityGuard(1);
    $guard->admit('interface.in_octets', 'a');

    $guard->admit('interface.out_octets', 'a');

    expect($guard->count('interface.out_octets'))->toBe(1)
        ->and($guard->count('system.uptime'))->toBe(0);
});

test('a limit below one is rejected', function (): void {
    $this->expectException(\InvalidArgumentException::class);

    new CardinalityGuard(0);
});
