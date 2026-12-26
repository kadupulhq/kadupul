<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RrdCleanerDomain;

use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;

test('filters default and round trip', function (): void {
    $defaults = RrdCleanerFilters::fromQuery([], 30);
    expect([$defaults->filter, $defaults->page, $defaults->rows, $defaults->sortColumn, $defaults->sortDirection, $defaults->age])->toBe(['', 1, 30, 'name', 'ASC', 0])
        ->and($defaults->query())->toBe(['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'age' => '0']);
    $query = ['filter' => 'é<x>', 'rows' => '5000', 'page' => '1000000', 'sort_column' => 'size', 'sort_direction' => 'desc', 'age' => '31536000'];
    $filters = RrdCleanerFilters::fromQuery($query, 30);
    expect($filters->query())->toBe(array_replace($query, ['sort_direction' => 'DESC']))
        ->and(RrdCleanerFilters::fromQuery($filters->query(), 30)->query())->toBe($filters->query());
    // A page holds no more files than one confirmation accepts; the parameter itself is kept.
    expect($filters->rows)->toBe(RrdCleanerStore::MAX_SELECTION)
        ->and(RrdCleanerFilters::fromQuery([], 5000)->rows)->toBe(100)
        ->and(RrdCleanerFilters::fromQuery(['rows' => '100'], 30)->rows)->toBe(100)
        ->and(RrdCleanerFilters::fromQuery(['rows' => '99'], 30)->rows)->toBe(99);
});

dataset('invalid filters', function (): iterable {
    yield 'unknown key' => [['clear' => '1']];
    yield 'array value' => [['filter' => ['x']]];
    yield 'long filter' => [['filter' => str_repeat('x', 201)]];
    yield 'invalid UTF-8' => [['filter' => "\xff"]];
    yield 'NUL' => [['filter' => "a\0"]];
    yield 'zero rows' => [['rows' => '0']];
    yield 'too many rows' => [['rows' => '5001']];
    yield 'signed rows' => [['rows' => '+5']];
    yield 'page zero' => [['page' => '0']];
    yield 'page overflow' => [['page' => '1000001']];
    yield 'unlisted age' => [['age' => '60']];
    yield 'exponent age' => [['age' => '6e5']];
    yield 'sort expression' => [['sort_column' => 'rc.name']];
    yield 'sort direction' => [['sort_direction' => 'ASC,']];
});

test('filters reject invalid input', function (array $query): void {
    $this->expectException(\InvalidArgumentException::class);
    RrdCleanerFilters::fromQuery($query, 30);
})->with('invalid filters');

test('page and file arithmetic', function (): void {
    $filters = RrdCleanerFilters::fromQuery(['rows' => '10', 'page' => '2'], 30);
    $page = new RrdCleanerPage([new RrdCleanerFile(1, 'a.rrd', '', 0, 0, null, '2026-01-01 00:00:00', 1536)], 25, 5 * 1024 * 1024 + 1, null, $filters);
    expect([$page->hasPrevious(), $page->hasNext(), $page->totalMebibytes()])->toBe([true, true, 5.0])
        ->and($page->files[0]->kibibytes())->toBe(1.5);
    $last = new RrdCleanerPage([], 20, 0, null, $filters);
    expect($last->hasNext())->toBeFalse();
});

test('actions match the poller codes', function (): void {
    expect([RrdCleanupAction::fromOperation('delete')->value, RrdCleanupAction::fromOperation('archive')->value])->toBe([1, 3])
        ->and(RrdCleanupAction::Archive->operation())->toBe('archive');
    $this->expectException(\InvalidArgumentException::class);
    RrdCleanupAction::fromOperation('purge');
});

test('file records fit the scan table', function (): void {
    expect(strlen((new RrdFileRecord(str_repeat('a', 124) . '.rrd', 0, 0))->name))->toBe(128);
    foreach ([[str_repeat('a', 129), 0, 0], ['', 0, 0], ['a.rrd', -1, 0], ['a.rrd', 0, -1]] as [$name, $bytes, $modified]) {
        expect(fn() => new RrdFileRecord($name, $bytes, $modified))->toThrow(\InvalidArgumentException::class, message: 'Accepted an invalid record.');
    }
});

test('spike removal request bounds', function (): void {
    $request = new SpikeRemovalRequest(5, '', false, '', '', '');
    expect([$request->localGraphId, $request->method])->toBe([5, '']);
    foreach ([[0, ''], [5, 'median'], [5, 'fill', str_repeat('1', 65)], [5, 'fill', "\xff"], [5, 'fill', "1\0"]] as $case) {
        expect(fn() => new SpikeRemovalRequest($case[0], $case[1], true, $case[2] ?? '', '', ''))->toThrow(\InvalidArgumentException::class, message: 'Accepted an invalid spike removal request.');
    }
});
