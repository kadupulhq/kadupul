<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Command\ConvertTables;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\SchemaChangeAudit;
use Kadupul\Platform\Application\Command\TableConversionStep;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\Port\TableCatalog;
use Kadupul\Platform\Application\Port\TableConversion;
use Kadupul\Platform\Application\ReadModel\ConversionOutcome;
use Kadupul\Platform\Application\ReadModel\TableOutcome;
use Kadupul\Platform\Application\ReadModel\TableResult;
use Kadupul\Platform\Domain\Schema\ConversionFlag;
use Kadupul\Platform\Domain\Schema\ConversionOptions;
use Kadupul\Platform\Domain\Schema\TableChange;
use Kadupul\Platform\Domain\Schema\TableCharset;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Infrastructure\Doctrine\MainDatabaseNotConfigured;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

abstract class ConvertTablesFixture extends TestCase
{
    use MaintenanceOperator;

    protected function convert(TableConversion $conversion, bool $collector = false, bool $upgrade = true, ?SchemaChangeAudit $audit = null): ConvertTables
    {
        return new ConvertTables($this->maintenanceTarget($collector, $upgrade), $conversion, new TableConversionStep($conversion), $audit ?? $this->recordingAudit());
    }

    /**
     * @param list<ConversionFlag> $flags
     * @param list<string> $skip
     */
    protected static function options(array $flags, ?string $table = null, array $skip = []): ConversionOptions
    {
        return new ConversionOptions($flags, $table, $skip, '1000000');
    }

    protected static function myisam(): TableStatus
    {
        return new TableStatus('MyISAM', 'latin1_swedish_ci', 'Fixed', 2);
    }

    /** A conversion port whose InnoDB checks pass; tests add expectations. */
    protected function conversion(): TableConversion&MockObject
    {
        $conversion = $this->createMock(TableConversion::class);
        $conversion->method('innodbEnabled')->willReturn(true);
        $conversion->method('filePerTable')->willReturn(true);

        return $conversion;
    }

    /** @return iterable<string, array{bool, bool, DatabaseTarget}> */
    public static function targets(): iterable
    {
        yield 'primary' => [false, false, DatabaseTarget::Local];
        yield 'collector' => [true, false, DatabaseTarget::Main];
        yield 'collector with --local' => [true, true, DatabaseTarget::Local];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function hostileNames(): iterable
    {
        yield 'other case' => ['Host', 'database-table', 'local:Host'];
        yield 'backtick' => ['host`', 'database-table-sha256', 'local:' . hash('sha256', 'host`')];
        yield 'statement break' => ['host; DROP TABLE settings', 'database-table-sha256', 'local:' . hash('sha256', 'host; DROP TABLE settings')];
        yield 'trailing space' => ['host ', 'database-table-sha256', 'local:' . hash('sha256', 'host ')];
    }

    /** @return iterable<string, array{string}> */
    public static function unusualNames(): iterable
    {
        yield 'dollar' => ['a$b'];
        yield 'backtick' => ['we`ird'];
    }
}

pest()->extend(ConvertTablesFixture::class);

dataset('targets', ConvertTablesFixture::targets(...));

dataset('hostile names', ConvertTablesFixture::hostileNames(...));

dataset('unusual names', ConvertTablesFixture::unusualNames(...));

test('the installer call converts the named table and audits it', function (): void {
    $conversion = $this->conversion();
    $conversion->expects(test()->atLeastOnce())->method('tableStatuses')->with(DatabaseTarget::Local)->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->expects(self::never())->method('baseTables');
    $change = new TableChange(true, TableCharset::Utf8mb4, true);
    $conversion->expects(test()->atLeastOnce())->method('statement')->with(DatabaseTarget::Local, 'host', $change)->willReturn('ALTER TABLE `host` x');
    $conversion->expects(self::once())->method('convert')->with(DatabaseTarget::Local, 'host', $change)->willReturn(true);
    $conversion->expects(self::never())->method('recordFailure');

    $report = $this->convert($conversion)(self::options([ConversionFlag::Utf8, ConversionFlag::Innodb, ConversionFlag::Dynamic], 'host'), false, null, true);

    expect($report->outcome)->toBe(ConversionOutcome::Completed);
    expect($report->tables)->toBe([['name' => 'host', 'result' => TableResult::Converted, 'rows' => 2, 'statement' => 'ALTER TABLE `host` x']]);
    expect(array_map(
        static fn(AuditEvent $e): array => [$e->action, $e->targetType, $e->targetId, $e->decision, $e->outcome, $e->actorId],
        $this->events,
    ))->toBe([['database.convert-tables', 'database-table', 'local:host', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 1]]);
});

test('an unlisted table is reported failed without a statement', function (): void {
    $conversion = $this->conversion();
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->expects(self::never())->method('statement');
    $conversion->expects(self::never())->method('convert');
    $conversion->expects(self::once())->method('recordFailure')->with(
        DatabaseTarget::Local,
        "FATAL: Conversion of Table 'HOST`; DROP TABLE x' Failed.  Command: 'ALTER TABLE `HOST`; DROP TABLE x`  CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'",
    );

    $report = $this->convert($conversion)(self::options([ConversionFlag::Utf8], 'HOST`; DROP TABLE x'), false, null, true);

    expect($report->tables)->toBe([['name' => 'HOST`; DROP TABLE x', 'result' => TableResult::Failed, 'rows' => null, 'statement' => null]]);
    expect(array_map(
        static fn(AuditEvent $e): array => [$e->targetType, $e->targetId, $e->decision, $e->outcome],
        $this->events,
    ))->toBe([['database-table-sha256', 'local:' . hash('sha256', 'HOST`; DROP TABLE x'), AuditEvent::ALLOWED, AuditEvent::FAILED]]);
});

test('a failed statement is logged audited and the run continues', function (): void {
    $conversion = $this->conversion();
    $conversion->method('baseTables')->willReturn(['a', 'b', 'c']);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['a' => self::myisam(), 'b' => self::myisam(), 'c' => new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 9)]));
    $conversion->method('statement')->willReturnCallback(static fn(DatabaseTarget $target, string $table): string => 'ALTER TABLE ' . $table);
    $conversion->method('convert')->willReturnCallback(static fn(DatabaseTarget $target, string $table): bool => $table !== 'a');
    $conversion->expects(self::once())->method('recordFailure')->with(DatabaseTarget::Local, "FATAL: Conversion of Table 'a' Failed.  Command: 'ALTER TABLE `a`  ENGINE=Innodb'");

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb]), false, null, true);

    expect(array_column($report->tables, 'result'))->toBe([TableResult::Failed, TableResult::Converted, TableResult::Skipped]);
    expect($report->failed())->toBe(1);
    expect(array_map(static fn(AuditEvent $e): string => $e->outcome, $this->events))->toBe([AuditEvent::FAILED, AuditEvent::SUCCEEDED]);
    expect($this->events[1]->correlationId)->toBe($this->events[0]->correlationId);
});

