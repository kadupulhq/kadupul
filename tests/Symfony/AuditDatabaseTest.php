<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AuditDatabase;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Platform\Application\Command\AuditDatabase;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Command\RemoteCollectorRefused;
use Kadupul\Platform\Application\Command\SchemaChangeAudit;
use Kadupul\Platform\Application\Port\AuditBaselineStore;
use Kadupul\Platform\Application\Port\AuditCatalog;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\Port\InstallationUpgrade;
use Kadupul\Platform\Application\Port\SchemaAudit;
use Kadupul\Platform\Application\ReadModel\AlterResult;
use Kadupul\Platform\Application\ReadModel\AuditOutcome;
use Kadupul\Platform\Application\ReadModel\BaselineOutcome;
use Kadupul\Platform\Application\ReadModel\UpgradeOutput;
use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\AuditMode;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\BaselineIndex;
use Kadupul\Platform\Domain\Schema\InvalidAuditSchema;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use PHPUnit\Framework\MockObject\MockObject;

beforeEach(function (): void {
    $this->events = [];
});

function audit(SchemaAudit $schema, AuditBaselineStore $baseline, ?InstallationUpgrade $upgrade = null, bool $allowed = true, bool $collector = false): AuditDatabase
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(1, 'admin'));
    $operator->method('canUpgradeInstallation')->willReturn($allowed);
    $maintenance = test()->createStub(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn($collector);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new AuditDatabase(new MaintenanceTarget($operator, $maintenance), $maintenance, $schema, $baseline, $upgrade ?? test()->createMock(InstallationUpgrade::class), new SchemaChangeAudit($trail));
}

/** poller_command lost its poller_id column's default and gained an index. */
function catalog(): AuditCatalog
{
    $columns = [['Field' => 'poller_id', 'Type' => 'int(10) unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '']];
    $indexes = [['Table' => 'poller_command', 'Non_unique' => '1', 'Key_name' => 'stray', 'Seq_in_index' => '1', 'Column_name' => 'poller_id',
        'Collation' => 'A', 'Cardinality' => '0', 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => '']];

    return new AuditCatalog([
        new LiveTable('poller_command', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), $columns, $indexes),
        new LiveTable('thold_data', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), [], []),
    ], PluginSchemaChanges::none());
}

function baseline(): AuditBaseline
{
    return new AuditBaseline([new BaselineColumn('poller_command', 1, 'poller_id', 'int(10) unsigned', 'NO', '', '7', '')], []);
}

test('case insensitive baseline matching does not invent a missing table', function (): void {
    $live = new LiveTable('Host', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), [
        ['Field' => 'id', 'Type' => 'int', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''],
    ], []);
    $schema = schema('1.3.0', new AuditCatalog([$live], PluginSchemaChanges::none()));
    $baseline = new AuditBaseline([new BaselineColumn('host', 1, 'id', 'int', 'NO', '', '0', '')], []);

    $report = audit($schema, store($baseline))(AuditMode::Report, false, null, false);

    expect(array_map(static fn(TableAudit $table): string => $table->table, $report->tables))->toBe(['Host'])
        ->and($report->alters)->toBe([])
        ->and($report->tables[0]->errors)->toBe(0);
});

function schema(string $version = '1.3.0', ?AuditCatalog $catalog = null): SchemaAudit&MockObject
{
    $schema = test()->createMock(SchemaAudit::class);
    $schema->method('codeVersion')->willReturn('1.3.0');
    $schema->method('databaseVersion')->willReturn($version);
    $schema->method('catalog')->willReturn($catalog ?? catalog());
    $schema->method('statement')->willReturn('ALTER TABLE `poller_command` typed');

    return $schema;
}

function listing(AuditCatalog $catalog): SchemaAudit
{
    $schema = test()->createStub(SchemaAudit::class);
    $schema->method('codeVersion')->willReturn('1.3.0');
    $schema->method('databaseVersion')->willReturn('1.3.0');
    $schema->method('catalog')->willReturn($catalog);

    return $schema;
}

