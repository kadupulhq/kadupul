<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Command\WidenIdColumns;
use Kadupul\Platform\Application\Port\ColumnCatalog;
use Kadupul\Platform\Application\Port\ColumnWidening;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\ReadModel\WideningEvent;
use Kadupul\Platform\Application\ReadModel\WideningReport;
use Kadupul\Platform\Domain\Schema\ColumnDefinition;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Platform\Infrastructure\Symfony\Console\WidenIdColumnsCommand;
use Kadupul\Platform\Infrastructure\Symfony\Console\WidenIdColumnsLegacyArguments;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

abstract class WidenIdColumnsCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    use MaintenanceOperator;

    protected const string HEADER = "NOTE: Fixing MediumInt Columns for Local Database\n";

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-widen-command-');
        // User 1, admin, holds Console Access (8) and Installation/Upgrades (26).
        $this->db = $this->operatorDatabase(8, 26);
        $this->presentation = new CliPresentation();
    }

    /** The fresh schema plus table a, whose graph_id is still mediumint. */
    protected function tester(bool $ok = true, ?\Throwable $failure = null): CommandTester
    {
        $schema = WidenIdColumnsFixture::freshSchema();
        $schema['a'] = [new ColumnDefinition('graph_id', 'mediumint(8) unsigned', false, '0', '')];
        $widening = $this->createStub(ColumnWidening::class);
        if ($failure === null) {
            $widening->method('catalog')->willReturn(new ColumnCatalog($schema));
        } else {
            $widening->method('catalog')->willThrowException($failure);
        }
        $widening->method('statement')->willReturnCallback(static fn(DatabaseTarget $target, string $table): string => 'ALTER TABLE `' . $table . '` x');
        $widening->method('widen')->willReturn($ok);
        $maintenance = $this->createStub(DatabaseMaintenance::class);
        $widen = new WidenIdColumns(new MaintenanceTarget(new CliConsoleAccess($this->db, $this->db), $maintenance), $widening, $this->recordingAudit());
        // A year that is not the current one proves the version line reads the clock.
        $command = new WidenIdColumnsCommand($widen, new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00')), $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Fix Database Range Issue, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }
}

pest()->extend(WidenIdColumnsCommandFixture::class);

test('legacy output matches the original', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::HEADER . "NOTE: Column widths adjusted on 1 Tables!\n");
});

test('legacy debug lines follow the original order', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(false);
    // fix_mediumint.php exited 0 whatever its statements did.
    expect($tester->execute(['--debug' => true]))->toBe(0);
    $display = $tester->getDisplay();
    self::assertStringStartsWith(self::HEADER
        . "DEBUG: Column data_template_data_id in Table data_input_data already converted.\n"
        . "DEBUG: Column id in Table data_template_data already converted.\n", $display);
    self::assertStringEndsWith("DEBUG: Updating Table a.\nNOTE: Column widths adjusted on 1 Tables!\n", $display);
});

test('legacy debug reports a missing named column', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $widening = $this->createStub(ColumnWidening::class);
    $widening->method('catalog')->willReturn(new ColumnCatalog([]));
    $widen = new WidenIdColumns(new MaintenanceTarget(new CliConsoleAccess($this->db, $this->db), $this->createStub(DatabaseMaintenance::class)), $widening, $this->recordingAudit());
    $tester = new CommandTester(new Command(null, new WidenIdColumnsCommand($widen, new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock()), $this->presentation, new ResultRenderer())));
    expect($tester->execute(['--debug' => true]))->toBe(0);
    self::assertStringStartsWith(self::HEADER . "DEBUG: ERROR: Attributes missing for data_input_data and column data_template_data_id.\n", $tester->getDisplay());
    self::assertStringEndsWith("NOTE: Column widths adjusted on 0 Tables!\n", $tester->getDisplay());
});

test('legacy debug names a skipped column', function (): void {
    $report = new WideningReport(false, false, [['table' => 't', 'column' => 'graph_id', 'event' => WideningEvent::Skipped, 'statement' => null]]);
    expect((new WidenIdColumnsLegacyArguments())->report($report, true))->toBe(['NOTE: Fixing MediumInt Columns for Local Database', 'DEBUG: Column graph_id in Table t is generated or invisible, skipped.', 'NOTE: Column widths adjusted on 0 Tables!']);
});