/**
 * The report walks baseTables(), never the catalog's own key order: a
 * catalog built with its rows in a different order than baseTables()
 * must still produce the same, baseTables()-ordered report. This pins
 * that MaintenanceConnections::tableCatalog()'s ORDER BY (added for audit
 * parity with the original's SHOW TABLES walk) cannot reorder convert's
 * output, because status() and has() are name lookups, not a walk.
 */
test('the report order follows base tables not the catalogs key order', function (): void {
    $conversion = $this->conversion();
    $conversion->method('baseTables')->willReturn(['a', 'b', 'c']);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['c' => self::myisam(), 'a' => self::myisam(), 'b' => self::myisam()]));
    $conversion->method('statement')->willReturnCallback(static fn(DatabaseTarget $target, string $table): string => 'ALTER TABLE ' . $table);
    $conversion->method('convert')->willReturn(true);

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb]), false, null, true);

    expect(array_column($report->tables, 'name'))->toBe(['a', 'b', 'c']);
});

test('an audit failure does not replace the result', function (): void {
    $trail = $this->createStub(AuditTrail::class);
    $trail->method('record')->willThrowException(new \RuntimeException('Audit sink is unavailable.'));
    $conversion = $this->conversion();
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->method('statement')->willReturn('ALTER TABLE `host` ENGINE=InnoDB');
    $conversion->method('convert')->willReturn(true);

    $report = $this->convert($conversion, audit: new SchemaChangeAudit($trail))(self::options([ConversionFlag::Innodb], 'host'), false, null, true);

    expect($report->tables[0]['result'])->toBe(TableResult::Converted);
});

test('an unknown skip table stops before any table', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->expects(self::never())->method('innodbEnabled');
    $conversion->expects(self::never())->method('convert');

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb], null, ['host', 'hosts']), false, null, true);

    expect([$report->outcome, $report->missingSkipTable])->toBe([ConversionOutcome::SkipTableMissing, 'hosts']);
});

test('disabled innodb stops before any table', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->method('innodbEnabled')->willReturn(false);
    $conversion->expects(self::never())->method('filePerTable');
    $conversion->expects(self::never())->method('convert');

    expect($this->convert($conversion)(self::options([ConversionFlag::Innodb]), false, null, true)->outcome)->toBe(ConversionOutcome::InnodbDisabled);
});

