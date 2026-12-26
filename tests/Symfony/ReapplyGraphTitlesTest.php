<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReapplyGraphTitles;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\ReapplyGraphTitles;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\Graphing\Domain\GraphSelection;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphTitles;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryGraphTitles $graphs, bool $manage = true, bool $collector = false): ReapplyGraphTitles
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(7, 'admin'));
    $operator->method('canManageGraphs')->willReturn($manage);
    $topology = test()->createStub(CollectorTopology::class);
    $topology->method('isRemoteCollector')->willReturn($collector);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new ReapplyGraphTitles(new GraphCommandAccess($operator, $topology, $trail), $graphs, $graphs);
}

/** @return list<GraphTitle> */
function graphs(int $count): array
{
    return array_map(static fn(int $id): GraphTitle => new GraphTitle($id, 'Graph ' . $id), range(1, $count));
}

function all(): GraphSelection
{
    return GraphSelection::parse('all') ?? throw new \LogicException('all parses');
}

test('it renames every selected graph and audits the run', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(3));
    $report = (useCase($graphs))(all(), false, null, true);

    expect($graphs->batches)->toBe([[1, 2, 3]])
        ->and([$report->reapplied, $report->succeeded(), $report->dryRun])->toBe([3, true, false])
        ->and($this->events)->toHaveCount(1)
        ->and([$this->events[0]->action, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['graph.title.reapply', 'local:3', AuditEvent::SUCCEEDED]);
});

test('a dry run lists the graphs and changes none', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(2));
    $report = (useCase($graphs))(all(), false, null, false);

    expect($graphs->batches)->toBe([])
        ->and([count($report->graphs), $report->reapplied, $report->dryRun, $report->succeeded()])->toBe([2, 0, true, true])
        ->and($this->events)->toBe([]);
});

test('no graphs is a success without a worker', function (): void {
    $graphs = new InMemoryGraphTitles([]);
    $report = (useCase($graphs))(all(), false, null, true);

    expect($graphs->batches)->toBe([])
        ->and($report->succeeded())->toBeTrue()
        ->and($this->events)->toBe([]);
});

test('a large selection runs in batches', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(1201));
    $report = (useCase($graphs))(all(), false, null, true);

    expect(array_map('count', $graphs->batches))->toBe([500, 500, 201])
        ->and($report->reapplied)->toBe(1201);
});

test('a short worker is reported as failed and audited', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(4), 3);
    $report = (useCase($graphs))(all(), false, null, true);

    expect([$report->reapplied, $report->succeeded()])->toBe([3, false])
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('an unknown outcome is audited as failed and rethrown', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(1), null, true);

    try {
        (useCase($graphs))(all(), false, null, true);
        $this->fail('the worker failure must reach the caller');
    } catch (\RuntimeException) {
        expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
    }
});

test('an operator without realm5 is refused before any read', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(1));

    try {
        (useCase($graphs, manage: false))(all(), false, null, true);
        $this->fail('realm 5 is required');
    } catch (GraphManagementDenied) {
        expect($graphs->selections)->toBe([])
            ->and(array_map(static fn(AuditEvent $e): array => [$e->decision, $e->action], $this->events))->toBe([[AuditEvent::DENIED, 'graph.title.reapply']]);
    }
});

test('a collector works on the main database unless local', function (): void {
    $graphs = new InMemoryGraphTitles(graphs(1));
    expect((useCase($graphs, collector: true))(all(), false, null, false)->database)->toBe(OperatorDatabase::Main)
        ->and((useCase($graphs, collector: true))(all(), true, null, false)->database)->toBe(OperatorDatabase::Local);
});
