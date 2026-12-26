<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UtilityFragments;

use Kadupul\Platform\Infrastructure\Legacy\UtilityFragments;

test('capture collects nested plugin buffers and restores the callers level', function (): void {
    $level = ob_get_level();
    $output = UtilityFragments::capture(static function (): void {
        print 'a';
        ob_start();
        print 'b';
    });
    expect($output)->toBe('ab')
        ->and(ob_get_level())->toBe($level);
});

test('capture refuses a plugin that closes the boundary', function (): void {
    $level = ob_get_level();
    ob_start();
    try {
        UtilityFragments::capture(static function (): void {
            ob_end_clean();
        });
        $this->fail('A closed boundary must be refused.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('A utilities plugin closed its output boundary.');
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
});

test('capture refuses oversized output and cleans up', function (): void {
    $level = ob_get_level();
    expect(fn() => UtilityFragments::capture(static function (): void {
        print str_repeat('x', UtilityFragments::LIMIT + 1);
    }))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Utilities plugin output exceeds its limit.');
    }, message: 'Oversized output must be refused.');
    expect(ob_get_level())->toBe($level);
});
