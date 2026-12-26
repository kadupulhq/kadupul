<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Cases for tests/Unit/IsolatedTest.php, which runs them one at a time and
 * reads the result. Some of them fail on purpose.
 */

use function Kadupul\Tests\isolated;

test('leaves nothing behind', function (): void {
    isolated(function (): void {
        define('ISOLATED_CONSTANT', 1);
        expect(ISOLATED_CONSTANT)->toBe(1);
    });
    expect(defined('ISOLATED_CONSTANT'))->toBe(getenv('KADUPUL_ISOLATED_TEST') !== false);
});

test('gets its own data', function (string $value): void {
    isolated(function () use ($value): void {
        expect($value)->toBe('b/2 (x)');
    });
})->with(['first' => ['a'], 'second' => ['b/2 (x)']]);

test('fails', fn() => isolated(fn() => expect(1)->toBe(2)));

test('ends early', fn() => isolated(function (): void {
    exit(0);
}));

test('skips', fn() => isolated(fn() => test()->markTestSkipped('Synthetic missing prerequisite in the isolated child')));
