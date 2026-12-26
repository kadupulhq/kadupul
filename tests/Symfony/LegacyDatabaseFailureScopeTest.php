<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDatabaseFailureScope;

use Kadupul\Platform\Infrastructure\Legacy\LegacyDatabaseFailureScope;
use RuntimeException;

test('nested scopes restore the outer failure policy', function (): void {
    expect(LegacyDatabaseFailureScope::active())->toBeFalse()
        ->and(LegacyDatabaseFailureScope::run(function (): string {
            expect(LegacyDatabaseFailureScope::active())->toBeTrue()
                ->and(LegacyDatabaseFailureScope::run(static fn(): bool => false))->toBeFalse()
                ->and(LegacyDatabaseFailureScope::active())->toBeTrue();
            return 'result';
        }))->toBe('result')
        ->and(LegacyDatabaseFailureScope::active())->toBeFalse();
});

test('exception restores the policy and preserves the original error', function (): void {
    $error = new RuntimeException('operation failed');
    expect(fn() => LegacyDatabaseFailureScope::run(static fn() => throw $error))->toThrow(function (RuntimeException $caught) use (&$error): void {
        expect($caught)->toBe($error);
    }, message: 'The operation error must escape');
    expect(LegacyDatabaseFailureScope::active())->toBeFalse();
});

test('caught inner exception does not release the outer policy', function (): void {
    LegacyDatabaseFailureScope::run(function (): void {
        try {
            LegacyDatabaseFailureScope::run(static fn() => throw new RuntimeException('inner'));
        } catch (RuntimeException) {
            expect(LegacyDatabaseFailureScope::active())->toBeTrue();
        }
    });
    expect(LegacyDatabaseFailureScope::active())->toBeFalse();
});
