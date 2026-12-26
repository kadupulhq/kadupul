<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ItemPermissionRequest;

use Kadupul\IdentityAccess\Domain\ItemPermissionRequest;
use Kadupul\IdentityAccess\Domain\ItemType;

dataset('users', function (): iterable {
    yield 'omitted' => [null, null, null];
    yield 'empty, as a bare --user-id' => ['', null, null];
    yield 'zero' => ['0', null, null];
    yield 'negative' => ['-5', null, null];
    yield 'a decimal at or below zero' => ['-0.5', null, null];
    yield 'an id' => ['7', 7, null];
    yield 'an id with leading zeros' => ['007', 7, null];
    yield 'a decimal above zero names no account' => ['1.5', null, '1.5'];
    yield 'text names no account' => ['abc', null, 'abc'];
    yield 'a number followed by text names no account' => ['1abc', null, '1abc'];
    yield 'too many digits to be a row id' => ['9999999999999999999', null, '9999999999999999999'];
});

test('it reads the user the way the original compared it', function (?string $value, ?int $id, ?string $invalid): void {
    $request = ItemPermissionRequest::parse($value, ItemType::Host, '5');

    expect([$request->userId, $request->invalidUser])->toBe([$id, $invalid]);
})->with('users');

dataset('items', function (): iterable {
    yield 'omitted' => [null, null, null, true];
    yield 'empty' => ['', null, null, true];
    yield 'zero' => ['0', null, null, true];
    yield 'zero with leading zeros' => ['00', null, null, true];
    yield 'a decimal zero' => ['0.0', null, null, true];
    yield 'an id' => ['5', 5, null, false];
    yield 'an id with leading zeros' => ['05', 5, null, false];
    yield 'negative names no row' => ['-1', null, '-1', false];
    yield 'text names no row' => ['abc', null, 'abc', false];
    yield 'a decimal names no row' => ['1.5', null, '1.5', false];
});

test('it reads the item the way the original compared it', function (?string $value, ?int $id, ?string $invalid, bool $missing): void {
    $request = ItemPermissionRequest::parse('7', ItemType::Host, $value);

    expect([$request->itemId, $request->invalidItem, $request->itemMissing()])->toBe([$id, $invalid, $missing]);
})->with('items');

test('it names types by their option value', function (): void {
    foreach (['graph' => 1, 'tree' => 2, 'host' => 3, 'graph_template' => 4] as $name => $id) {
        expect(ItemType::fromOption($name)?->value)->toBe($id);
    }
    expect(ItemType::fromOption('user_admin'))->toBeNull()
        ->and(ItemType::fromOption(''))->toBeNull();
});
