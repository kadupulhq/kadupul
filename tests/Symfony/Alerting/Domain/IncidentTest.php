<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\Incident;

use Kadupul\Alerting\Domain\Incident\Incident;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
use Kadupul\Alerting\Domain\Incident\InvalidIncident;

test('only open and acknowledged incidents are active', function (): void {
    expect((new Incident(1, 7, IncidentStatus::Open, 100))->isActive())->toBeTrue()
        ->and((new Incident(1, 7, IncidentStatus::Acknowledged, 100, acknowledgedAt: 110, acknowledgedBy: 3))->isActive())->toBeTrue()
        ->and((new Incident(1, 7, IncidentStatus::Closed, 100, endedAt: 200))->isActive())->toBeFalse()
        ->and((new Incident(1, 7, IncidentStatus::Orphaned, 100, endedAt: 200))->isActive())->toBeFalse()
        ->and(array_map(static fn(IncidentStatus $s): string => $s->value, IncidentStatus::cases()))->toBe(['open', 'acknowledged', 'closed', 'orphaned']);
});

dataset('impossible incidents', function (): iterable {
    yield 'no id' => [0, 7, IncidentStatus::Open, 100, null, null, null];
    yield 'no rule' => [1, 0, IncidentStatus::Open, 100, null, null, null];
    yield 'negative open time' => [1, 7, IncidentStatus::Open, -1, null, null, null];
    yield 'open with an end' => [1, 7, IncidentStatus::Open, 100, 200, null, null];
    yield 'open with an acknowledgement' => [1, 7, IncidentStatus::Open, 100, null, 110, 3];
    yield 'acknowledged by nobody' => [1, 7, IncidentStatus::Acknowledged, 100, null, 110, null];
    yield 'acknowledged at no time' => [1, 7, IncidentStatus::Acknowledged, 100, null, null, 3];
    yield 'acknowledged and ended' => [1, 7, IncidentStatus::Acknowledged, 100, 200, 110, 3];
    yield 'closed with no end' => [1, 7, IncidentStatus::Closed, 100, null, null, null];
    yield 'orphaned with no end' => [1, 7, IncidentStatus::Orphaned, 100, null, null, null];
    yield 'half an acknowledgement' => [1, 7, IncidentStatus::Closed, 100, 200, 110, null];
});

test('refuses an incident the lifecycle cannot reach', function (int $id, int $ruleId, IncidentStatus $status, int $openedAt, ?int $endedAt, ?int $acknowledgedAt, ?int $acknowledgedBy): void {
    $this->expectException(InvalidIncident::class);
    new Incident($id, $ruleId, $status, $openedAt, $endedAt, $acknowledgedAt, $acknowledgedBy);
})->with('impossible incidents');

test('a closed incident keeps its acknowledgement', function (): void {
    $incident = new Incident(1, 7, IncidentStatus::Closed, 100, 200, 110, 3);

    expect([$incident->acknowledgedAt, $incident->acknowledgedBy, $incident->endedAt])->toBe([110, 3, 200]);
});

test('acknowledging an open incident records who and when', function (): void {
    $acknowledged = (new Incident(1, 7, IncidentStatus::Open, 100))->acknowledge(3, 150);

    expect([$acknowledged->status, $acknowledged->acknowledgedAt, $acknowledged->acknowledgedBy, $acknowledged->endedAt])->toBe([IncidentStatus::Acknowledged, 150, 3, null]);
});

test('acknowledging twice keeps the first acknowledgement', function (): void {
    $first = new Incident(1, 7, IncidentStatus::Acknowledged, 100, acknowledgedAt: 110, acknowledgedBy: 3);

    expect($first->acknowledge(4, 200))->toBe($first);
});

test('an ended incident cannot be acknowledged', function (): void {
    foreach ([IncidentStatus::Closed, IncidentStatus::Orphaned] as $status) {
        expect(fn() => (new Incident(1, 7, $status, 100, endedAt: 200))->acknowledge(3, 250))->toThrow(function (InvalidIncident $e): void {
            expect($e->getMessage())->toContain('has ended');
        }, message: $status->value . ' was acknowledged.');
    }
});

test('an acknowledgement needs a user and a time', function (): void {
    $this->expectException(InvalidIncident::class);
    (new Incident(1, 7, IncidentStatus::Open, 100))->acknowledge(0, 150);
});
