<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RrdCleanerDomainTest extends TestCase
{
    public function testFiltersDefaultAndRoundTrip(): void
    {
        $defaults = RrdCleanerFilters::fromQuery([], 30);
        self::assertSame(['', 1, 30, 'name', 'ASC', 0], [$defaults->filter, $defaults->page, $defaults->rows, $defaults->sortColumn, $defaults->sortDirection, $defaults->age]);
        self::assertSame(['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'age' => '0'], $defaults->query());
        $query = ['filter' => 'é<x>', 'rows' => '5000', 'page' => '1000000', 'sort_column' => 'size', 'sort_direction' => 'desc', 'age' => '31536000'];
        $filters = RrdCleanerFilters::fromQuery($query, 30);
        self::assertSame(array_replace($query, ['sort_direction' => 'DESC']), $filters->query());
        self::assertSame($filters->query(), RrdCleanerFilters::fromQuery($filters->query(), 30)->query());
        // A page holds no more files than one confirmation accepts; the parameter itself is kept.
        self::assertSame(RrdCleanerStore::MAX_SELECTION, $filters->rows);
        self::assertSame(100, RrdCleanerFilters::fromQuery([], 5000)->rows);
        self::assertSame(100, RrdCleanerFilters::fromQuery(['rows' => '100'], 30)->rows);
        self::assertSame(99, RrdCleanerFilters::fromQuery(['rows' => '99'], 30)->rows);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidFilters(): iterable
    {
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
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('invalidFilters')]
    public function testFiltersRejectInvalidInput(array $query): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RrdCleanerFilters::fromQuery($query, 30);
    }

    public function testPageAndFileArithmetic(): void
    {
        $filters = RrdCleanerFilters::fromQuery(['rows' => '10', 'page' => '2'], 30);
        $page = new RrdCleanerPage([new RrdCleanerFile(1, 'a.rrd', '', 0, 0, null, '2026-01-01 00:00:00', 1536)], 25, 5 * 1024 * 1024 + 1, null, $filters);
        self::assertSame([true, true, 5.0], [$page->hasPrevious(), $page->hasNext(), $page->totalMebibytes()]);
        self::assertSame(1.5, $page->files[0]->kibibytes());
        $last = new RrdCleanerPage([], 20, 0, null, $filters);
        self::assertFalse($last->hasNext());
    }

    public function testActionsMatchThePollerCodes(): void
    {
        self::assertSame([1, 3], [RrdCleanupAction::fromOperation('delete')->value, RrdCleanupAction::fromOperation('archive')->value]);
        self::assertSame('archive', RrdCleanupAction::Archive->operation());
        $this->expectException(\InvalidArgumentException::class);
        RrdCleanupAction::fromOperation('purge');
    }

    public function testFileRecordsFitTheScanTable(): void
    {
        self::assertSame(128, strlen((new RrdFileRecord(str_repeat('a', 124) . '.rrd', 0, 0))->name));
        foreach ([[str_repeat('a', 129), 0, 0], ['', 0, 0], ['a.rrd', -1, 0], ['a.rrd', 0, -1]] as [$name, $bytes, $modified]) {
            try {
                new RrdFileRecord($name, $bytes, $modified);
                self::fail('Accepted an invalid record.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSpikeRemovalRequestBounds(): void
    {
        $request = new SpikeRemovalRequest(5, '', false, '', '', '');
        self::assertSame([5, ''], [$request->localGraphId, $request->method]);
        foreach ([[0, ''], [5, 'median'], [5, 'fill', str_repeat('1', 65)], [5, 'fill', "\xff"], [5, 'fill', "1\0"]] as $case) {
            try {
                new SpikeRemovalRequest($case[0], $case[1], true, $case[2] ?? '', '', '');
                self::fail('Accepted an invalid spike removal request.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
