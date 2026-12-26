<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Application\Command\ConvertTables;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Command\TableConversionStep;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\Port\TableCatalog;
use Kadupul\Platform\Application\Port\TableConversion;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\ConvertTablesCommand;
use Kadupul\Platform\Infrastructure\Symfony\Console\ConvertTablesLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use PHPUnit\Framework\MockObject\MockObject;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

abstract class ConvertTablesCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    use MaintenanceOperator;

    protected const string HEADER = "NOTE: Repairing Tables for Local Database\n";

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-convert-command-');
        // User 1, admin, holds Console Access (8) and Installation/Upgrades (26).
        $this->db = $this->operatorDatabase(8, 26);
        $this->presentation = new CliPresentation();
    }

    /** A primary with host (MyISAM, latin1, 2 rows) and settings (already InnoDB utf8mb4). */
    protected function conversion(bool $ok = true, bool $filePerTable = true): TableConversion&MockObject
    {
        $conversion = $this->createMock(TableConversion::class);
        $conversion->method('baseTables')->willReturn(['host', 'settings']);
        $conversion->method('tableStatuses')->willReturn(new TableCatalog([
            'host' => new TableStatus('MyISAM', 'latin1_swedish_ci', 'Fixed', 2),
            'settings' => new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 40),
        ]));
        $conversion->method('innodbEnabled')->willReturn(true);
        $conversion->method('filePerTable')->willReturn($filePerTable);
        $conversion->method('statement')->willReturnCallback(static fn(DatabaseTarget $target, string $table): string => 'ALTER TABLE `' . $table . '` ENGINE=InnoDB');
        $conversion->method('convert')->willReturn($ok);

        return $conversion;
    }

    protected function tester(TableConversion $conversion): CommandTester
    {
        $maintenance = $this->createStub(DatabaseMaintenance::class);
        $convert = new ConvertTables(new MaintenanceTarget(new CliConsoleAccess($this->db, $this->db), $maintenance), $conversion, new TableConversionStep($conversion), $this->recordingAudit());
        // A year that is not the current one proves the version line reads the clock.
        $command = new ConvertTablesCommand($convert, new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00')), $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Database Conversion Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }

    protected function help(): string
    {
        return $this->versionLine() . "\n"
            . "\nusage: convert_tables.php [--debug] [--innodb] [--utf8] [--latin1] [--table=N] [--size=N] [--rebuild] [--dynamic]\n\n"
            . "A utility to convert a Kadupul Database from MyISAM to the InnoDB table format.\n"
            . "MEMORY tables are not converted to InnoDB in this process.\n\n"
            . "Required (one or more):\n"
            . "-i | --innodb  - Convert any MyISAM tables to InnoDB\n"
            . "-u | --utf8    - Convert any non-UTF8 tables to utf8mb4_unicode_ci\n"
            . "-l | --latin1  - Convert any non-latin1 tables to latin1\n\n"
            . "Optional:\n"
            . "-t | --table=S - The name of a single table to change\n"
            . "-n | --skip-innodb=\"table1 table2 ...\" - Skip converting tables to InnoDB\n"
            . "-s | --size=N  - The largest table size in records to convert.  Default is 1,000,000 rows.\n"
            . "-r | --rebuild - Will compress/optimize existing InnoDB tables if found\n"
            . "     --dynamic - Convert a table to Dynamic row format if available\n"
            . "     --local   - Perform the action on the Remote Data Collector if run from there\n"
            . "-f | --force   - Proceed with conversion regardless of table size\n\n"
            . "-d | --debug   - Display verbose output during execution\n\n";
    }
}

pest()->extend(ConvertTablesCommandFixture::class);

test('legacy installer call matches the original', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion());
    expect($tester->execute(['--table' => 'host', '--utf8' => true, '--innodb' => true, '--dynamic' => true]))->toBe(0);
    $display = $tester->getDisplay();
    expect($display)->toBe(self::HEADER . "Converting Database Tables to InnoDB and  utf8 with less than '1000000' Records\nConverting Table > 'host' Successful\n");
    // The installer ran this line through the shim, and dequeued the table
    // only when both matched, until it began converting in-process.
    expect(stripos($display, 'Converting table') !== false && stripos($display, 'Successful') !== false)->toBeTrue();
});

test('a pending password admin is refused', function (): void {
    $this->db->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");
    $this->presentation->forLegacy(LegacyRequest::Run);
    $conversion = $this->createMock(TableConversion::class);
    $conversion->expects(self::never())->method(self::anything());
    $tester = $this->tester($conversion);
    expect($tester->execute(['--table' => 'host', '--utf8' => true, '--innodb' => true, '--dynamic' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
});

test('legacy full run reports every base table', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion());
    expect($tester->execute(['--innodb' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::HEADER . "Converting Database Tables to InnoDB with less than '1000000' Records\nConverting Table > 'host' Successful\nSkipping Table > 'settings'\n");
});

test('legacy too large and failed lines exit zero', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion(false));
    expect($tester->execute(['--innodb' => true, '--size' => '2']))->toBe(0);
    self::assertStringEndsWith("Skipping Table > 'host' too many rows '2'\nSkipping Table > 'settings'\n", $tester->getDisplay());
    expect($tester->execute(['--innodb' => true, '--size' => '2', '--force' => true]))->toBe(0);
    self::assertStringEndsWith("Converting Table > 'host' Failed\nSkipping Table > 'settings'\n", $tester->getDisplay());
});

test('legacy file per table refusal ends without a newline', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion(true, false));
    expect($tester->execute(['--innodb' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::HEADER . "Converting Database Tables to InnoDB with less than '1000000' Records\ninnodb_file_per_table not enabled");
});

test('legacy validation errors print help and exit zero', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->createStub(TableConversion::class));
    expect($tester->execute(['--table' => 'host', '--skip-innodb' => 'settings', '--innodb' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("ERROR: You can not specify a single table and skip tables at the same time.\n\n" . $this->help());
    expect($tester->execute(['--table' => 'host']))->toBe(0);
    expect($tester->getDisplay())->toBe("ERROR: Must select either UTF8, LATIN1 or InnoDB conversion.\n\n" . $this->help());
});

test('legacy missing skip table', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion());
    expect($tester->execute(['--innodb' => true, '--skip-innodb' => 'hosts']))->toBe(0);
    expect($tester->getDisplay())->toBe(self::HEADER . "ERROR: Skip Table hosts does not Exist.  Can not continue.\n\n" . $this->help());
});

