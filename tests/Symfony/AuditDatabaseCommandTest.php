<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Application\Command\AuditDatabase;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Port\AuditBaselineStore;
use Kadupul\Platform\Application\Port\AuditCatalog;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\Port\InstallationUpgrade;
use Kadupul\Platform\Application\Port\SchemaAudit;
use Kadupul\Platform\Application\ReadModel\AlterResult;
use Kadupul\Platform\Application\ReadModel\AuditOutcome;
use Kadupul\Platform\Application\ReadModel\AuditReport;
use Kadupul\Platform\Application\ReadModel\BaselineOutcome;
use Kadupul\Platform\Application\ReadModel\UpgradeOutput;
use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\AuditMode;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\AuditDatabaseCommand;
use Kadupul\Platform\Infrastructure\Symfony\Console\AuditDatabaseLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

abstract class AuditDatabaseCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    use MaintenanceOperator;

    protected const string SEPARATOR = AuditDatabaseLegacyArguments::SEPARATOR;

    protected const string VERSION_LINE = 'Kadupul Database Audit Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-audit-command-');
        // User 1, admin, holds Console Access (8) and Installation/Upgrades (26).
        $this->db = $this->operatorDatabase(8, 26);
        $this->presentation = new CliPresentation();
    }

    /** @param bool|list<bool> $collector what isRemoteCollector() answers, call by call */
    protected function tester(?SchemaAudit $schema = null, ?AuditBaselineStore $store = null, bool|array $collector = false, ?InstallationUpgrade $upgrade = null): CommandTester
    {
        $maintenance = $this->createStub(DatabaseMaintenance::class);
        $maintenance->method('isRemoteCollector')->willReturn(...(is_array($collector) ? $collector : [$collector]));
        $audit = new AuditDatabase(
            new MaintenanceTarget(new CliConsoleAccess($this->db, $this->db), $maintenance),
            $maintenance,
            $schema ?? $this->schema(),
            $store ?? $this->store(),
            $upgrade ?? $this->createStub(InstallationUpgrade::class),
            $this->recordingAudit(),
        );
        // A year that is not the current one proves the version line reads the clock.
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));

        return new CommandTester(new Command(null, new AuditDatabaseCommand($audit, $version, $this->presentation, new ResultRenderer())));
    }

    /** host lost a default; settings is clean. */
    protected function schema(bool $ok = true, string $version = '1.3.0'): SchemaAudit
    {
        $schema = $this->createStub(SchemaAudit::class);
        $schema->method('codeVersion')->willReturn('1.3.0');
        $schema->method('databaseVersion')->willReturn($version);
        $schema->method('catalog')->willReturn(new AuditCatalog([
            new LiveTable('host', new TableStatus('MyISAM', 'latin1_swedish_ci', 'Dynamic', 1), [['Field' => 'ping', 'Type' => 'int(10) unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '']], []),
            new LiveTable('settings', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 1), [['Field' => 'name', 'Type' => 'varchar(75)', 'Null' => 'NO', 'Key' => 'PRI', 'Default' => '', 'Extra' => '']], []),
        ], PluginSchemaChanges::none()));
        $schema->method('statement')->willReturn('ALTER TABLE `host` MODIFY COLUMN `ping` int(10) unsigned NOT NULL DEFAULT \'400\', ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=latin1');
        $schema->method('alter')->willReturn($ok);

        return $schema;
    }

    protected function store(?string $uncreated = null, bool|\Throwable $export = true): AuditBaselineStore
    {
        $store = $this->createStub(AuditBaselineStore::class);
        $store->method('read')->willReturn(new AuditBaseline([
            new BaselineColumn('host', 1, 'ping', 'int(10) unsigned', 'NO', '', '400', ''),
            new BaselineColumn('settings', 1, 'name', 'varchar(75)', 'NO', 'PRI', '', ''),
        ], []));
        $store->method('reset')->willReturn($uncreated);
        $store->method('replace')->willReturn(true);
        $store->method('import')->willReturn(true);
        $store->method('dumpPath')->willReturn($this->root . '/docs/audit_schema.sql');
        if ($export instanceof \Throwable) {
            $store->method('export')->willThrowException($export);
        } else {
            $store->method('export')->willReturn($export);
        }

        return $store;
    }

    protected static function checking(string $table): string
    {
        return sprintf('Checking Table: %-45s', "'" . $table . "'");
    }

    /** @return list<string> */
    protected function help(): array
    {
        return [self::VERSION_LINE, ...(new AuditDatabaseLegacyArguments())->help()];
    }

    /** @return list<array{string, string, string}> */
    protected function events(): array
    {
        return array_map(static fn(AuditEvent $e): array => [$e->action, $e->targetType . ' ' . $e->targetId, $e->outcome], $this->events);
    }

    /** @return iterable<string, array{string, string}> */
    public static function manualReviewSummaries(): iterable
    {
        yield 'fixable default and missing table' => ['mixed', 'Some errors are fixable using --repair; other differences need manual review.'];
        yield 'unsupported extra only' => ['unbuildable', 'Audit found differences that automatic repair will not apply.'];
        yield 'collation warning only' => ['warnings', 'Audit found differences that automatic repair will not apply.'];
        yield 'missing table only' => ['missing', 'Audit found differences that automatic repair will not apply.'];
    }

    protected function failedBaselineStore(string $failure): AuditBaselineStore
    {
        $store = $this->createMock(AuditBaselineStore::class);
        $store->expects(self::once())->method('read')->willReturnCallback(static function () use ($failure): ?AuditBaseline {
            if ($failure === 'missing') {
                return null;
            }
            if ($failure === 'unparsable') {
                throw new \Kadupul\Platform\Domain\Schema\InvalidAuditSchema(8);
            }

            return new AuditBaseline([
                new BaselineColumn('host', 1, 'ping', 'int(10) unsigned', 'NO', '', '400', ''),
                new BaselineColumn('settings', 1, 'name', 'varchar(75)', 'NO', 'PRI', '', ''),
            ], []);
        });
        if ($failure === 'reload') {
            $store->expects(self::once())->method('reset')->willReturn(null);
        } else {
            $store->expects(self::never())->method('reset');
        }
        if ($failure === 'reload') {
            $store->expects(self::once())->method('replace')->willReturn(false);
        } else {
            $store->expects(self::never())->method('replace');
        }

        return $store;
    }

    /** The audit schema lists host.ping narrower than the server holds it. */
    protected function widenedStore(): AuditBaselineStore
    {
        $store = $this->createStub(AuditBaselineStore::class);
        $store->method('read')->willReturn(new AuditBaseline([
            new BaselineColumn('host', 1, 'ping', 'mediumint(8) unsigned', 'NO', '', '400', ''),
            new BaselineColumn('settings', 1, 'name', 'varchar(75)', 'NO', 'PRI', '', ''),
        ], []));
        $store->method('replace')->willReturn(true);

        return $store;
    }

    /** A database behind the code, whose tables a failed upgrade must leave unread and unaltered. */
    protected function unaltered(): SchemaAudit
    {
        $schema = $this->createMock(SchemaAudit::class);
        $schema->method('codeVersion')->willReturn('1.3.0');
        $schema->method('databaseVersion')->willReturn('1.2.31');
        $schema->expects(self::never())->method('catalog');
        $schema->expects(self::never())->method('alter');

        return $schema;
    }

    protected function failedUpgrade(): InstallationUpgrade
    {
        $upgrade = $this->createStub(InstallationUpgrade::class);
        $upgrade->method('run')->willReturn(new UpgradeOutput("01/02/2031 03:04:05 - UPGRADE WARNING: Kadupul Upgrade Encountered Errors.\n", "PHP Warning: x\n", false));

        return $upgrade;
    }

    /** A primary whose host table a repair would alter, and whose alters the test counts. */
    protected function counted(int $alters): SchemaAudit
    {
        $schema = $this->createMock(SchemaAudit::class);
        $stub = $this->schema();
        $schema->method('codeVersion')->willReturn('1.3.0');
        $schema->method('databaseVersion')->willReturn('1.3.0');
        $schema->method('catalog')->willReturn($stub->catalog(DatabaseTarget::Local));
        $schema->method('statement')->willReturn('ALTER TABLE `host` MODIFY COLUMN `ping` int(10) unsigned NOT NULL DEFAULT \'400\'');
        $schema->expects(self::exactly($alters))->method('alter')->willReturn(true);

        return $schema;
    }

    /**
     * The shim's parser against PHP's own getopt(), given the options
     * audit_database.php:28-42 declared, for every argument list here.
     *
     * @return list<list<string>>
     */
    protected static function argumentLists(): array
    {
        return [['--bogus'], ['--report'], ['--report=x'], ['--report='], ['-vh'], ['-hv'], ['-xv'], ['-V1'], ['--rep'], ['x', '--report'],
            ['--report', 'x', '--repair'], ['--report', '--report'], ['--help', '--report'], ['--report', '--help'], ['--', '--report'],
            ['-', '--report'], ['---report'], ['--version='], ['--help=1'], ['--=x', '--report'], ['-Vh', '--report'], ['--REPORT'],
            ['--alters', '--load', '--create', '--upgrade', '--repair']];
    }
}

pest()->extend(AuditDatabaseCommandFixture::class);

dataset('manual review summaries', AuditDatabaseCommandFixture::manualReviewSummaries(...));

test('legacy report matches the original layout', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();

    expect($tester->execute(['--report' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(implode("\n", [
        'SUCCESS: Loaded the Audit Schema',
        self::SEPARATOR,
        self::checking('host'),
        "ERROR Col: 'ping', Attribute 'Default' invalid. Should be: '400', Is: NULL",
        '',
        'ERRORS: 1, WARNINGS: 0',
        self::SEPARATOR,
        self::checking('settings') . ' - Clean',
        self::SEPARATOR,
        'ERRORS are fixable using the --repair option.  WARNINGS will not be repaired',
        'due to ambiguous use of the column.',
        self::SEPARATOR,
    ]) . "\n");
});

test('legacy report distinguishes fixable errors from manual review', function (string $scenario, string $summary): void {
    // #617: exercise actual domain findings through the locked command harness.
    $store = $this->createMock(AuditBaselineStore::class);
    $type = $scenario === 'warnings' ? 'varchar(20)' : 'int(10)';
    $baseline = [new BaselineColumn(
        'host',
        1,
        'x',
        $type,
        'NO',
        '',
        '0',
        $scenario === 'unbuildable' ? 'unsupported_extra' : '',
        $scenario === 'warnings' ? 'utf8mb4_unicode_ci' : null
    )];
    if ($scenario === 'mixed') {
        $baseline[] = new BaselineColumn('settings', 1, 'name', 'varchar(75)', 'NO', '', '', '');
    }
    $store->method('read')->willReturn(new AuditBaseline($baseline, []));
    $store->method('replace')->willReturn(true);
    $schema = $this->createMock(SchemaAudit::class);
    $schema->method('codeVersion')->willReturn('1.3.0');
    $schema->method('databaseVersion')->willReturn('1.3.0');
    $tables = $scenario === 'missing' ? [] : [new LiveTable('host', new TableStatus('InnoDB', 'utf8mb4_general_ci', 'Dynamic', 0), [
        ['Field' => 'x', 'Type' => $type, 'Null' => 'NO', 'Key' => '', 'Default' => $scenario === 'mixed' ? null : '0',
            'Extra' => '', 'Collation' => $scenario === 'warnings' ? 'utf8mb4_bin' : null],
    ], [])];
    $schema->method('catalog')->willReturn(new AuditCatalog($tables, PluginSchemaChanges::none()));
    $schema->expects(self::never())->method('statement');
    $schema->expects(self::never())->method('alter');
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($schema, $store);
    // The historical report shim exits successfully after displaying differences.
    expect($tester->execute(['--report' => true]))->toBe(0);
    $display = $tester->getDisplay();
    self::assertStringEndsWith(self::SEPARATOR . "\n" . $summary . "\n" . self::SEPARATOR . "\n", $display);
    expect(substr_count($display, $summary))->toBe(1);
    self::assertStringNotContainsString('Audit was clean', $display);
    self::assertStringNotContainsString('Executing Alter', $display);
    if ($scenario === 'warnings') {
        expect($display)->toContain("Attribute 'Collation'");
        expect($display)->toContain('ERRORS: 0, WARNINGS: 1');
    } else {
        expect($display)->toContain('ERRORS: 1, WARNINGS: 0');
    }
    if (in_array($scenario, ['mixed', 'missing'], true)) {
        $missing = $scenario === 'mixed' ? 'settings' : 'host';
        expect($display)->toContain(self::checking($missing) . "\nERROR Table: '" . $missing . "' exists in the audit schema but is missing from the database; it was not recreated\n\nERRORS: 1, WARNINGS: 0\n");
    }
})->with('manual review summaries');

test('legacy audit stops when the canonical baseline cannot be loaded', function (): void {
    foreach (['missing', 'unparsable', 'reload'] as $failure) {
        foreach ([['--report' => true], ['--repair' => true], ['--alters' => true]] as $arguments) {
            $this->presentation->forLegacy(LegacyRequest::Run);
            $tester = $this->tester(null, $this->failedBaselineStore($failure));

            expect($tester->execute($arguments))->toBe(1, $failure . ' baseline should fail the legacy command');
            expect($tester->getDisplay())->toContain('FATAL:');
            $expected = match ($failure) {
                'missing' => 'FATAL: Failed to find Audit Schema',
                'unparsable' => 'FATAL: Failed Load the Audit Schema',
                'reload' => 'FATAL: Failed Load the Audit Schema',
            };
            expect($tester->getDisplay())->toContain($expected);
            self::assertStringNotContainsString('Checking Table:', $tester->getDisplay());
            self::assertStringNotContainsString('Audit was clean', $tester->getDisplay());
        }
    }
});

test('baseline failures have human and json contracts', function (): void {
    foreach (['missing' => 'file_missing', 'unparsable' => 'unparsable', 'reload' => 'load_failed'] as $failure => $baseline) {
        foreach (['--report', '--repair', '--alters'] as $action) {
            foreach ([false, true] as $json) {
                $tester = $this->tester(null, $this->failedBaselineStore($failure));
                $arguments = [$action => true, '--force' => true];
                if ($json) {
                    $arguments['--json'] = true;
                }
                expect($tester->execute($arguments))->toBe(1);
                if ($json) {
                    $result = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
                    expect([$result['status'], $result['baseline'], $result['tables'], $result['alters']])->toBe(['failed', $baseline, [], []]);
                } else {
                    expect($tester->getDisplay())->toContain('Audit stopped because the canonical schema could not be loaded');
                }
            }
        }
    }
    $tester = $this->tester();
    expect($tester->execute(['--report' => true]))->toBe(0);
    expect($tester->getDisplay())->toContain('Audited 2 tables');
});

test('create failure retains its mode specific output', function (): void {
    $expected = [
        'missing' => ['FATAL: Failed to find Audit Schema', 'docs/audit_schema.sql was not found'],
        'unparsable' => ["FATAL: Failed Load the Audit Schema\nERROR: docs/audit_schema.sql line 8 does not parse", 'docs/audit_schema.sql line 8 does not parse'],
        'reload' => ["FATAL: Failed Load the Audit Schema\nERROR: ", 'The audit tables could not be loaded'],
    ];
    foreach ($expected as $failure => [$legacy, $human]) {
        $this->presentation->forLegacy(LegacyRequest::Run);
        $tester = $this->tester(null, $this->failedBaselineStore($failure));
        expect($tester->execute(['--create' => true]))->toBe(1);
        expect($tester->getDisplay())->toBe($legacy . "\n");
        $this->presentation = new CliPresentation();
        $tester = $this->tester(null, $this->failedBaselineStore($failure));
        expect($tester->execute(['--create' => true, '--force' => true]))->toBe(1);
        expect($tester->getDisplay())->toContain($human);
        self::assertStringNotContainsString('Audit stopped', $tester->getDisplay());
    }
});

test('failed load retains its import failure summary', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->method('reset')->willReturn(null);
    $store->method('import')->willReturn(false);
    $store->method('dumpPath')->willReturn($this->root . '/docs/audit_schema.sql');
    $store->expects(self::never())->method('export');
    $store->expects(self::never())->method('read');
    $tester = $this->tester(null, $store);
    expect($tester->execute(['--load' => true, '--force' => true]))->toBe(1);
    expect($tester->getDisplay())->toContain('Importing 2 tables into the audit tables failed');
    self::assertStringNotContainsString('canonical schema', $tester->getDisplay());
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(null, $store);
    expect($tester->execute(['--load' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe(implode("\n", ['Importing Table: host - Done', 'Importing Table: settings - Done', '', 'Exporting Table Audit Table Creation Logic to ' . $this->root . '/docs/audit_schema.sql', 'Finished Creating Audit Schema with ERROR', '']) . "\n");
});

test('legacy repair prints a failure with the original text', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->schema(false));

    expect($tester->execute(['--repair' => true, '--alters' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe(implode("\n", [
        '-- SUCCESS: Loaded the Audit Schema',
        sprintf('-- Scanning Table: %-45s', "'host'") . ' - Completed',
        sprintf('-- Scanning Table: %-45s', "'settings'") . ' - Completed',
        self::SEPARATOR,
        'Executing Alter for Table : host - Failed',
        'ALTER TABLE `host`',
        "   MODIFY COLUMN `ping` int(10) unsigned NOT NULL DEFAULT '400',",
        '   ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=latin1;',
        self::SEPARATOR,
        'Repair Completed!  0 Alters succeeded and 1 failed!',
    ]) . "\n");
    // The reset, the two reloaded audit tables, then the one alter.
    expect($this->events())->toBe([
        ['database.audit', 'database-maintenance local:audit-schema-reset', 'succeeded'],
        ['database.audit', 'database-table local:table_columns', 'succeeded'],
        ['database.audit', 'database-table local:table_indexes', 'succeeded'],
        ['database.audit', 'database-table local:host', 'failed'],
    ]);
});

test('legacy repair that succeeds says so', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();

    expect($tester->execute(['--repair' => true]))->toBe(0);
    self::assertStringEndsWith("\n" . self::SEPARATOR . "\nExecuting Alter for Table : host - Success\n" . self::SEPARATOR . "\nRepair Completed!  All 1 Alters succeeded!\n", $tester->getDisplay());
});

test('missing tables stay manual findings without invented failed alters', function (): void {
    foreach ([['--repair' => true], ['--alters' => true]] as $flags) {
        $schema = $this->createMock(SchemaAudit::class);
        $schema->method('codeVersion')->willReturn('1.3.0');
        $schema->method('databaseVersion')->willReturn('1.3.0');
        $schema->method('catalog')->willReturn(new AuditCatalog([], PluginSchemaChanges::none()));
        $schema->expects(self::never())->method('statement');
        $schema->expects(self::never())->method('alter');
        $this->presentation->forLegacy(LegacyRequest::Run);
        $tester = $this->tester($schema);
        expect($tester->execute($flags))->toBe(isset($flags['--repair']) ? 1 : 0);
        $prefix = isset($flags['--alters']) ? '-- ' : '';
        expect(substr_count($tester->getDisplay(), $prefix . 'ERROR: Baseline table is missing; repair did not recreate it.'))->toBe(2);
        expect($tester->getDisplay())->toContain($prefix . 'Repair Completed!  No changes performed.');
        expect($tester->getDisplay())->toContain($prefix . '2 baseline tables are missing and require manual repair.');
        self::assertStringNotContainsString('Alters succeeded and', $tester->getDisplay());
    }
});

test('legacy repair leaves a widened column and says so', function (): void {
    $schema = $this->createMock(SchemaAudit::class);
    $schema->method('codeVersion')->willReturn('1.3.0');
    $schema->method('databaseVersion')->willReturn('1.3.0');
    $schema->method('catalog')->willReturn($this->schema()->catalog(DatabaseTarget::Local));
    $schema->expects(self::never())->method('alter');
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($schema, $this->widenedStore());

    expect($tester->execute(['--repair' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(implode("\n", [
        'SUCCESS: Loaded the Audit Schema',
        sprintf('Scanning Table: %-45s', "'host'") . ' - Completed',
        "WARNING Col: 'ping', widened locally.  Audit schema: 'mediumint(8) unsigned', Is: 'int(10) unsigned'.  Not narrowed.",
        sprintf('Scanning Table: %-45s', "'settings'") . ' - Completed',
        self::SEPARATOR,
        'Repair Completed!  No changes performed.',
    ]) . "\n");
});

test('json lists a widened column', function (): void {
    $tester = $this->tester(null, $this->widenedStore());

    expect($tester->execute(['--report' => true, '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect([$json['tables'][0]['widened'], $json['tables'][0]['errors'], $json['tables'][0]['warnings']])->toBe([[['column' => 'ping', 'type' => 'int(10) unsigned', 'baseline' => 'mediumint(8) unsigned']], 0, 1]);
    expect($json['tables'][1]['widened'])->toBe([]);
});

test('legacy alters proposes without running', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();

    expect($tester->execute(['--alters' => true]))->toBe(0);
    expect($tester->getDisplay())->toContain(self::SEPARATOR . "\n-- Proposed Alter for Table : host\n\nALTER TABLE `host`\n");
    self::assertStringEndsWith("\n" . self::SEPARATOR . "\n-- Repair Completed!  No changes performed.\n", $tester->getDisplay());
});

/**
 * The shim refuses --dry-run before AuditDatabase runs, so a Repair with an
 * unsent (Planned) alter cannot happen today. This pins the defensive guard
 * that stops it anyway: without it, "Repair Completed!" below would describe
 * a table the loop above only proposed, exactly as ConvertTablesLegacyArguments
 * already refuses for convert-tables.
 */
test('legacy repair refuses a planned alter as a dry run leak', function (): void {
    $report = new AuditReport(
        AuditOutcome::Completed,
        AuditMode::Repair,
        false,
        baseline: BaselineOutcome::Loaded,
        alters: [['table' => 'host', 'legacy' => 'ALTER TABLE `host`', 'result' => AlterResult::Planned, 'statement' => null]],
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('A cli/ shim cannot ask for a dry run.');

    (new AuditDatabaseLegacyArguments())->report($report, false, '');
});

test('legacy create failure ends without a newline', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(null, $this->store('table_columns'));

    expect($tester->execute(['--create' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("Failed to create 'table_columns'");
});

test('legacy load lists the import and the export', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();

    expect($tester->execute(['--load' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(implode("\n", [
        'Importing Table: host - Done',
        'Importing Table: settings - Done',
        '',
        'Exporting Table Audit Table Creation Logic to ' . $this->root . '/docs/audit_schema.sql',
        'Finished Creating Audit Schema',
        '',
    ]) . "\n");
});

test('legacy collector is refused even for help', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Help);

    $tester = $this->tester(null, null, true);

    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe("FATAL: This utility is designed for the main Data Collector only\n");
});

test('the use case refusal of a collector prints the same message', function (): void {
    // The command's own check sees a primary; the use case then sees a
    // collector, as it would if the configuration changed between them.
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(null, null, [false, true]);

    expect($tester->execute(['--repair' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("FATAL: This utility is designed for the main Data Collector only\n");
    expect($this->events())->toBe([['database.audit', 'database local', 'denied']]);
});

test('json collector refusal', function (): void {
    $tester = $this->tester(null, null, true);

    expect($tester->execute(['--report' => true, '--json' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe('{"status":"failed","error":"main data collector only"}' . "\n");
});

test('legacy usage and no mode match the original', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Usage);
    $usage = $this->tester();
    expect($usage->execute([]))->toBe(1);
    expect($usage->getDisplay())->toBe(implode("\n", $this->help()) . "\n");

    $this->presentation = new CliPresentation();
    $this->presentation->forLegacy(LegacyRequest::Run);
    $none = $this->tester();
    expect($none->execute(['--upgrade' => true], ['capture_stderr_separately' => true]))->toBe(0);
    expect($none->getDisplay())->toBe(implode("\n", $this->help()) . "\n");
    expect($none->getErrorOutput())->toContain('DEPRECATION:');
});

test('legacy upgrade deprecation honors the cron quiet setting', function (): void {
    $previous = getenv('KADUPUL_CLI_QUIET_DEPRECATION');
    try {
        putenv('KADUPUL_CLI_QUIET_DEPRECATION=1');
        $this->presentation->forLegacy(LegacyRequest::Run);
        $tester = $this->tester();

        expect($tester->execute(['--upgrade' => true, '--report' => true], ['capture_stderr_separately' => true]))->toBe(0);
        expect($tester->getErrorOutput())->toBe('');
    } finally {
        putenv($previous === false ? 'KADUPUL_CLI_QUIET_DEPRECATION' : 'KADUPUL_CLI_QUIET_DEPRECATION=' . $previous);
    }
});

test('legacy help names the separate upgrade command', function (): void {
    self::assertContains(
        '    --upgrade - Deprecated; run php cli/upgrade_database.php separately',
        (new AuditDatabaseLegacyArguments())->help()
    );
});

test('legacy upgrade deprecation explains the separate command once without cron quiet', function (): void {
    $previous = getenv('KADUPUL_CLI_QUIET_DEPRECATION');
    try {
        putenv('KADUPUL_CLI_QUIET_DEPRECATION=0');
        $this->presentation->forLegacy(LegacyRequest::Run);
        $tester = $this->tester();

        expect($tester->execute(['--upgrade' => true], ['capture_stderr_separately' => true]))->toBe(0);
        expect(substr_count($tester->getErrorOutput(), 'DEPRECATION: --upgrade in the audit command is retained for compatibility. Run php cli/upgrade_database.php separately before auditing.'))->toBe(1);
        expect($tester->getDisplay())->toContain('    --upgrade - Deprecated; run php cli/upgrade_database.php separately');
    } finally {
        putenv($previous === false ? 'KADUPUL_CLI_QUIET_DEPRECATION' : 'KADUPUL_CLI_QUIET_DEPRECATION=' . $previous);
    }
});

test('legacy missing baseline fails without clean or repair success', function (): void {
    foreach (['--report', '--repair', '--create'] as $mode) {
        $this->presentation->forLegacy(LegacyRequest::Run);
        $store = $this->createMock(AuditBaselineStore::class);
        $store->method('read')->willReturn(null);
        $store->expects(self::never())->method('reset');
        $store->expects(self::never())->method('replace');
        $schema = $this->schema();
        $tester = $this->tester($schema, $store);
        expect($tester->execute([$mode => true]))->toBe(1);
        expect($tester->getDisplay())->toBe("FATAL: Failed to find Audit Schema\n");
    }
});

test('legacy version', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Version);

    expect(($tester = $this->tester())->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::VERSION_LINE . "\n");
});

test('legacy upgrade required exits one', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->schema(true, '1.2.31'));

    expect($tester->execute(['--report' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("WARNING: Kadupul must be upgraded first.  Run php cli/upgrade_database.php before auditing\n");
});

test('legacy upgrade output comes first and its errors go to stderr', function (): void {
    $upgrade = $this->createStub(InstallationUpgrade::class);
    $upgrade->method('run')->willReturn(new UpgradeOutput("01/02/2031 03:04:05 - UPGRADE NOTE: Upgrading Kadupul, this will take a few minutes.\n", "PHP Warning: x\n", true));
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->schema(true, '1.2.31'), null, false, $upgrade);

    expect($tester->execute(['--upgrade' => true, '--create' => true], ['capture_stderr_separately' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("01/02/2031 03:04:05 - UPGRADE NOTE: Upgrading Kadupul, this will take a few minutes.\nSUCCESS: Loaded the Audit Schema\n");
    expect($tester->getErrorOutput())->toBe("DEPRECATION: --upgrade in the audit command is retained for compatibility. Run php cli/upgrade_database.php separately before auditing.\nPHP Warning: x\n");
    expect($this->events()[0])->toBe(['database.audit', 'database-maintenance local:upgrade', 'succeeded']);
});

test('streamed upgrade output is delivered once and json stays parseable', function (): void {
    foreach (['legacy', 'human', 'json', 'json-single'] as $mode) {
        $this->presentation = new CliPresentation();
        if ($mode === 'legacy') {
            $this->presentation->forLegacy(LegacyRequest::Run);
        }
        $upgrade = $this->createMock(InstallationUpgrade::class);
        $upgrade->expects(self::once())->method('run')->willReturnCallback(
            static function (?\Closure $progress): UpgradeOutput {
                expect($progress)->toBeInstanceOf(\Closure::class);
                $progress(Process::OUT, "upgrade progress\n");
                $progress(Process::ERR, "upgrade diagnostic\n");
                return new UpgradeOutput("upgrade progress\n", "upgrade diagnostic\n", true, true);
            }
        );
        $tester = $this->tester($this->schema(true, '1.2.31'), null, false, $upgrade);
        $input = ['--upgrade' => true, '--create' => true];
        if (str_starts_with($mode, 'json')) {
            $input['--json'] = true;
        }
        $quiet = getenv('KADUPUL_CLI_QUIET_DEPRECATION');
        try {
            if ($mode === 'json-single') {
                putenv('KADUPUL_CLI_QUIET_DEPRECATION=1');
            }
            expect($tester->execute($input, ['capture_stderr_separately' => $mode !== 'json-single']))->toBe(0);
        } finally {
            putenv($quiet === false ? 'KADUPUL_CLI_QUIET_DEPRECATION' : 'KADUPUL_CLI_QUIET_DEPRECATION=' . $quiet);
        }
        $display = $tester->getDisplay();
        if ($mode === 'json-single') {
            expect(json_decode($display, true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('ok');
            self::assertStringNotContainsString('upgrade progress', $display);
            self::assertStringNotContainsString('upgrade diagnostic', $display);
            continue;
        }
        $errors = $tester->getErrorOutput();
        expect(substr_count($errors, "upgrade diagnostic\n"))->toBe(1);
        if ($mode === 'json') {
            expect(json_decode($display, true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('ok');
            self::assertStringNotContainsString('upgrade progress', $display);
            expect(substr_count($errors, "upgrade progress\n"))->toBe(1);
        } else {
            expect(substr_count($display, "upgrade progress\n"))->toBe(1);
            self::assertStringNotContainsString('upgrade diagnostic', $display);
        }
    }
});

test('legacy failed upgrade says so and sends no alter', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->unaltered(), null, false, $this->failedUpgrade());

    expect($tester->execute(['--upgrade' => true, '--repair' => true], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("01/02/2031 03:04:05 - UPGRADE WARNING: Kadupul Upgrade Encountered Errors.\nFATAL: Kadupul Upgrade Failed.  The audit was not run.\n");
    expect($tester->getErrorOutput())->toBe("DEPRECATION: --upgrade in the audit command is retained for compatibility. Run php cli/upgrade_database.php separately before auditing.\nPHP Warning: x\n");
    expect($this->events())->toBe([['database.audit', 'database-maintenance local:upgrade', 'failed']]);
});

test('json failed upgrade is a failure and sends no alter', function (): void {
    $tester = $this->tester($this->unaltered(), null, false, $this->failedUpgrade());

    expect($tester->execute(['--upgrade' => true, '--repair' => true, '--force' => true, '--json' => true], ['capture_stderr_separately' => true]))->toBe(1);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect($json)->toBe(['status' => 'failed', 'database' => 'local', 'dry_run' => false, 'mode' => 'repair', 'upgrade' => 'failed', 'error' => 'upgrade failed']);
    expect($tester->getErrorOutput())->toContain('DEPRECATION:');
});

test('human failed upgrade goes to stderr', function (): void {
    $tester = $this->tester($this->unaltered(), null, false, $this->failedUpgrade());

    expect($tester->execute(['--upgrade' => true, '--repair' => true, '--force' => true], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getErrorOutput())->toContain('The upgrade failed, so the audit did not run.');
});

test('json successful upgrade still runs the repair', function (): void {
    $upgrade = $this->createStub(InstallationUpgrade::class);
    $upgrade->method('run')->willReturn(new UpgradeOutput('', '', true));
    $tester = $this->tester($this->schema(true, '1.2.31'), null, false, $upgrade);

    expect($tester->execute(['--upgrade' => true, '--repair' => true, '--force' => true, '--json' => true], ['capture_stderr_separately' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect([$json['status'], $json['upgrade'], $json['alters'][0]['result']])->toBe(['ok', 'upgraded', 'altered']);
    expect($tester->getErrorOutput())->toBe("DEPRECATION: --upgrade in the audit command is retained for compatibility. Run php cli/upgrade_database.php separately before auditing.\n");
});

test('json reports alters and exits one on a failure', function (): void {
    $tester = $this->tester($this->schema(false));

    expect($tester->execute(['--repair' => true, '--force' => true, '--json' => true]))->toBe(1);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect(array_keys($json))->toBe(['status', 'database', 'dry_run', 'mode', 'upgrade', 'baseline', 'tables', 'alters', 'imported', 'exported']);
    expect([$json['status'], $json['database'], $json['dry_run'], $json['mode'], $json['baseline'], $json['upgrade']])->toBe(['partial', 'local', false, 'repair', 'loaded', 'none']);
    expect($json['alters'])->toBe([['table' => 'host', 'result' => 'failed', 'statement' => 'ALTER TABLE `host` MODIFY COLUMN `ping` int(10) unsigned NOT NULL DEFAULT \'400\', ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=latin1']]);
});

test('json dry run plans the upgrade and the alters and records nothing', function (): void {
    $upgrade = $this->createMock(InstallationUpgrade::class);
    $upgrade->expects(self::never())->method('run');
    $tester = $this->tester($this->schema(true, '1.2.31'), null, false, $upgrade);

    expect($tester->execute(['--repair' => true, '--upgrade' => true, '--dry-run' => true, '--json' => true], ['capture_stderr_separately' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect([$json['status'], $json['dry_run'], $json['upgrade'], $json['baseline'], $json['alters'][0]['result']])->toBe(['ok', true, 'planned', 'planned', 'planned']);
    expect($tester->getErrorOutput())->toContain('DEPRECATION:');
    expect($this->events)->toBe([]);
});

test('human report lists the tables with problems', function (): void {
    $tester = $this->tester();

    expect($tester->execute(['--report' => true]))->toBe(0);
    $display = $tester->getDisplay();
    self::assertMatchesRegularExpression('/host\s+1\s+0/', $display);
    expect($display)->toContain('Audited 2 tables, 1 with problems.');
});

test('human repair failure warns and exits one', function (): void {
    $tester = $this->tester($this->schema(false));

    expect($tester->execute(['--repair' => true, '--force' => true]))->toBe(1);
    expect($tester->getDisplay())->toContain('Audited 2 tables, 1 with problems; 1 failed.');
});

test('repair under bin console only plans without force', function (): void {
    $tester = $this->tester($this->counted(0));

    expect($tester->execute(['--repair' => true, '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
    expect([$json['status'], $json['dry_run'], $json['baseline'], $json['alters'][0]['result']])->toBe(['ok', true, 'planned', 'planned']);
    expect($this->events)->toBe([]);

    $this->presentation = new CliPresentation();
    $quiet = $this->tester($this->counted(0));
    expect($quiet->execute(['--repair' => true], ['interactive' => false]))->toBe(0);
    expect($quiet->getDisplay())->toContain('host: planned');
    expect(preg_replace('/\s+/', ' ', $quiet->getDisplay()))->toContain('Nothing was changed. Add --force to repair without this question.');
    self::assertStringNotContainsString('Run these statements now?', $quiet->getDisplay());
});

test('repair under bin console asks and defaults to no', function (): void {
    foreach ([[['no'], 0], [[''], 0], [['yes'], 1]] as [$answers, $alters]) {
        $this->events = [];
        $tester = $this->tester($this->counted($alters));
        $tester->setInputs($answers);

        expect($tester->execute(['--repair' => true]))->toBe(0);
        $display = $tester->getDisplay();
        expect($display)->toContain('host: planned');
        expect($display)->toContain('Run these statements now? (yes/no) [no]');
        expect(str_contains($display, 'host: altered'))->toBe($alters === 1);
        expect(array_values(array_filter(
            array_map(static fn(AuditEvent $e): string => $e->targetType . ' ' . $e->targetId, $this->events),
            static fn(string $target): bool => str_ends_with($target, ':host'),
        )))->toBe($alters === 1 ? ['database-table local:host'] : []);
    }
});

test('force repairs without asking', function (): void {
    $tester = $this->tester($this->counted(1));

    expect($tester->execute(['--repair' => true, '--force' => true]))->toBe(0);
    expect($tester->getDisplay())->toContain('host: altered');
    self::assertStringNotContainsString('Run these statements now?', $tester->getDisplay());
});

test('interactive upgrade precedes the confirmed repair plan', function (): void {
    foreach ([false, true] as $oldDrift) {
        $upgraded = false;
        $schema = $this->createMock(SchemaAudit::class);
        $schema->method('codeVersion')->willReturn('1.3.0');
        // Capture mutable upgrade state rather than a snapshot.
        $schema->method('databaseVersion')->willReturnCallback(static function () use (&$upgraded): string {
            return $upgraded ? '1.3.0' : '1.2.31';
        });
        $schema->method('catalog')->willReturnCallback(static function () use (&$upgraded, $oldDrift): AuditCatalog {
            return new AuditCatalog([
                new LiveTable('host', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), [
                    ['Field' => 'ping', 'Type' => $upgraded ? 'smallint(5) unsigned' : 'int(10) unsigned',
                        'Null' => 'NO', 'Key' => '', 'Default' => $oldDrift || $upgraded ? null : '400', 'Extra' => ''],
                ], []),
                new LiveTable('settings', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), [
                    ['Field' => 'name', 'Type' => 'varchar(75)', 'Null' => 'NO', 'Key' => '', 'Default' => '', 'Extra' => ''],
                ], []),
            ], PluginSchemaChanges::none());
        });
        $schema->method('statement')->willReturnCallback(static function () use (&$upgraded): string {
            return $upgraded ? 'ALTER TABLE host POST_UPGRADE_PLAN' : 'ALTER TABLE host STALE_PLAN';
        });
        $schema->expects(self::once())->method('alter')->willReturnCallback(static function ($target, $alter, LiveTable $read) use (&$upgraded): bool {
            expect($upgraded)->toBeTrue();
            expect($read->columns[0]['Type'])->toBe('smallint(5) unsigned');
            return true;
        });
        $upgrade = $this->createMock(InstallationUpgrade::class);
        $upgrade->expects(self::once())->method('run')->willReturnCallback(static function () use (&$upgraded): UpgradeOutput {
            $upgraded = true;
            return new UpgradeOutput("upgrade complete\n", '', true);
        });
        $tester = $this->tester($schema, null, false, $upgrade);
        $tester->setInputs(['yes', 'yes']);

        expect($tester->execute(['--repair' => true, '--upgrade' => true]))->toBe(0);
        expect($tester->getDisplay())->toContain('Upgrade the database before preparing the repair plan?');
        expect($tester->getDisplay())->toContain('POST_UPGRADE_PLAN');
        self::assertStringNotContainsString('STALE_PLAN', $tester->getDisplay());
        expect($tester->getDisplay())->toContain('host: altered');
    }
});

test('interactive upgrade refusal and unconfirmed outcomes do not repair', function (): void {
    foreach (['declined', 'failed', 'unconfirmed'] as $outcome) {
        $schema = $this->createMock(SchemaAudit::class);
        $schema->method('codeVersion')->willReturn('1.3.0');
        $schema->method('databaseVersion')->willReturn('1.2.31');
        $schema->method('catalog')->willReturn($this->schema()->catalog(DatabaseTarget::Local));
        $schema->method('statement')->willReturn('ALTER TABLE host UNCONFIRMED_PLAN');
        $schema->expects(self::never())->method('alter');
        $upgrade = $this->createMock(InstallationUpgrade::class);
        $upgrade->expects($outcome === 'declined' ? self::never() : self::once())->method('run')
            ->willReturn(new UpgradeOutput("upgrade output\n", "upgrade diagnostic\n", $outcome !== 'failed'));
        $tester = $this->tester($schema, null, false, $upgrade);
        $tester->setInputs([$outcome === 'declined' ? 'no' : 'yes', 'yes']);

        expect($tester->execute(['--repair' => true, '--upgrade' => true], ['capture_stderr_separately' => true]))->toBe($outcome === 'declined' ? 0 : 1);
        self::assertStringNotContainsString('UNCONFIRMED_PLAN', $tester->getDisplay());
        self::assertStringNotContainsString('Run these statements now?', $tester->getDisplay());
        if ($outcome !== 'declined') {
            expect($tester->getDisplay())->toContain('upgrade output');
            expect($tester->getErrorOutput())->toContain('upgrade diagnostic');
        }
    }
});

test('human upgrade required goes to stderr', function (): void {
    $tester = $this->tester($this->schema(true, '1.2.31'));

    expect($tester->execute(['--report' => true], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getErrorOutput())->toContain('The database is behind the code; run php cli/upgrade_database.php');
    expect($tester->getErrorOutput())->toContain('first.');
});

test('no mode under bin console exits two', function (): void {
    $tester = $this->tester();

    expect($tester->execute(['--json' => true]))->toBe(2);
    expect($tester->getDisplay())->toBe('{"status":"invalid","error":"no mode selected"}' . "\n");
});

test('an empty operator is refused before anything', function (): void {
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects(self::never())->method('read');
    $this->presentation->forLegacy(LegacyRequest::Run);

    $tester = $this->tester(null, $store);

    expect($tester->execute(['--report' => true, '--as' => '']))->toBe(2);
    expect($tester->getDisplay())->toBe("ERROR: Invalid Parameter --as=\n");
});

test('an operator without realm 26 is denied before anything', function (): void {
    // Settings/Utilities (15) is not enough once anyone holds realm 26: the
    // audit can run the upgrade. With nobody holding it, CliConsoleAccess
    // lets realm 15 in, as the web installer does.
    $this->db = $this->operatorDatabase(8, 15);
    $this->db->insert('user_auth_realm', ['user_id' => 2, 'realm_id' => 26]);
    $store = $this->createMock(AuditBaselineStore::class);
    $store->expects(self::never())->method('read');
    $store->expects(self::never())->method('reset');
    $this->presentation->forLegacy(LegacyRequest::Run);

    $tester = $this->tester(null, $store);

    expect($tester->execute(['--repair' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
    expect($this->events())->toBe([['database.audit', 'database local', 'denied']]);
});

test('a failed export ends with the original error line', function (): void {
    // DbalAuditBaselineStore returns false for a failed, timed-out or unwritable dump.
    $this->presentation->forLegacy(LegacyRequest::Run);
    $legacy = $this->tester(null, $this->store(null, false));
    expect($legacy->execute(['--load' => true]))->toBe(1);
    self::assertStringEndsWith("\nFinished Creating Audit Schema with ERROR\n\n", $legacy->getDisplay());

    $this->presentation = new CliPresentation();
    $json = $this->tester(null, $this->store(null, false));
    expect($json->execute(['--load' => true, '--json' => true]))->toBe(1);
    expect(array_values(array_intersect_key(json_decode($json->getDisplay(), true, 8, JSON_THROW_ON_ERROR), ['status' => 0, 'exported' => 0])))->toBe(['partial', false]);
    expect($this->events()[array_key_last($this->events)])->toBe(['database.audit', 'database-maintenance local:audit-schema-export', 'failed']);

    $this->presentation = new CliPresentation();
    $human = $this->tester(null, $this->store(null, false));
    expect($human->execute(['--load' => true]))->toBe(1);
    expect(preg_replace('/\s+/', ' ', $human->getDisplay()))->toContain('Imported 2 tables, but exporting the audit schema to');
    self::assertStringNotContainsString('exported them to', $human->getDisplay());
});

test('an error fails the run without its text', function (): void {
    $error = new ProcessTimedOutException(new Process(['mariadb-dump', '--host=db.internal', 'cacti']), ProcessTimedOutException::TYPE_GENERAL);
    foreach ([[LegacyRequest::Run, [], "ERROR: Database audit failed\n"], [null, ['--json' => true], '{"status":"failed","error":"Database audit failed"}' . "\n"]] as [$legacy, $flags, $expected]) {
        $this->presentation = new CliPresentation();
        if ($legacy !== null) {
            $this->presentation->forLegacy($legacy);
        }
        $tester = $this->tester(null, $this->store(null, $error));

        expect($tester->execute(['--load' => true] + $flags))->toBe(1);
        expect($tester->getDisplay())->toBe($expected);
    }
});

test('human create and load say what happened to the audit tables', function (): void {
    foreach ([
        [['--create' => true], 'Reloaded the audit tables from docs/audit_schema.sql.'],
        [['--create' => true, '--dry-run' => true], 'Read docs/audit_schema.sql; the audit tables were not reloaded.'],
        // SymfonyStyle wraps the temporary path, so only the start is compared.
        [['--load' => true], 'Imported 2 tables and exported them to /'],
    ] as [$flags, $expected]) {
        $tester = $this->tester();
        expect($tester->execute($flags))->toBe(0);
        expect(preg_replace('/\s+/', ' ', $tester->getDisplay()))->toContain($expected);
        self::assertStringNotContainsString('Audited', $tester->getDisplay());
    }
    $failed = $this->tester(null, $this->store('table_columns'));
    expect($failed->execute(['--create' => true]))->toBe(1);
    expect(preg_replace('/\s+/', ' ', $failed->getDisplay()))->toContain('Could not create the table_columns table; 1 failed.');
});

test('the parser matches getopt', function (): void {
    $probe = 'echo json_encode(getopt("VvHh", ["create", "load", "report", "upgrade", "repair", "alters", "version", "help"]), JSON_FORCE_OBJECT);';
    foreach (self::argumentLists() as $argv) {
        $process = new Process([PHP_BINARY, '-r', $probe, '--', ...$argv]);
        $process->mustRun();
        $options = json_decode($process->getOutput(), true, 4, JSON_THROW_ON_ERROR);
        // What the script's foreach did with them: the first version or help exits.
        $special = null;
        $modes = [];
        foreach (array_keys($options) as $option) {
            if (in_array($option, ['version', 'V', 'v', 'help', 'H', 'h'], true)) {
                $special = in_array($option, ['version', 'V', 'v'], true) ? LegacyRequest::Version : LegacyRequest::Help;
                break;
            }
            $modes['--' . $option] = true;
        }
        expect((new AuditDatabaseLegacyArguments())->translate($argv))->toBe($special === null ? [$modes, null] : [[], $special], implode(' ', $argv));
    }
    expect((new AuditDatabaseLegacyArguments())->translate([]))->toBe([[], LegacyRequest::Usage]);
    expect((new AuditDatabaseLegacyArguments())->translate(['--report', '--as=ops']))->toBe([['--report' => true, '--as' => 'ops'], null]);
    // Only --as=NAME carries a name, as in the other shims, so a following
    // option is never taken as the operator.
    foreach ([['--as', '--report'], ['--report', '--as', 'ops'], ['--as']] as $argv) {
        try {
            (new AuditDatabaseLegacyArguments())->translate($argv);
            self::fail('Accepted ' . implode(' ', $argv));
        } catch (InvalidLegacyArgument $error) {
            expect($error->argument)->toBe('--as');
        }
    }
});

test('help lists no hidden shim options', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'help', 'kadupul:database:audit'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1']);
    $process->mustRun();
    $help = $process->getOutput();
    foreach (['--report', '--repair', '--force', '--alters', '--upgrade', '--create', '--load', '--dry-run', '--as=AS', '--json'] as $expected) {
        expect($help)->toContain($expected);
    }
    self::assertStringNotContainsString('legacy', $help);
});