function store(?AuditBaseline $baseline = null): AuditBaselineStore&MockObject
{
    $store = test()->createMock(AuditBaselineStore::class);
    $store->method('read')->willReturn($baseline ?? baseline());

    return $store;
}

/** @return list<array{0: string, 1: string, 2: string}> */
function events(): array
{
    return array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetType . ' ' . $e->targetId, $e->outcome], test()->events);
}

test('a report loads the baseline then audits every table', function (): void {
    $store = store();
    $store->expects($this->once())->method('reset')->with(DatabaseTarget::Local)->willReturn(null);
    $store->expects($this->once())->method('replace')->with(DatabaseTarget::Local, baseline())->willReturn(true);
    $schema = schema();
    $schema->expects($this->never())->method('alter');

    $report = audit($schema, $store)(AuditMode::Report, false, null, true);

    expect([$report->outcome, $report->baseline])->toBe([AuditOutcome::Completed, BaselineOutcome::Loaded])
        ->and(array_map(static fn($table): string => $table->table, $report->tables))->toBe(['poller_command', 'thold_data'])
        ->and($report->tables[0]->findings)->toBe(["ERROR Col: 'poller_id', Attribute 'Default' invalid. Should be: '7', Is: NULL", "WARNING Index: 'stray', does not exist in default Kadupul.  Dropping."])
        ->and($report->alters)->toBe([])
        ->and(events())->toBe([
            ['database.audit', 'database-maintenance local:audit-schema-reset', 'succeeded'],
            ['database.audit', 'database-table local:table_columns', 'succeeded'],
            ['database.audit', 'database-table local:table_indexes', 'succeeded'],
        ]);
});

test('a repair sends each buildable alter and audits it', function (): void {
    $store = store();
    $store->method('replace')->willReturn(true);
    $schema = schema();
    $schema->expects($this->once())->method('alter')->with(DatabaseTarget::Local, $this->callback(static fn($alter): bool => $alter->table === 'poller_command'), catalog()->table('poller_command'))->willReturn(false);

    $report = audit($schema, $store)(AuditMode::Repair, false, null, true);

    expect($report->alters)->toBe([['table' => 'poller_command', 'legacy' => "ALTER TABLE `poller_command`\n   MODIFY COLUMN `poller_id` int(10) unsigned NOT NULL DEFAULT '7',\n   DROP INDEX stray,\n   ROW_FORMAT=Dynamic CHARSET=utf8mb4;",
        'result' => AlterResult::Failed, 'statement' => 'ALTER TABLE `poller_command` typed']])
        ->and(events()[3])->toBe(['database.audit', 'database-table local:poller_command', 'failed'])
        ->and($report->failed())->toBe(1);
});

test('a deleted baseline table is reported and never recreated by repair', function (): void {
    $baseline = new AuditBaseline([
        new BaselineColumn('poller_command', 1, 'poller_id', 'int(10) unsigned', 'NO', '', '7', ''),
        new BaselineColumn('data_debug', 1, 'id', 'int(10) unsigned', 'NO', 'PRI', null, 'auto_increment'),
    ], []);
    $store = store($baseline);
    $store->method('replace')->willReturn(true);
    $schema = schema();
    $schema->method('alter')->willReturn(true);

    $report = audit($schema, $store)(AuditMode::Repair, false, null, true);

    $missing = array_find($report->tables, static fn(TableAudit $table): bool => $table->table === 'data_debug');
    expect($missing)->not->toBeNull()
        ->and([$missing->status, $missing->errors, $missing->clauses])->toBe([AuditTableStatus::Missing, 1, []])
        ->and(array_column($report->alters, 'table'))->toBe(['poller_command'])
        ->and($report->failed())->toBe(1);
});

