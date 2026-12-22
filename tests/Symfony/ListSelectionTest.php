<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Contract\Administration\ListSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListSelectionTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @return iterable<string, array{mixed, ?list<int>}> */
    public static function selections(): iterable
    {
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
    }

    /** @param ?list<int> $ids */
    #[DataProvider('selections')]
    public function testASelectionIsTheDistinctIdsOrNothingAtAll(mixed $raw, ?array $ids): void
    {
        self::assertSame($ids, ListSelection::ids($raw, 99));
    }

    /** @return iterable<string, array{mixed, ?list<int>}> */
    public static function textSelections(): iterable
    {
        yield 'no field' => [null, []];
        yield 'an empty field' => ['', []];
        yield 'a joined list' => ['7,9', [7, 9]];
        yield 'a list' => [['7', '9'], [7, 9]];
        yield 'a gap in the list' => ['7,,9', null];
        yield 'a keyed list' => [['a' => '7'], null];
        yield 'a number' => [7, null];
    }

    /** @param ?list<int> $ids */
    #[DataProvider('textSelections')]
    public function testAHiddenFieldHoldsTheSameSelection(mixed $raw, ?array $ids): void
    {
        self::assertSame($ids, ListSelection::idsFromText($raw, 99));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function revisions(): iterable
    {
        yield 'one for each' => [[9 => self::REVISION, 7 => self::REVISION], true];
        yield 'one missing' => [[7 => self::REVISION], false];
        yield 'one for another row' => [[7 => self::REVISION, 8 => self::REVISION], false];
        yield 'one too many' => [[7 => self::REVISION, 9 => self::REVISION, 8 => self::REVISION], false];
        yield 'one that is none' => [[7 => self::REVISION, 9 => strtoupper(self::REVISION)], false];
        yield 'one of another type' => [[7 => self::REVISION, 9 => [self::REVISION]], false];
        yield 'text' => ['x', false];
    }

    #[DataProvider('revisions')]
    public function testEverySelectedRowNeedsItsRevisionAndNoOtherRowHasOne(mixed $raw, bool $complete): void
    {
        $expected = $complete ? [7 => self::REVISION, 9 => self::REVISION] : null;
        self::assertSame($expected, ListSelection::revisions($raw, [7, 9]));
        self::assertSame($expected, ListSelection::revisionsFromJson(json_encode($raw, JSON_THROW_ON_ERROR), [7, 9]));
    }

    public function testAFieldThatIsNoJsonHoldsNoRevisions(): void
    {
        foreach ([null, ['x'], '', '{"7":', str_repeat('[', 5) . str_repeat(']', 5)] as $raw) {
            self::assertNull(ListSelection::revisionsFromJson($raw, []));
        }
    }
}
