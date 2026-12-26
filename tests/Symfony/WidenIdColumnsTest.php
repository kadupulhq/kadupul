<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\WidenIdColumns;
use Kadupul\Platform\Application\Port\ColumnCatalog;
use Kadupul\Platform\Application\Port\ColumnWidening;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\ReadModel\WideningEvent;
use Kadupul\Platform\Domain\Schema\ColumnDefinition;
use Kadupul\Platform\Domain\Schema\IdColumns;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\MockObject\MockObject;

require_once __DIR__ . '/WidenIdColumnsFixture.php';

pest()->extend(WidenIdColumnsFixture::class);

test('a fresh schema needs no statement', function (): void {
    $schema = self::freshSchema();
    $report = $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe([]);
    expect([$report->tables(), $report->failed()])->toBe([0, 0]);
    self::assertNotSame([], $report->steps);
    expect(array_filter($report->steps, static fn(array $s): bool => $s['event'] !== WideningEvent::AlreadyWide))->toBe([]);
    // rrdcheck's mediumint is only checked once a named local_data_id needed widening.
    expect(array_filter($report->steps, static fn(array $s): bool => $s['table'] === 'rrdcheck'))->toBe([]);
    expect($this->events)->toBe([]);
});

test('a narrow named column is widened and joins the shared names', function (): void {
    $schema = self::freshSchema();
    $schema['poller_output'] = [self::narrow('local_data_id')];
    $report = $this->widen($this->widening($schema))(false, null, true);
    // rrdcheck gets its own statement, as install/upgrades/1_2_17.php does.
    expect($this->sent)->toBe(['poller_output:local_data_id', 'rrdcheck:local_data_id']);
    expect($report->tables())->toBe(2);
    expect(array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetType, $e->targetId, $e->decision, $e->outcome], $this->events))->toBe([['database.widen-id-columns', 'database-table', 'local:poller_output', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED],
        ['database.widen-id-columns', 'database-table', 'local:rrdcheck', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]]);
    expect($this->events[1]->correlationId)->toBe($this->events[0]->correlationId);
});

test('each other table gets one statement for all its columns', function (): void {
    $schema = self::freshSchema();
    $schema['a'] = [self::narrow('graph_id'), new ColumnDefinition('data_id', 'int(11)', true, '5', ''), new ColumnDefinition('name', 'varchar(9)', false, '', '')];
    $schema['b'] = [new ColumnDefinition('graph_id', 'bigint(20) unsigned', false, '0', '')];
    $report = $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe(['a:graph_id,data_id']);
    expect($report->tables())->toBe(1);
    $b = array_values(array_filter($report->steps, static fn(array $s): bool => $s['table'] === 'b'));
    expect($b)->toBe([['table' => 'b', 'column' => 'graph_id', 'event' => WideningEvent::AlreadyWide, 'statement' => null]]);
});

test('an other table reports its statement where the original first printed it', function (): void {
    $schema = self::freshSchema();
    // The original printed each column as it met it; the statement line
    // takes the place of the first column that needed widening.
    $schema['a'] = [new ColumnDefinition('data_id', 'int(10) unsigned', false, '0', ''), self::narrow('graph_id')];
    $schema['b'] = [self::narrow('graph_id'), new ColumnDefinition('data_id', 'int(10) unsigned', false, '0', '')];
    $report = $this->widen($this->widening($schema))(false, null, true);
    $other = array_values(array_filter($report->steps, static fn(array $s): bool => in_array($s['table'], ['a', 'b'], true)));
    expect(self::trace($other))->toBe(['a.data_id=already_wide', 'a.*=widened', 'b.*=widened', 'b.data_id=already_wide']);
});

test('named tables report their statement after their columns', function (): void {
    $schema = self::freshSchema();
    $schema['data_template_data'][0] = new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment');
    $report = $this->widen($this->widening($schema))(false, null, true);
    $named = array_values(array_filter($report->steps, static fn(array $s): bool => $s['table'] === 'data_template_data'));
    expect(self::trace($named))->toBe(['data_template_data.local_data_template_data_id=already_wide', 'data_template_data.local_data_id=already_wide', 'data_template_data.*=widened']);
    expect($this->sent)->toBe(['data_template_data:id']);
});

