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
    /** @return iterable<string, array{int, int, ?int, 3?: int}> rows, type, the rows saved or null when refused, the site's rows */
    public static function filters(): iterable
    {
        yield 'offered rows' => [30, 5, 30];
        yield 'the configured page size' => [-1, 5, 50];
        yield 'every type' => [30, -2, 30];
        yield 'the highest query' => [30, 16777215, 30];
        yield 'the largest configured size' => [-1, 5, 5000, 5000];
        yield 'rows that are not offered' => [31, 5, null];
        yield 'a configured size of nothing' => [-1, 5, null, 0];
        yield 'a configured size beyond the limit' => [-1, 5, null, 5001];
        yield 'no type' => [30, 0, null];
        yield 'a type below the choices' => [30, -3, null];
        yield 'a query beyond the column' => [30, 16777216, null];
    }

    #[DataProvider('filters')]
    public function testTheFiltersAreSavedTogetherOrNotAtAll(int $rows, int $type, ?int $saved, int $default = 50): void
    {
        $preference = GraphCreationPreference::filters($rows, $type, [10, 30], $default);
        self::assertSame($saved === null ? null : [['num_rows_table' => $saved, 'graph_type' => $type], $type, null], $preference === null ? null : [$preference->settings, $preference->query, $preference->item]);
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
