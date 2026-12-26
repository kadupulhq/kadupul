<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\WorkerAudit;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyWorkerAudit;

test('accepts parent correlation identifier', function (): void {
    $audit = new LegacyWorkerAudit(trail(), 'inventory.device.edit', 'device', 'unknown');

    $audit->correlate('0123456789abcdef0123456789abcdef');

    expect($audit->correlationId)->toBe('0123456789abcdef0123456789abcdef');
});

dataset('rejected correlations', function (): array {
    return [
        'missing' => [null],
        'uppercase' => ['0123456789ABCDEF0123456789ABCDEF'],
        'short' => ['0123456789abcdef'],
        'trailing newline' => ["0123456789abcdef0123456789abcdef\n"],
        'integer' => [42],
    ];
});

test('keeps worker identifier for rejected correlation', function (mixed $candidate): void {
    $events = [];
    $audit = new LegacyWorkerAudit(trail($events), 'inventory.device.edit', 'device', 'unknown');
    $generated = $audit->correlationId;

    expect(fn() => $audit->correlate($candidate))->toThrow(function (\InvalidArgumentException $exception): void {
        expect($exception->getMessage())->toBe('Invalid command');
    }, message: 'Malformed correlation identifier was accepted.');
    $audit->recordAfter(null);

    expect($generated)->toMatch('/^[a-f0-9]{32}$/D')
        ->and($events)->toHaveCount(1)
        ->and($events[0]->correlationId)->toBe($generated)
        ->and([$events[0]->actorId, $events[0]->decision, $events[0]->outcome])->toBe([null, AuditEvent::DENIED, AuditEvent::DENIED]);
})->with('rejected correlations');

test('generates distinct identifiers per worker', function (): void {
    expect((new LegacyWorkerAudit(trail(), 'inventory.device.edit', 'device', 'unknown'))->correlationId)->not->toBe((new LegacyWorkerAudit(trail(), 'inventory.device.edit', 'device', 'unknown'))->correlationId);
});

test('records after failing rollback', function (): void {
    $order = [];
    $trail = new class ($order) implements AuditTrail {
        public function __construct(private array &$order) {}

        public function record(AuditEvent $event): void
        {
            $this->order[] = 'record:' . $event->outcome;
        }
    };
    $audit = new LegacyWorkerAudit($trail, 'inventory.device.create', 'device', 'new');
    $audit->actorId = 42;
    $audit->decision = AuditEvent::ALLOWED;
    $audit->outcome = AuditEvent::FAILED;

    $audit->recordAfter(static function () use (&$order): never {
        $order[] = 'rollback';
        throw new \RuntimeException('Rollback failed');
    });

    expect($order)->toBe(['rollback', 'record:failed']);
});

test('sink failure does not escape', function (): void {
    $trail = new class implements AuditTrail {
        public function record(AuditEvent $event): void
        {
            throw new \RuntimeException('Audit sink is unavailable.');
        }
    };
    $audit = new LegacyWorkerAudit($trail, 'inventory.device.assign-template', 'device', '7');
    $audit->actorId = 42;
    $audit->decision = AuditEvent::ALLOWED;
    $audit->outcome = AuditEvent::SUCCEEDED;
    $rolledBack = false;

    $audit->recordAfter(static function () use (&$rolledBack): void {
        $rolledBack = true;
    });

    expect($rolledBack)->toBeTrue()
        ->and($audit->outcome)->toBe(AuditEvent::SUCCEEDED);
});

test('rejected event does not escape', function (): void {
    $events = [];
    $audit = new LegacyWorkerAudit(trail($events), 'inventory.device.edit', 'device', "7\nsecret");
    $audit->decision = AuditEvent::ALLOWED;
    $audit->outcome = AuditEvent::SUCCEEDED;

    $audit->recordAfter(null);

    expect($events)->toBe([]);
});

test('records resolved fields', function (): void {
    $events = [];
    $audit = new LegacyWorkerAudit(trail($events), 'inventory.device.create', 'device', 'new');
    $audit->correlate('0123456789abcdef0123456789abcdef');
    $audit->actorId = 42;
    $audit->targetId = '9';
    $audit->decision = AuditEvent::ALLOWED;
    $audit->outcome = AuditEvent::SUCCEEDED;

    $audit->recordAfter(null);

    expect($events)->toHaveCount(1);
    $record = json_decode($events[0]->json(), true, 8, JSON_THROW_ON_ERROR);
    unset($record['recorded_at']);
    expect($record)->toBe([
        'schema' => 'kadupul.audit.v1',
        'correlation_id' => '0123456789abcdef0123456789abcdef',
        'actor' => ['id' => 42],
        'action' => 'inventory.device.create',
        'target' => ['type' => 'device', 'id' => '9'],
        'decision' => 'allowed',
        'outcome' => 'succeeded',
    ]);
});

/** @param list<AuditEvent> $events */
function trail(array &$events = []): AuditTrail
{
    return new class ($events) implements AuditTrail {
        public function __construct(private array &$events) {}

        public function record(AuditEvent $event): void
        {
            $this->events[] = $event;
        }
    };
}