test('legacy help and version match the original', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Help);
    $tester = $this->tester($this->createStub(TableConversion::class));
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->help());
    $this->presentation->forLegacy(LegacyRequest::Version);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n");
});

test('json reports a partial failure with exit one', function (): void {
    $tester = $this->tester($this->conversion(false));
    expect($tester->execute(['--innodb' => true, '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'partial', 'database' => 'local', 'dry_run' => false, 'tables' => [
        ['name' => 'host', 'result' => 'failed', 'rows' => 2, 'statement' => 'ALTER TABLE `host` ENGINE=InnoDB'],
        ['name' => 'settings', 'result' => 'skipped', 'rows' => 40],
    ]]);
});

test('json names a stopped run', function (): void {
    $tester = $this->tester($this->conversion(true, false));
    expect($tester->execute(['--innodb' => true, '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'database' => 'local', 'error' => 'innodb_file_per_table is not enabled']);
});

test('human dry run lists statements and changes nothing', function (): void {
    $conversion = $this->conversion();
    $conversion->expects(self::never())->method('convert');
    $tester = $this->tester($conversion);
    expect($tester->execute(['--innodb' => true, '--dry-run' => true]))->toBe(0);
    $display = $tester->getDisplay();
    expect($display)->toContain('host: planned (ALTER TABLE `host` ENGINE=InnoDB)');
    expect($display)->toContain('[OK] Planned 1 of 2 tables.');
});

test('invalid input under bin console exits two', function (): void {
    $tester = $this->tester($this->createStub(TableConversion::class));
    expect($tester->execute(['--innodb' => true, '--size' => '1e3'], ['capture_stderr_separately' => true]))->toBe(Command::INVALID);
    expect($tester->getErrorOutput())->toContain('The --size option needs a whole number of rows.');
    expect($tester->execute(['--json' => true]))->toBe(Command::INVALID);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'invalid', 'error' => 'no conversion selected']);
    expect($tester->execute(['--innodb' => true, '--as' => '']))->toBe(Command::INVALID);
});

test('an installation without group tables checks direct realms', function (): void {
    $this->db = $this->operatorDatabaseWithoutGroups(8, 26);
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($this->conversion());
    expect($tester->execute(['--innodb' => true]))->toBe(0);
    self::assertStringEndsWith("Converting Table > 'host' Successful\nSkipping Table > 'settings'\n", $tester->getDisplay());
});

test('an operator without the upgrade realm is refused', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 26');
    $this->presentation->forLegacy(LegacyRequest::Run);
    $conversion = $this->createMock(TableConversion::class);
    $conversion->expects(self::never())->method(self::anything());
    $tester = $this->tester($conversion);
    expect($tester->execute(['--innodb' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
});

test('failure text never leaks database details', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $conversion = $this->createStub(TableConversion::class);
    $conversion->method('tableStatuses')->willThrowException(new \Error("SQLSTATE[28000] Access denied for user 'cacti'@'db.internal'"));
    $tester = $this->tester($conversion);
    expect($tester->execute(['--innodb' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Table conversion failed\n");
});

test('every original flag is mapped', function (): void {
    $map = new ConvertTablesLegacyArguments();
    foreach (['-d', '--debug', '-r', '--rebuild', '--dynamic', '--local', '-i', '--innodb', '-l', '--latin1', '-f', '--force', '-u', '--utf8'] as $flag) {
        expect($map->translate([$flag])[1])->toBeNull($flag);
    }
    expect($map->translate(['-s=10', '-t=host', '-n=a b', '--as=ops']))->toBe([['--size' => '10', '--table' => 'host', '--skip-innodb' => 'a b', '--as' => 'ops'], null]);
    foreach (['--installer', '--size=1e3', '-s=', '--table='] as $argument) {
        try {
            $map->translate([$argument]);
            self::fail('Expected ' . $argument . ' to be rejected');
        } catch (InvalidLegacyArgument $error) {
            expect($error->argument)->toBe($argument);
        }
    }
    expect($map->invalid('--x'))->toBe(['ERROR: Invalid Parameter --x', '']);
});

test('help lists no hidden shim options', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'help', 'kadupul:database:convert-tables'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1']);
    $process->mustRun();
    $help = $process->getOutput();
    foreach (['--innodb', '--utf8', '--latin1', '--table=TABLE', '--skip-innodb', '--size=SIZE', '--dry-run', '--as=AS', '--json'] as $expected) {
        expect($help)->toContain($expected);
    }
    self::assertStringNotContainsString('installer', $help);
    self::assertStringNotContainsString('legacy-', $help);
});