test('an unbuildable alter fails without a statement', function (): void {
    $store = store(new AuditBaseline([new BaselineColumn('poller_command', 1, 'poller_id', 'int(10) unsigned', 'NO', '', '7', '')], [
        new BaselineIndex('poller_command', 1, 'poller_id', 1, 'poller_id', 'A', 0, null, null, '', null, ''),
    ]));
    $store->method('replace')->willReturn(true);
    $schema = schema();
    $schema->expects($this->never())->method('statement');
    $schema->expects($this->never())->method('alter');

    $report = audit($schema, $store)(AuditMode::Repair, false, null, true);

    expect([$report->alters[0]['result'], $report->alters[0]['statement']])->toBe([AlterResult::Failed, null])
        ->and(events()[3])->toBe(['database.audit', 'database-table local:poller_command', 'failed']);
});

test('a dry run changes nothing and plans the alters', function (): void {
    $store = store();
    $store->expects($this->never())->method('reset');
    $store->expects($this->never())->method('replace');
    $schema = schema();
    $schema->expects($this->never())->method('alter');

    $report = audit($schema, $store)(AuditMode::Repair, false, null, false);

    expect([$report->baseline, $report->dryRun, $report->alters[0]['result'], $report->alters[0]['statement']])->toBe([BaselineOutcome::Planned, true, AlterResult::Planned, 'ALTER TABLE `poller_command` typed'])
        ->and($this->events)->toBe([]);
});

test('invalid dry run and alters never read the live catalog', function (): void {
    foreach ([AuditMode::Report, AuditMode::Alters] as $mode) {
        foreach ([null, new InvalidAuditSchema(3)] as $problem) {
            $this->events = [];
            $store = $this->createMock(AuditBaselineStore::class);
            $problem === null ? $store->method('read')->willReturn(null) : $store->method('read')->willThrowException($problem);
            $store->expects($this->never())->method('reset');
            $store->expects($this->never())->method('replace');
            $schema = schema();
            $schema->expects($this->never())->method('catalog');
            $report = audit($schema, $store)($mode, false, null, false);
            expect($report->baseline)->toBe($problem === null ? BaselineOutcome::FileMissing : BaselineOutcome::Unparsable)
                ->and($report->tables)->toBe([])
                ->and($report->alters)->toBe([])
                ->and(events())->toBe([]);
        }
    }
});

test('a missing file stops before reset or comparison', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->method('read')->willReturn(null);
    $store->expects($this->never())->method('reset');
    $store->expects($this->never())->method('replace');
    $schema = schema();

    $report = audit($schema, $store)(AuditMode::Report, false, null, true);

    expect($report->baseline)->toBe(BaselineOutcome::FileMissing)
        ->and($report->tables)->toBe([])
        ->and($report->failed())->toBe(1)
        ->and(events())->toBe([])
        ->and($report->alters)->toBe([]);
});

// Invalid input cannot mutate tables or authorize schema comparison.
test('a missing or unparsable file records no mutations', function (): void {
    foreach ([null, new InvalidAuditSchema(3)] as $problem) {
        $this->events = [];
        $store = $this->createMock(AuditBaselineStore::class);
        $problem === null ? $store->method('read')->willReturn(null) : $store->method('read')->willThrowException($problem);
        $store->expects($this->never())->method('reset');
        $store->expects($this->never())->method('replace');

        $report = audit(schema(), $store)(AuditMode::Repair, false, null, true);

        expect(events())->toBe([])
            ->and($report->failed())->toBe(1);
    }
});

test('a failed reload stops before comparison and repair', function (): void {
    $store = store();
    $store->method('reset')->willReturn(null);
    $store->expects($this->once())->method('replace')->willReturn(false);
    $schema = schema();
    $schema->expects($this->never())->method('alter');

    $report = audit($schema, $store)(AuditMode::Report, false, null, true);

    expect($report->baseline)->toBe(BaselineOutcome::LoadFailed);
    // A failed publication cannot produce an audit result.
    expect($report->tables)->toBe([])
        ->and($report->alters)->toBe([])
        ->and($report->failed())->toBe(1)
        ->and(events())->toBe([
            ['database.audit', 'database-maintenance local:audit-schema-reset', 'succeeded'],
            ['database.audit', 'database-table local:table_columns', 'failed'],
            ['database.audit', 'database-table local:table_indexes', 'failed'],
        ]);
});

