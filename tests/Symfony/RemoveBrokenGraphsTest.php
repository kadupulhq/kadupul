<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RemoveBrokenGraphs;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\RemoveBrokenGraphs;
use Kadupul\Graphing\Application\Port\BrokenGraphGroup;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Tests\Fixtures\InMemoryBrokenGraphs;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryBrokenGraphs $graphs, bool $manage = true): RemoveBrokenGraphs
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(7, 'admin'));
    $operator->method('canManageGraphs')->willReturn($manage);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new RemoveBrokenGraphs(new GraphCommandAccess($operator, test()->createStub(CollectorTopology::class), $trail), $graphs, $graphs);
}

/** @return list<BrokenGraphGroup> */
function broken(int $second = 2): array
{
    return [
        new BrokenGraphGroup(1, 'Traffic', [new GraphTitle(10, 'a'), new GraphTitle(11, 'b')]),
        new BrokenGraphGroup(2, 'Load', array_map(static fn(int $id): GraphTitle => new GraphTitle(100 + $id, 'g' . $id), range(1, $second))),
    ];
}

test('it only reports by default and writes no audit', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken());
    $report = (useCase($graphs))(false, null, false);

    expect($graphs->batches)->toBe([])
        ->and([$report->graphCount(), $report->removing, $report->removed, $report->succeeded()])->toBe([4, false, 0, true])
        ->and($this->events)->toBe([]);
});

test('removing runs one batch per template and audits', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken());
    $report = (useCase($graphs))(false, null, true);

    expect($graphs->batches)->toBe([[10, 11], [101, 102]])
        ->and([$report->removed, $report->succeeded()])->toBe([4, true])
        ->and(array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetId, $e->outcome], $this->events))->toBe([['graph.broken.remove', 'local:4', AuditEvent::SUCCEEDED]]);
});

test('a large template is removed in batches', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken(1201));
    (useCase($graphs))(false, null, true);

    expect(array_map('count', $graphs->batches))->toBe([2, 500, 500, 201]);
});

test('nothing broken needs no worker or audit', function (): void {
    $graphs = new InMemoryBrokenGraphs([]);
    $report = (useCase($graphs))(false, null, true);

    expect([$graphs->batches, $report->graphCount(), $report->succeeded()])->toBe([[], 0, true])
        ->and($this->events)->toBe([]);
});

test('a short worker is a failure and audited', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken(), 1);
    $report = (useCase($graphs))(false, null, true);

    expect($report->succeeded())->toBeFalse()
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('an unknown outcome is audited as failed and rethrown', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken(), null, true);

    try {
        (useCase($graphs))(false, null, true);
        $this->fail('the worker failure must reach the caller');
    } catch (\RuntimeException) {
        expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
    }
});

test('an operator without realm5 is refused before any read', function (): void {
    $graphs = new InMemoryBrokenGraphs(broken());

    try {
        (useCase($graphs, manage: false))(false, null, false);
        $this->fail('realm 5 is required');
    } catch (GraphManagementDenied) {
        expect($graphs->reads)->toBe(0);
    }
});
