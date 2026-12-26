<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ListSelection;

use Kadupul\Navigation\Contract\Administration\ListSelection;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

dataset('selections', function (): iterable {
    yield 'nothing' => [null, []];
    yield 'one id' => ['7', [7]];
    yield 'an id twice' => [['7', 9, 7], [7, 9]];
    yield 'the highest id' => [['99'], [99]];
    yield 'an id beyond it' => [['100'], null];
    yield 'no record' => [[0], null];
    yield 'an id with a leading zero' => [['07'], null];
    yield 'an id with a line break' => [["7\n"], null];
    yield 'a nested list' => [[['7']], null];
    yield 'a number that is no id' => [[7.0], null];
});

test('a selection is the distinct ids or nothing at all', function (mixed $raw, ?array $ids): void {
    expect(ListSelection::ids($raw, 99))->toBe($ids);
})->with('selections');

dataset('text selections', function (): iterable {
    yield 'no field' => [null, []];
    yield 'an empty field' => ['', []];
    yield 'a joined list' => ['7,9', [7, 9]];
    yield 'a list' => [['7', '9'], [7, 9]];
    yield 'a gap in the list' => ['7,,9', null];
    yield 'a keyed list' => [['a' => '7'], null];
    yield 'a number' => [7, null];
});

test('a hidden field holds the same selection', function (mixed $raw, ?array $ids): void {
    expect(ListSelection::idsFromText($raw, 99))->toBe($ids);
})->with('text selections');

dataset('revisions', function (): iterable {
    yield 'one for each' => [[9 => REVISION, 7 => REVISION], true];
    yield 'one missing' => [[7 => REVISION], false];
    yield 'one for another row' => [[7 => REVISION, 8 => REVISION], false];
    yield 'one too many' => [[7 => REVISION, 9 => REVISION, 8 => REVISION], false];
    yield 'one that is none' => [[7 => REVISION, 9 => strtoupper(REVISION)], false];
    yield 'one of another type' => [[7 => REVISION, 9 => [REVISION]], false];
    yield 'text' => ['x', false];
});

test('every selected row needs its revision and no other row has one', function (mixed $raw, bool $complete): void {
    $expected = $complete ? [7 => REVISION, 9 => REVISION] : null;
    expect(ListSelection::revisions($raw, [7, 9]))->toBe($expected)
        ->and(ListSelection::revisionsFromJson(json_encode($raw, JSON_THROW_ON_ERROR), [7, 9]))->toBe($expected);
})->with('revisions');

test('a field that is no json holds no revisions', function (): void {
    foreach ([null, ['x'], '', '{"7":', str_repeat('[', 5) . str_repeat(']', 5)] as $raw) {
        expect(ListSelection::revisionsFromJson($raw, []))->toBeNull();
    }
});