test('an unparsable file is reported with its line', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->method('read')->willThrowException(new InvalidAuditSchema(42));
    $store->method('reset')->willReturn(null);
    $store->expects($this->never())->method('replace');

    $report = audit(schema(), $store)(AuditMode::Create, false, null, true);

    expect([$report->baseline, $report->unparsableLine])->toBe([BaselineOutcome::Unparsable, 42]);
});

test('a create failure stops the run', function (): void {
    $store = store();
    $store->method('reset')->willReturn('table_indexes');
    $schema = schema();
    $schema->expects($this->never())->method('catalog');

    $report = audit($schema, $store)(AuditMode::Repair, false, null, true);

    expect([$report->baseline, $report->uncreated])->toBe([BaselineOutcome::CreateFailed, 'table_indexes'])
        ->and(events()[0][2])->toBe('failed');
});

test('an older database stops without upgrade', function (): void {
    $store = store();
    $store->expects($this->never())->method('reset');

    expect(audit(schema('1.2.31'), $store)(AuditMode::Report, false, null, true)->outcome)->toBe(AuditOutcome::UpgradeRequired);
});

test('the upgrade runs first and is audited', function (): void {
    $upgrade = $this->createMock(InstallationUpgrade::class);
    $upgrade->expects($this->once())->method('run')->willReturn(new UpgradeOutput("upgraded\n", '', true));
    $store = store();
    $store->method('replace')->willReturn(true);

    $report = audit(schema('1.2.31'), $store, $upgrade)(AuditMode::Create, true, null, true);

    expect($report->upgrade->stdout)->toBe("upgraded\n")
        ->and(events()[0])->toBe(['database.audit', 'database-maintenance local:upgrade', 'succeeded']);
});

test('a failed upgrade stops before the mode touches anything', function (): void {
    $upgrade = $this->createStub(InstallationUpgrade::class);
    $upgrade->method('run')->willReturn(new UpgradeOutput("half way\n", '', false));
    $store = store();
    $store->expects($this->never())->method('reset');
    $store->expects($this->never())->method('replace');
    $schema = schema('1.2.31');
    $schema->expects($this->never())->method('catalog');
    $schema->expects($this->never())->method('alter');

    $report = audit($schema, $store, $upgrade)(AuditMode::Repair, true, null, true);

    expect([$report->outcome, $report->mode, $report->dryRun, $report->upgrade?->stdout])->toBe([AuditOutcome::UpgradeFailed, AuditMode::Repair, false, "half way\n"])
        ->and($report->failed())->toBe(1)
        ->and(events())->toBe([['database.audit', 'database-maintenance local:upgrade', 'failed']]);
});

test('a successful upgrade still runs the repair', function (): void {
    $upgrade = $this->createStub(InstallationUpgrade::class);
    $upgrade->method('run')->willReturn(new UpgradeOutput('', '', true));
    $store = store();
    $store->method('replace')->willReturn(true);
    $schema = schema('1.2.31');
    $schema->expects($this->once())->method('alter')->willReturn(true);

    $report = audit($schema, $store, $upgrade)(AuditMode::Repair, true, null, true);

    expect([$report->outcome, $report->alters[0]['result'], $report->failed()])->toBe([AuditOutcome::Completed, AlterResult::Altered, 0])
        ->and(events()[0])->toBe(['database.audit', 'database-maintenance local:upgrade', 'succeeded']);
});

test('a dry run only plans the upgrade', function (): void {
    $upgrade = $this->createMock(InstallationUpgrade::class);
    $upgrade->expects($this->never())->method('run');

    $report = audit(schema('1.2.31'), store(), $upgrade)(AuditMode::Create, true, null, false);

    expect($report->upgradePlanned)->toBeTrue()
        ->and($report->upgrade)->toBeNull();
});

