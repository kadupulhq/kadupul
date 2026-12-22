<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphCreationPreference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphCreationPreferenceTest extends TestCase
{
    /** @return iterable<string, array{int, int, bool}> rows, type, whether they are saved */
    public static function filters(): iterable
    {
        yield 'offered rows' => [30, 5, true];
        yield 'the page size of the installation, which the worker knows' => [-1, 5, true];
        yield 'every type' => [30, -2, true];
        yield 'the highest query' => [30, 16777215, true];
        yield 'rows that are not offered' => [31, 5, false];
        yield 'no rows' => [0, 5, false];
        yield 'no type' => [30, 0, false];
        yield 'a type below the choices' => [30, -3, false];
        yield 'a query beyond the column' => [30, 16777216, false];
    }

    #[DataProvider('filters')]
    public function testTheFiltersAreSavedTogetherOrNotAtAll(int $rows, int $type, bool $saved): void
    {
        $preference = GraphCreationPreference::filters($rows, $type, [10, 30]);
        self::assertSame($saved ? [['num_rows_table' => $rows, 'graph_type' => $type], $type, null] : null, $preference === null ? null : [$preference->settings, $preference->query, $preference->item]);
    }

    public function testAQueryRemembersItsGraphType(): void
    {
        $preference = GraphCreationPreference::query(16777215, 16777215);
        self::assertSame([['default_sgg_16777215' => 16777215], 16777215, 16777215], [$preference?->settings, $preference?->query, $preference?->item]);
        foreach ([[0, 1], [16777216, 1], [1, 0], [1, 16777216]] as [$query, $item]) {
            self::assertNull(GraphCreationPreference::query($query, $item), "$query, $item");
        }
    }
}
