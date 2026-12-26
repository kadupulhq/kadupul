<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ListFilterQuery;

use Kadupul\Graphing\Domain\ColorTemplateFilters;
use Kadupul\Graphing\Domain\DataSourceProfileFilters;
use Kadupul\Graphing\Domain\GprintPresetFilters;
use Kadupul\Graphing\Domain\ListFilterQuery;
use Kadupul\Graphing\Domain\PaletteColorFilters;

test('byte lists and character lists keep their own filter limit', function (): void {
    $wide = str_repeat('界', 67);
    expect(ColorTemplateFilters::fromQuery(['filter' => $wide], 25)->filter)->toBe($wide)
        ->and(DataSourceProfileFilters::fromQuery(['filter' => $wide], 25)->filter)->toBe($wide);
    foreach ([fn() => GprintPresetFilters::fromQuery(['filter' => $wide], 25), fn() => PaletteColorFilters::fromQuery(['filter' => $wide], 25)] as $parse) {
        expect(fn() => $parse())->toThrow(function (\InvalidArgumentException $error): void {
            expect(['Invalid GPRINT preset filters.', 'Invalid color filters.'])->toContain($error->getMessage());
        }, message: 'A 201-byte filter was accepted by a byte-limited list.');
    }
    expect(GprintPresetFilters::fromQuery(['filter' => str_repeat('a', 200)], 25)->filter)->toBe(str_repeat('a', 200));
});

test('every flag is checked and defaulted', function (): void {
    $palette = PaletteColorFilters::fromQuery([], 30, true);
    expect($palette->hasGraphs)->toBeTrue()
        ->and($palette->named)->toBeTrue()
        ->and($palette->query())->toBe(['filter' => '', 'rows' => '-1', 'page' => 1, 'sort_column' => 'name', 'sort_direction' => 'ASC', 'has_graphs' => 'true', 'named' => 'true'])
        ->and($palette->rows)->toBe(30)
        ->and(DataSourceProfileFilters::fromQuery([], 25)->query())->toBe(['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'step', 'sort_direction' => 'ASC', 'has_data' => 'false']);
    $this->expectExceptionObject(new \InvalidArgumentException('Invalid color filters.'));
    PaletteColorFilters::fromQuery(['has_graphs' => 'true', 'named' => 'yes'], 25);
});

test('rejected queries use the caller message', function (array $query): void {
    $this->expectExceptionObject(new \InvalidArgumentException('Fixture rejected.'));
    ListFilterQuery::parse($query, ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'flag'], ['name'], 'name', ['flag' => false], 25, false, 'Fixture rejected.');
})->with('rejected');

dataset('rejected', function (): iterable {
    yield 'unknown key' => [['other' => '1']];
    yield 'array value' => [['filter' => ['x']]];
    yield 'page zero' => [['page' => '0']];
    yield 'page too large' => [['page' => '1000001']];
    yield 'rows too large' => [['rows' => '5001']];
    yield 'signed rows' => [['rows' => '+5']];
    yield 'unknown sort' => [['sort_column' => 'hex']];
    yield 'bad direction' => [['sort_direction' => 'up']];
    yield 'bad flag' => [['flag' => 'on']];
    yield 'NUL in filter' => [['filter' => "a\0b"]];
    yield 'invalid UTF-8' => [['filter' => "\xff"]];
});