test('load imports after the reset then exports', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects($this->once())->method('reset')->willReturn(null);
    $store->expects($this->once())->method('import')->with(DatabaseTarget::Local, catalog())->willReturn(true);
    $store->method('dumpPath')->willReturn('/srv/kadupul/docs/audit_schema.sql');
    $store->expects($this->once())->method('export')->willReturn(false);

    $report = audit(schema(), $store)(AuditMode::Load, false, null, true);

    expect([$report->imported, $report->exported])->toBe([['poller_command', 'thold_data'], false])
        ->and(events()[3])->toBe(['database.audit', 'database-maintenance local:audit-schema-export', 'failed'])
        ->and($report->baseline)->toBeNull();
    // DbalAuditBaselineStore returns false for a timed-out or unwritable
    // dump too (DbalSchemaAuditTest), so either is recorded as this failure.
    expect($this->events)->toHaveCount(4)
        ->and($report->failed())->toBe(1);
});

test('a failed import fails the load', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->method('reset')->willReturn(null);
    $store->expects($this->once())->method('import')->willReturn(false);
    $store->method('dumpPath')->willReturn('/srv/kadupul/docs/audit_schema.sql');
    $store->expects($this->never())->method('export');

    $report = audit(schema(), $store)(AuditMode::Load, false, null, true);

    expect([$report->baseline, $report->exported, $report->failed()])->toBe([BaselineOutcome::LoadFailed, null, 1])
        ->and(events()[1])->toBe(['database.audit', 'database-table local:table_columns', 'failed']);
});

// An applied --load creates the two audit tables before it lists the
// schema; a dry run creates nothing, so it adds them where SHOW TABLES
// would have listed them, and both runs list the same tables.
test('a dry run load lists what an applied load imports', function (): void {
    $status = new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0);
    $before = new AuditCatalog([new LiveTable('host', $status, [], []), new LiveTable('poller', $status, [], []), new LiveTable('user_auth', $status, [], [])], PluginSchemaChanges::none());
    $after = new AuditCatalog([new LiveTable('host', $status, [], []), new LiveTable('poller', $status, [], []), new LiveTable('table_columns', $status, [], []),
        new LiveTable('table_indexes', $status, [], []), new LiveTable('user_auth', $status, [], [])], PluginSchemaChanges::none());
    $store = $this->createStub(AuditBaselineStore::class);
    $store->method('reset')->willReturn(null);
    $store->method('import')->willReturn(true);

    $dry = audit(listing($before), $store)(AuditMode::Load, false, null, false);
    $applied = audit(listing($after), $store)(AuditMode::Load, false, null, true);

    expect($dry->imported)->toBe(['host', 'poller', 'table_columns', 'table_indexes', 'user_auth'])
        ->toBe($applied->imported);
    // Already present, they are not listed twice.
    expect(audit(listing($after), $store)(AuditMode::Load, false, null, false)->imported)->toBe($applied->imported);
});

test('a remote collector is refused before any lookup', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects($this->never())->method('read');
    $store->expects($this->never())->method('reset');
    $schema = $this->createMock(SchemaAudit::class);
    $schema->expects($this->never())->method('databaseVersion');
    $schema->expects($this->never())->method('catalog');
    $audit = audit($schema, $store, null, true, true);

    expect($audit->refusesThisCollector())->toBeTrue()
        ->and(audit($schema, $store)->refusesThisCollector())->toBeFalse();
    foreach ([true => 'database.audit', false => 'database.audit.dry-run'] as $apply => $action) {
        $this->events = [];
        expect(fn() => $audit(AuditMode::Repair, false, null, (bool) $apply))->toThrow(function (RemoteCollectorRefused $refused) use (&$action): void {
            expect($refused->getMessage())->toBe('The audit runs on the main data collector only.')
                ->and(events())->toBe([[$action, 'database local', 'denied']]);
        }, message: 'Expected a refusal');
    }
});

test('a refusal is audited and runs nothing', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects($this->never())->method('read');

    try {
        audit(schema(), $store, null, false)(AuditMode::Repair, false, null, false);
        $this->fail('Expected a refusal');
    } catch (InstallationAccessDenied) {
        expect(events())->toBe([['database.audit.dry-run', 'database local', 'denied']]);
    }
});

test('no mode stops after the version check', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects($this->never())->method('read');

    expect(audit(schema(), $store)(null, false, null, true)->outcome)->toBe(AuditOutcome::NoMode);
});
