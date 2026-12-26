<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AuditEvent;

use Kadupul\IdentityAccess\Contract\AuditEvent;

test('produces closed versioned record', function (): void {
    $event = new AuditEvent(
        '0123456789abcdef0123456789abcdef',
        42,
        'inventory.device.edit',
        'device',
        '7',
        AuditEvent::ALLOWED,
        AuditEvent::SUCCEEDED,
        '2026-09-23T04:00:00Z',
    );

    expect(json_decode($event->json(), true, 8, JSON_THROW_ON_ERROR))->toBe([
        'schema' => 'kadupul.audit.v1',
        'recorded_at' => '2026-09-23T04:00:00Z',
        'correlation_id' => '0123456789abcdef0123456789abcdef',
        'actor' => ['id' => 42],
        'action' => 'inventory.device.edit',
        'target' => ['type' => 'device', 'id' => '7'],
        'decision' => 'allowed',
        'outcome' => 'succeeded',
    ]);
});

dataset('invalid events', function (): array {
    $valid = ['0123456789abcdef0123456789abcdef', 42, 'inventory.device.edit', 'device', '7', 'allowed', 'succeeded', '2026-09-23T04:00:00Z'];
    return [
        'correlation' => [array_replace($valid, [0 => '../request'])],
        'actor' => [array_replace($valid, [1 => 0])],
        'action' => [array_replace($valid, [2 => 'device edit'])],
        'target type' => [array_replace($valid, [3 => 'Device/Secret'])],
        'target id' => [array_replace($valid, [4 => "7\nsecret"])],
        'decision' => [array_replace($valid, [5 => 'maybe'])],
        'outcome' => [array_replace($valid, [6 => 'unknown'])],
        'denied mismatch' => [array_replace($valid, [5 => 'denied'])],
        'allowed mismatch' => [array_replace($valid, [6 => 'denied'])],
        'timestamp' => [array_replace($valid, [7 => 'yesterday'])],
    ];
});

test('rejects values outside the audit schema', function (array $arguments): void {
    $this->expectException(\InvalidArgumentException::class);
    new AuditEvent(...$arguments);
})->with('invalid events');
