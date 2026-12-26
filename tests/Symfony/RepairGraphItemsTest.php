<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RepairGraphItems;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\RepairGraphItems;
use Kadupul\Graphing\Application\Port\RepairGraph;
use Kadupul\Graphing\Application\Port\RepairRrdTarget;
use Kadupul\Graphing\Application\Port\WrongItem;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Tests\Fixtures\InMemoryGraphItemRepairs;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryGraphItemRepairs $repairs, bool $manage = true): RepairGraphItems
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(7, 'admin'));
    $operator->method('canManageGraphs')->willReturn($manage);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new RepairGraphItems(new GraphCommandAccess($operator, test()->createStub(CollectorTopology::class), $trail), $repairs);
}

function repairs(): InMemoryGraphItemRepairs
{
    return new InMemoryGraphItemRepairs(
        [new RepairGraph(10, 1), new RepairGraph(11, 1), new RepairGraph(20, 2), new RepairGraph(30, 3), new RepairGraph(40, 4)],
        [1 => new RepairRrdTarget(100, 500), 2 => new RepairRrdTarget(200, null), 3 => new RepairRrdTarget(300, 600)],
        [10 => [new WrongItem(7, 90), new WrongItem(8, 91)], 30 => []],
    );
}

test('it repoints only the graphs with wrong items and audits the run', function (): void {
    $repairs = repairs();
    $report = (useCase($repairs))(5, 6, null, false, null, true);

    expect($repairs->repoints)->toBe(['10>500:7,8'])
        ->and([$report->checked, $report->repointed(), $report->executed])->toBe([5, 1, true])
        ->and($report->entries[0]->sql)->toBe('UPDATE graph_templates_item SET task_item_id=500 WHERE task_item_id!=500 and graph_template_id=5 and local_graph_id=10 and id in (7,8)')
        ->and($report->entries[0]->oldTaskItemIds)->toBe([90, 91])
        ->and(array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetId, $e->outcome], $this->events))->toBe([['graph.item.repair', 'local:5', AuditEvent::SUCCEEDED]]);
});

test('a data source without an rrd item is reported for each of its graphs', function (): void {
    $report = (useCase(repairs()))(5, 6, 2, false, null, false);

    expect(count($report->entries))->toBe(1)
        ->and($report->entries[0]->isMissingRrd())->toBeTrue()
        ->and($report->entries[0]->dataSourceId)->toBe(200);
});

test('a device without a data source is skipped silently', function (): void {
    $report = (useCase(repairs()))(5, 6, 4, false, null, false);

    expect([$report->checked, $report->entries])->toBe([1, []]);
});

test('a dry run changes nothing and is not audited', function (): void {
    $repairs = repairs();
    $report = (useCase($repairs))(5, 6, null, false, null, false);

    expect($repairs->repoints)->toBe([])
        ->and([$report->repointed(), $report->executed])->toBe([1, false])
        ->and($this->events)->toBe([]);
});

test('the data source is looked up once per device', function (): void {
    $repairs = repairs();
    (useCase($repairs))(5, 6, null, false, null, false);

    expect($repairs->targetLookups)->toBe(4);
});

test('an operator without realm5 is refused before any read', function (): void {
    $repairs = repairs();

    try {
        (useCase($repairs, manage: false))(5, 6, null, false, null, true);
        $this->fail('realm 5 is required');
    } catch (GraphManagementDenied) {
        expect($repairs->targetLookups)->toBe(0)
            ->and(array_map(static fn(AuditEvent $e): string => $e->decision, $this->events))->toBe([AuditEvent::DENIED]);
    }
});
