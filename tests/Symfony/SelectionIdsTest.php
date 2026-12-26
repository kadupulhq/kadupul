<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SelectionIds;

use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Domain\SiteSelection;

test('both selection contracts preserve shape grammar range and ordering', function (): void {
    foreach ([[DeviceSelection::class, 'devices', 'device', 16777215], [SiteSelection::class, 'sites', 'site', 4294967295]] as [$class, $plural, $singular, $maximum]) {
        expect($class::validateIds([(string) $maximum, '3', 1]))->toBe([1, 3, $maximum])
            ->and($class::validateIds(range(1, 100)))->toBe(range(1, 100));
        foreach ([[], range(1, 101), array_fill_keys(range(2, 102), 1)] as $ids) {
            assertRejected($class, $ids, 'Select between 1 and 100 ' . $plural . '.');
        }
        foreach ([[1 => 2], ['key' => 2], [0 => 1, 2 => 2], [0], ['01'], ['1 '], ['1.0'], ['1e1'], [-1], [null], [false], [1.0], [[]], ['9999999999999999999999999'], [(string) ($maximum + 1)], [1, '1']] as $ids) {
            assertRejected($class, $ids, 'Invalid ' . $singular . ' selection.');
        }
        $selection = new $class([3 => str_repeat('b', 64), 1 => str_repeat('a', 64)]);
        expect(array_keys($selection->revisions))->toBe([1, 3]);
        foreach (['', str_repeat('A', 64), str_repeat('a', 63), 1, null] as $revision) {
            expect(fn() => new $class([1 => $revision]))->toThrow(function (\InvalidArgumentException $error) use (&$singular): void {
                expect($error->getMessage())->toBe('Invalid ' . $singular . ' selection.');
            }, message: 'Malformed revision accepted');
        }
    }
});

function assertRejected(string $class, array $ids, string $message): void
{
    expect(fn() => $class::validateIds($ids))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'Malformed selection accepted');
}