test('file per table off stops before any table', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->method('innodbEnabled')->willReturn(true);
    $conversion->method('filePerTable')->willReturn(false);
    $conversion->expects(self::never())->method('convert');

    expect($this->convert($conversion)(self::options([ConversionFlag::Innodb]), false, null, true)->outcome)->toBe(ConversionOutcome::FilePerTableDisabled);
});

test('innodb checks run only for innodb conversions', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog([]));
    $conversion->method('baseTables')->willReturn([]);
    $conversion->expects(self::never())->method('innodbEnabled');
    $conversion->expects(self::never())->method('filePerTable');

    expect($this->convert($conversion)(self::options([ConversionFlag::Utf8]), false, null, true)->outcome)->toBe(ConversionOutcome::Completed);
});

test('a dry run plans every statement and runs none', function (): void {
    $conversion = $this->conversion();
    $conversion->method('baseTables')->willReturn(['a', 'gone']);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['a' => self::myisam()]));
    $conversion->method('statement')->willReturn('ALTER TABLE `a` x');
    $conversion->expects(self::never())->method('convert');
    $conversion->expects(self::never())->method('recordFailure');

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb, ConversionFlag::Utf8]), false, null, false);

    expect($report->dryRun)->toBeTrue();
    expect($report->tables)->toBe([
        ['name' => 'a', 'result' => TableResult::Planned, 'rows' => 2, 'statement' => 'ALTER TABLE `a` x'],
        ['name' => 'gone', 'result' => TableResult::Failed, 'rows' => null, 'statement' => null],
    ]);
    expect($this->events)->toBe([]);
});

test('the target follows the collector rule', function (bool $collector, bool $local, DatabaseTarget $expected): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->expects(self::once())->method('tableStatuses')->with($expected)->willReturn(new TableCatalog([]));
    $conversion->method('baseTables')->willReturn([]);

    $report = $this->convert($conversion, $collector)(self::options([ConversionFlag::Utf8]), $local, null, true);

    expect($report->main)->toBe($expected === DatabaseTarget::Main);
})->with('targets');

test('a missing main database propagates', function (): void {
    $conversion = $this->createStub(TableConversion::class);
    $conversion->method('tableStatuses')->willThrowException(new MainDatabaseNotConfigured());
    $this->expectException(MainDatabaseNotConfigured::class);
    $this->convert($conversion, true)(self::options([ConversionFlag::Innodb]), false, null, true);
});

test('an operator without the upgrade realm is refused and audited', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->expects(self::never())->method(self::anything());
    try {
        $this->convert($conversion, true, false)(self::options([ConversionFlag::Innodb]), false, 'ops', true);
        self::fail('Expected a refusal');
    } catch (InstallationAccessDenied $denied) {
        expect([$denied->actorId, $denied->target])->toBe([1, DatabaseTarget::Main]);
    }
    expect(array_map(
        static fn(AuditEvent $e): array => [$e->decision, $e->outcome, $e->targetType, $e->targetId, $e->actorId],
        $this->events,
    ))->toBe([[AuditEvent::DENIED, AuditEvent::DENIED, 'database', 'main', 1]]);
});

test('a dry run is refused the same way and the denial says so', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->expects(self::never())->method(self::anything());
    try {
        $this->convert($conversion, false, false)(self::options([ConversionFlag::Utf8]), false, null, false);
        self::fail('Expected a refusal');
    } catch (InstallationAccessDenied $denied) {
        expect($denied->target)->toBe(DatabaseTarget::Local);
    }
    expect(array_map(
        static fn(AuditEvent $e): array => [$e->action, $e->decision, $e->targetType, $e->targetId],
        $this->events,
    ))->toBe([['database.convert-tables.dry-run', AuditEvent::DENIED, 'database', 'local']]);
});

test('statement events name the main database on a collector', function (): void {
    $conversion = $this->conversion();
    $conversion->expects(test()->atLeastOnce())->method('tableStatuses')->with(DatabaseTarget::Main)->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->method('statement')->willReturn('ALTER TABLE `host` ENGINE=InnoDB');
    $conversion->method('convert')->willReturn(true);

    $this->convert($conversion, true)(self::options([ConversionFlag::Innodb], 'host'), false, null, true);

    expect(array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetId], $this->events))->toBe([['database.convert-tables', 'main:host']]);
});

/**
 * Only an exact key of the target's own catalog reaches DDL. These names
 * differ from a listed table by letter case, or carry a backtick, a
 * semicolon or a space, and none is listed.
 */