test('id and auto increment columns do not join the shared names', function (): void {
    $schema = self::freshSchema();
    $schema['graph_local'] = [new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment')];
    $schema['graph_tree_items'] = [new ColumnDefinition('local_graph_id', 'mediumint(8) unsigned', false, null, 'AUTO_INCREMENT')];
    $schema['data_local'] = [self::narrow('id', null)];
    $schema['x'] = [new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment'), self::narrow('local_graph_id')];
    $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe(['graph_local:id', 'data_local:id', 'graph_tree_items:local_graph_id']);
});

test('generated and invisible columns are skipped', function (): void {
    $schema = self::freshSchema();
    $schema['poller_output'] = [new ColumnDefinition('local_data_id', 'mediumint(8) unsigned', false, null, 'VIRTUAL GENERATED')];
    $schema['a'] = [new ColumnDefinition('graph_id', 'mediumint(8) unsigned', false, '0', 'INVISIBLE'), new ColumnDefinition('data_id', 'int(10) unsigned', false, '0', 'INVISIBLE')];
    $report = $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe([]);
    // A skipped named column does not make rrdcheck's local_data_id a shared name.
    $touched = array_values(array_filter($report->steps, static fn(array $s): bool => in_array($s['table'], ['poller_output', 'a', 'rrdcheck'], true)));
    expect(self::trace($touched))->toBe(['poller_output.local_data_id=skipped', 'a.graph_id=skipped', 'a.data_id=already_wide']);
});

test('named columns match by exact name', function (): void {
    $schema = self::freshSchema();
    // The original's LIKE also matched these; only the exact name counts now.
    $schema['poller_output'] = [self::narrow('LOCAL_DATA_ID'), self::narrow('localXdata_id')];
    $schema['Poller_Item'] = [self::narrow('local_data_id')];
    $report = $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe([]);
    expect(self::trace(array_values(array_filter($report->steps, static fn(array $s): bool => $s['table'] === 'poller_output'))))->toBe(['poller_output.local_data_id=missing_column']);
});

test('a missing named table reports each column in order', function (): void {
    $schema = self::freshSchema();
    unset($schema['data_template_data']);
    $report = $this->widen($this->widening($schema))(false, null, true);
    $missing = array_values(array_filter($report->steps, static fn(array $s): bool => $s['event'] === WideningEvent::MissingColumn));
    expect(array_column($missing, 'column'))->toBe(['id', 'local_data_template_data_id', 'local_data_id']);
    expect($this->events)->toBe([]);
});

test('a failed statement is counted audited and the run continues', function (): void {
    $schema = self::freshSchema();
    $schema['poller_output'] = [self::narrow('local_data_id')];
    $report = $this->widen($this->widening($schema, false))(false, null, true);
    expect($this->sent)->toBe(['poller_output:local_data_id', 'rrdcheck:local_data_id']);
    expect([$report->tables(), $report->failed()])->toBe([2, 2]);
    expect(array_map(static fn(AuditEvent $e): string => $e->outcome, $this->events))->toBe([AuditEvent::FAILED, AuditEvent::FAILED]);
});

test('a hostile table name reaches the port verbatim and is audited by hash', function (): void {
    $hostile = 'a`; DROP TABLE host; --';
    $schema = self::freshSchema();
    $schema[$hostile] = [self::narrow('graph_id')];
    $this->widen($this->widening($schema))(false, null, true);
    expect($this->sent)->toBe([$hostile . ':graph_id']);
    expect([$this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['database-table-sha256', 'local:' . hash('sha256', $hostile), AuditEvent::SUCCEEDED]);
});

test('a dry run plans and runs nothing', function (): void {
    $schema = self::freshSchema();
    $schema['poller_output'] = [self::narrow('local_data_id')];
    $report = $this->widen($this->widening($schema))(false, null, false);
    expect($this->sent)->toBe([]);
    expect($report->dryRun)->toBeTrue();
    $planned = array_values(array_filter($report->steps, static fn(array $s): bool => $s['event'] === WideningEvent::Planned));
    expect(array_column($planned, 'statement'))->toBe(['poller_output:local_data_id', 'rrdcheck:local_data_id']);
    expect([$report->tables(), $report->failed()])->toBe([2, 0]);
    expect($this->events)->toBe([]);
});

test('a collector widens the main database', function (): void {
    $schema = self::freshSchema();
    $schema['poller_output'] = [self::narrow('local_data_id')];
    $report = $this->widen($this->widening($schema, true, DatabaseTarget::Main), true)(false, null, true);
    expect($report->main)->toBeTrue();
    expect($this->events[0]->targetId)->toBe('main:poller_output');
});

test('a collector with local widens its own database', function (): void {
    $report = $this->widen($this->widening(self::freshSchema()), true)(true, null, true);
    expect($report->main)->toBeFalse();
});

test('an operator without the upgrade realm is refused', function (): void {
    $widening = $this->createMock(ColumnWidening::class);
    $widening->expects(self::never())->method(self::anything());
    $this->expectException(InstallationAccessDenied::class);
    try {
        $this->widen($widening, false, false)(false, null, true);
    } finally {
        expect(array_map(static fn(AuditEvent $e): array => [$e->action, $e->decision, $e->outcome], $this->events))->toBe([['database.widen-id-columns', AuditEvent::DENIED, AuditEvent::DENIED]]);
    }
});

test('a refused dry run is audited as a dry run', function (): void {
    $widening = $this->createMock(ColumnWidening::class);
    $widening->expects(self::never())->method(self::anything());
    try {
        $this->widen($widening, false, false)(false, 'ops', false);
        self::fail('A dry run passes the same realm check.');
    } catch (InstallationAccessDenied) {
    }
    expect(array_map(static fn(AuditEvent $e): string => $e->action, $this->events))->toBe(['database.widen-id-columns.dry-run']);
});