test('legacy help and version match the original', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Help);
    $tester = $this->tester();
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n"
        . "usage: fix_mediumint.php [--debug]\n\n"
        . "Options:\n"
        . "--debug    - Display verbose output during execution\n"
        . "--local    - Perform the action on the Remote Data Collector if run from there\n\n"
        . "This utility is used to increase the size of key Kadupul columns to accomodate\n"
        . "systems with over a million graphs and that have been in service for years.\n"
        . "After some long amount of time, Kadupul can run out of auto_increment fields.\n");
    $this->presentation->forLegacy(LegacyRequest::Version);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n");
});

test('json reports a failed statement with exit one', function (): void {
    $tester = $this->tester(false);
    expect($tester->execute(['--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'partial', 'database' => 'local', 'dry_run' => false, 'adjusted' => 1,
        'tables' => [['name' => 'a', 'result' => 'failed', 'statement' => 'ALTER TABLE `a` x']]]);
});

test('json reports a successful run', function (): void {
    $tester = $this->tester();
    expect($tester->execute(['--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'dry_run' => false, 'adjusted' => 1,
        'tables' => [['name' => 'a', 'result' => 'widened', 'statement' => 'ALTER TABLE `a` x']]]);
});

test('human dry run lists the statement', function (): void {
    $tester = $this->tester();
    expect($tester->execute(['--dry-run' => true]))->toBe(0);
    expect($tester->getDisplay())->toContain('a: planned (ALTER TABLE `a` x)');
    expect($tester->getDisplay())->toContain('[OK] Planned id column changes in 1 tables.');
});

test('human run reports widened and failed tables', function (): void {
    $tester = $this->tester();
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toContain('a: widened');
    expect($tester->getDisplay())->toContain('[OK] Widened id columns in 1 tables.');
    $tester = $this->tester(false);
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toContain('a: failed');
    expect($tester->getDisplay())->toContain('[WARNING] Widened id columns in 0 tables; 1 failed.');
});

test('human run with nothing to widen', function (): void {
    $widening = $this->createStub(ColumnWidening::class);
    $widening->method('catalog')->willReturn(new ColumnCatalog(WidenIdColumnsFixture::freshSchema()));
    $widen = new WidenIdColumns(new MaintenanceTarget(new CliConsoleAccess($this->db, $this->db), $this->createStub(DatabaseMaintenance::class)), $widening, $this->recordingAudit());
    $tester = new CommandTester(new Command(null, new WidenIdColumnsCommand($widen, new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock()), $this->presentation, new ResultRenderer())));
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toContain('[OK] No id column needed widening.');
});

test('an operator without the upgrade realm is refused', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 26');
    // Realm 26 still has a holder, so the Settings/Utilities fallback stays closed.
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 26)');
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester();
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
});

test('an empty operator is a usage error', function (): void {
    $tester = $this->tester();
    expect($tester->execute(['--as' => ''], ['capture_stderr_separately' => true]))->toBe(Command::INVALID);
    expect($tester->getErrorOutput())->toContain('The --as option needs an operator name.');
});

test('failure text never leaks database details', function (): void {
    $tester = $this->tester(true, new \RuntimeException('SQLSTATE[HY000] secret-host:3306'));
    expect($tester->execute(['--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'error' => 'Column widening failed']);
});

test('every original flag is mapped', function (): void {
    $map = new WidenIdColumnsLegacyArguments();
    expect($map->translate(['-d']))->toBe([['--debug' => true], null]);
    expect($map->translate(['--debug', '--local']))->toBe([['--debug' => true, '--local' => true], null]);
    expect($map->invalid('--x'))->toBe(['ERROR: Invalid Parameter --x', '']);
    // No original flag took --installer.
    try {
        $map->translate(['--installer']);
        self::fail('--installer was accepted.');
    } catch (InvalidLegacyArgument) {
    }
});

test('help lists no hidden shim options', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'help', 'kadupul:database:widen-id-columns'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1']);
    $process->mustRun();
    $help = $process->getOutput();
    foreach (['--local', '--debug', '--as=AS', '--dry-run', '--json'] as $expected) {
        expect($help)->toContain($expected);
    }
    self::assertStringNotContainsString('legacy-', $help);
});