test('an unlisted hostile name never reaches a statement', function (string $name, string $type, string $id): void {
    $conversion = $this->conversion();
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));
    $conversion->expects(self::never())->method('statement');
    $conversion->expects(self::never())->method('convert');

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb, ConversionFlag::Utf8], $name), false, null, true);

    expect(array_column($report->tables, 'result'))->toBe([TableResult::Failed]);
    // The refused attempt is still audited once, as failed.
    expect(array_map(static fn(AuditEvent $e): array => [$e->targetType, $e->targetId, $e->outcome], $this->events))->toBe([[$type, $id, AuditEvent::FAILED]]);
})->with('hostile names');

/** Names the audit id cannot carry are recorded by hash, one event each. */
test('a listed unusual name is audited by its hash', function (string $name): void {
    $conversion = $this->conversion();
    $conversion->method('tableStatuses')->willReturn(new TableCatalog([$name => self::myisam()]));
    $conversion->method('statement')->willReturn('ALTER TABLE x');
    $conversion->expects(self::once())->method('convert')->with(DatabaseTarget::Local, $name, new TableChange(false, null, true))->willReturn(true);

    $this->convert($conversion)(self::options([ConversionFlag::Innodb], $name), false, null, true);

    expect(array_map(
        static fn(AuditEvent $e): array => [$e->targetType, $e->targetId, $e->outcome],
        $this->events,
    ))->toBe([['database-table-sha256', 'local:' . hash('sha256', $name), AuditEvent::SUCCEEDED]]);
})->with('unusual names');

test('an event the audit cannot express surfaces', function (): void {
    $trail = $this->createMock(AuditTrail::class);
    $trail->expects(self::never())->method('record');
    $this->expectException(\InvalidArgumentException::class);
    (new SchemaChangeAudit($trail))->denied('Not An Action', new InstallationAccessDenied(1, DatabaseTarget::Local), false);
});

test('a stopped dry run says it was a dry run', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('tableStatuses')->willReturn(new TableCatalog(['host' => self::myisam()]));

    $report = $this->convert($conversion)(self::options([ConversionFlag::Innodb], null, ['hosts']), false, null, false);

    expect([$report->outcome, $report->dryRun])->toBe([ConversionOutcome::SkipTableMissing, true]);
});

test('the step converts without an operator or an audit', function (): void {
    $conversion = $this->conversion();
    $change = new TableChange(true, TableCharset::Utf8mb4, true);
    $conversion->expects(test()->atLeastOnce())->method('statement')->with(DatabaseTarget::Local, 'host', $change)->willReturn('ALTER TABLE `host` x');
    $conversion->expects(self::once())->method('convert')->with(DatabaseTarget::Local, 'host', $change)->willReturn(true);

    $step = new TableConversionStep($conversion);
    $options = self::options([ConversionFlag::Utf8, ConversionFlag::Innodb, ConversionFlag::Dynamic], 'host');

    expect($step->blocker(DatabaseTarget::Local, $options))->toBeNull();
    expect($step(DatabaseTarget::Local, 'host', new TableCatalog(['host' => self::myisam()]), $options, true))->toEqual(new TableOutcome('host', TableResult::Converted, 2, 'ALTER TABLE `host` x', true));
});

test('the step reports what an applied run attempted', function (): void {
    $conversion = $this->conversion();
    $conversion->method('statement')->willReturn('ALTER TABLE `a` x');
    $conversion->expects(self::once())->method('convert')->willReturn(false);
    // Once for the refused statement, once for the unlisted name.
    $conversion->expects(self::exactly(2))->method('recordFailure');
    $step = new TableConversionStep($conversion);
    $catalog = new TableCatalog(['a' => self::myisam()]);
    // Utf8, so an unlisted name has a change to make and reaches the catalog check.
    $options = self::options([ConversionFlag::Utf8]);

    expect($step(DatabaseTarget::Local, 'a', $catalog, $options, true))->toEqual(new TableOutcome('a', TableResult::Failed, 2, 'ALTER TABLE `a` x', true));
    expect($step(DatabaseTarget::Local, 'a', $catalog, $options, false)->attempted)->toBeFalse();
    expect($step(DatabaseTarget::Local, 'gone', $catalog, $options, true))->toEqual(new TableOutcome('gone', TableResult::Failed, null, null, true));
    expect($step(DatabaseTarget::Local, 'gone', $catalog, $options, false))->toEqual(new TableOutcome('gone', TableResult::Failed, null, null, false));
});

test('the step names what stops innodb work', function (): void {
    $conversion = $this->createMock(TableConversion::class);
    $conversion->method('innodbEnabled')->willReturn(true);
    $conversion->method('filePerTable')->willReturn(false);
    $step = new TableConversionStep($conversion);

    expect($step->blocker(DatabaseTarget::Main, self::options([ConversionFlag::Innodb])))->toBe(ConversionOutcome::FilePerTableDisabled);
    expect($step->blocker(DatabaseTarget::Main, self::options([ConversionFlag::Utf8])))->toBeNull();
});
