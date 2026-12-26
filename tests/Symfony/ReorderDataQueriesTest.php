<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReorderDataQueries;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\MainCollectorOnly;
use Kadupul\Graphing\Application\Command\ReorderDataQueries;
use Kadupul\Graphing\Application\Port\DataQueryIndexItem;
use Kadupul\Graphing\Domain\DataQuerySelection;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Tests\Fixtures\InMemoryDataQueryIndexes;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryDataQueryIndexes $indexes, bool $manage = true, bool $collector = false): ReorderDataQueries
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

    return new ReorderDataQueries(new GraphCommandAccess($operator, $topology, $trail), $indexes, $indexes);
}

/** @return list<DataQueryIndexItem> */
function items(int $count): array
{
    return array_map(static fn(int $id): DataQueryIndexItem => new DataQueryIndexItem(7, 11, (string) $id, $id, '4'), range(1, $count));
}

function all(): DataQuerySelection
{
    return DataQuerySelection::parse('all', 'all');
}

test('it reorders every item and audits the run', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(3));
    $report = (useCase($indexes))(all(), null, true);

    expect(array_map('count', $indexes->runs))->toBe([3])
        ->and([count($report->indexOn), $report->succeeded(), $report->dryRun, $report->stoppedAt()])->toBe([3, true, false, null])
        ->and($this->events)->toHaveCount(1)
        ->and([$this->events[0]->action, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['data-query.reorder', 'local:3', AuditEvent::SUCCEEDED]);
});

test('a dry run lists the items and changes none', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(2));
    $report = (useCase($indexes))(all(), null, false);

    expect($indexes->runs)->toBe([])
        ->and([count($report->items), count($report->indexOn), $report->dryRun, $report->succeeded()])->toBe([2, 0, true, true])
        ->and($this->events)->toBe([]);
});

test('nothing selected is a success without a worker', function (): void {
    $indexes = new InMemoryDataQueryIndexes([]);
    $report = (useCase($indexes))(all(), null, true);

    expect($indexes->runs)->toBe([])
        ->and($report->succeeded())->toBeTrue()
        ->and($this->events)->toBe([]);
});

test('a sort field that cannot be determined stops the run and names the item', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(4), 2);
    $report = (useCase($indexes))(all(), null, true);

    expect([count($report->indexOn), $report->succeeded()])->toBe([2, false])
        ->and($report->stoppedAt()?->dataTemplateDataId)->toBe(3)
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('an unknown outcome is audited as failed and rethrown', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(1), null, true);

    try {
        (useCase($indexes))(all(), null, true);
        $this->fail('the worker failure must reach the caller');
    } catch (\RuntimeException) {
        expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
    }
});

test('an operator without realm3 is refused before any read', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(1));

    try {
        (useCase($indexes, manage: false))(all(), null, true);
        $this->fail('realm 3 is required');
    } catch (GraphManagementDenied) {
        expect($indexes->selections)->toBe([])
            ->and(array_map(static fn(AuditEvent $e): array => [$e->decision, $e->action], $this->events))->toBe([[AuditEvent::DENIED, 'data-query.reorder']]);
    }
});

test('a remote collector is refused before any lookup', function (): void {
    $indexes = new InMemoryDataQueryIndexes(items(1));
    $useCase = useCase($indexes, collector: true);

    expect($useCase->refusesThisCollector())->toBeTrue();
    try {
        $useCase(all(), null, true);
        $this->fail('the script ran on the main collector only');
    } catch (MainCollectorOnly) {
        expect([$indexes->selections, $indexes->runs])->toBe([[], []]);
    }
});
