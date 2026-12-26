<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\MaintenanceRealm;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Tests\Fixtures\MaintenanceOperator;

trait SchemaChangeAuditFixture
{
    use MaintenanceOperator;

    /** An operator who holds Settings/Utilities (realm 15) but not Installation/Upgrades (realm 26). */
    private function utilitiesOnly(): MaintenanceTarget
    {
        return $this->maintenanceTarget(false, false, true, new Actor(7, 'ops'));
    }
}

pest()->use(SchemaChangeAuditFixture::class);

test('the default realm is still installation upgrades', function (): void {
    // The five-argument callers, ConvertTables and WidenIdColumns, must
    // keep requiring realm 26.
    try {
        $this->recordingAudit()->select($this->utilitiesOnly(), 'database.convert-tables', false, null, true);
        self::fail('A realm-15 operator passed the realm-26 check.');
    } catch (InstallationAccessDenied $denied) {
        expect($denied->actorId)->toBe(7);
    }
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['database.convert-tables', 'database', 'local', AuditEvent::DENIED]);
});

test('a caller can name the utilities realm', function (): void {
    $scope = $this->recordingAudit()->select($this->utilitiesOnly(), 'database.audit', false, null, false, MaintenanceRealm::Utilities);

    expect([$scope->target, $scope->actor->id])->toBe([DatabaseTarget::Local, 7]);
    expect($this->events)->toBe([]);
});

test('a step records one maintenance event', function (): void {
    $audit = $this->recordingAudit();
    $correlation = $audit->correlation();

    $audit->step($correlation, 7, 'database.audit', DatabaseTarget::Main, 'upgrade', true);
    $audit->step($correlation, 7, 'database.audit', DatabaseTarget::Local, 'audit-schema-export', false);

    expect(array_map(static fn(AuditEvent $event): array => [$event->correlationId, $event->actorId, $event->action, $event->targetType, $event->targetId, $event->decision, $event->outcome], $this->events))->toBe([
        [$correlation, 7, 'database.audit', 'database-maintenance', 'main:upgrade', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED],
        [$correlation, 7, 'database.audit', 'database-maintenance', 'local:audit-schema-export', AuditEvent::ALLOWED, AuditEvent::FAILED],
    ]);
});

test('a step name the audit cannot carry surfaces', function (): void {
    $this->expectException(\InvalidArgumentException::class);

    $this->recordingAudit()->step($this->recordingAudit()->correlation(), 7, 'database.audit', DatabaseTarget::Local, 'not a step', true);
});
