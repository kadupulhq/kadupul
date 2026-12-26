<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReapplyDataSourceTitles;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\ReapplyDataSourceTitles;
use Kadupul\Graphing\Application\Port\DataSourceTitle;
use Kadupul\Graphing\Domain\GraphSelection;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataSourceTitles;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryDataSourceTitles $sources, bool $manage = true, bool $collector = false): ReapplyDataSourceTitles
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(7, 'admin'));
    $operator->method('canManageDevices')->willReturn($manage);
    $topology = test()->createStub(CollectorTopology::class);
    $topology->method('isRemoteCollector')->willReturn($collector);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new ReapplyDataSourceTitles(new GraphCommandAccess($operator, $topology, $trail), $sources, $sources);
}

/** @return list<DataSourceTitle> */
function sources(int $count): array
{
    return array_map(static fn(int $id): DataSourceTitle => new DataSourceTitle($id, 'Data source ' . $id), range(1, $count));
}

function all(): GraphSelection
{
    return GraphSelection::parse('all') ?? throw new \LogicException('all parses');
}

test('it renames every selected data source and audits the run', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(3));
    $report = (useCase($sources))(all(), false, null, true);

    expect($sources->batches)->toBe([[1, 2, 3]])
        ->and([count($report->renamed), $report->succeeded(), $report->dryRun])->toBe([3, true, false])
        ->and($this->events)->toHaveCount(1)
        ->and([$this->events[0]->action, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['data-source.title.reapply', 'local:3', AuditEvent::SUCCEEDED]);
});

test('a dry run lists the data sources and changes none', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(2));
    $report = (useCase($sources))(all(), false, null, false);

    expect($sources->batches)->toBe([])
        ->and([count($report->dataSources), count($report->renamed), $report->dryRun, $report->succeeded()])->toBe([2, 0, true, true])
        ->and($this->events)->toBe([]);
});

test('no data sources is a success without a worker', function (): void {
    $sources = new InMemoryDataSourceTitles([]);
    $report = (useCase($sources))(all(), false, null, true);

    expect($sources->batches)->toBe([])
        ->and($report->succeeded())->toBeTrue()
        ->and($this->events)->toBe([]);
});

test('a large selection runs in batches', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(1201));
    $report = (useCase($sources))(all(), false, null, true);

    expect(array_map('count', $sources->batches))->toBe([500, 500, 201])
        ->and(count($report->renamed))->toBe(1201);
});

test('a short worker is reported as failed and audited', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(4), 3);
    $report = (useCase($sources))(all(), false, null, true);

    expect([count($report->renamed), $report->succeeded()])->toBe([3, false])
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('an unknown outcome is audited as failed and rethrown', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(1), null, true);

    try {
        (useCase($sources))(all(), false, null, true);
        $this->fail('the worker failure must reach the caller');
    } catch (\RuntimeException) {
        expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
    }
});

test('an operator without realm5 is refused before any read', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(1));

    try {
        (useCase($sources, manage: false))(all(), false, null, true);
        $this->fail('realm 3 is required');
    } catch (GraphManagementDenied) {
        expect($sources->selections)->toBe([])
            ->and(array_map(static fn(AuditEvent $e): array => [$e->decision, $e->action], $this->events))->toBe([[AuditEvent::DENIED, 'data-source.title.reapply']]);
    }
});

test('a collector works on the main database unless local', function (): void {
    $sources = new InMemoryDataSourceTitles(sources(1));
    expect((useCase($sources, collector: true))(all(), false, null, false)->database)->toBe(OperatorDatabase::Main)
        ->and((useCase($sources, collector: true))(all(), true, null, false)->database)->toBe(OperatorDatabase::Local);
});
