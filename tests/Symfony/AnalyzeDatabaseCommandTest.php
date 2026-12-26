<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AnalyzeDatabaseCommand;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Application\Command\AnalyzeDatabase;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Infrastructure\Doctrine\InstallationConnectionMiddleware;
use Kadupul\Platform\Infrastructure\Doctrine\MainDatabaseNotConfigured;
use Kadupul\Platform\Infrastructure\Legacy\CollectorIdentity;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\DbalDatabaseMaintenance;
use Kadupul\Platform\Infrastructure\Symfony\Console\AnalyzeDatabaseCommand;
use Kadupul\Platform\Infrastructure\Symfony\Console\AnalyzeDatabaseLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Platform\Infrastructure\Symfony\SystemClock;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-analyze-command-' . bin2hex(random_bytes(8));
    (new Filesystem())->dumpFile($this->root . '/include/cacti_version', "1.3.0\n");
    $this->db = installation();
    $this->access = new CliConsoleAccess($this->db, $this->db);
    $this->presentation = new CliPresentation();
});

/** One installation database with user 1, admin, holding realms 8 and 15. */
function installation(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE version (cacti TEXT)',
        "INSERT INTO version VALUES ('1.3.0')",
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        "INSERT INTO settings VALUES ('admin_user', '1')",
        'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT)',
        "INSERT INTO user_auth VALUES (1, 'admin', 'on', '', '')",
        'CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)',
        'INSERT INTO user_auth_realm VALUES (1, 8), (1, 15)',
        'CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)',
        'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
        'CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)',
    ] as $statement) {
        $db->executeStatement($statement);
    }

    return $db;
}

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

/** A remote collector whose main database has "host" and "settings"; only "host" analyzes cleanly. */
function maintenance(): DatabaseMaintenance&MockObject
{
    $maintenance = test()->createMock(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn(true);
    $maintenance->method('binlogEnabled')->willReturn(false);
    $maintenance->method('tables')->willReturn(['host', 'settings']);
    $maintenance->method('analyze')->willReturnCallback(fn(DatabaseTarget $target, string $table): bool => $table === 'host');

    return $maintenance;
}

function tester(DatabaseMaintenance $maintenance): CommandTester
{
    $analyze = new AnalyzeDatabase(new MaintenanceTarget(test()->access, $maintenance), $maintenance, new SystemClock(new MockClock()));
    // A year that is not the current one proves the version line reads the clock.
    $version = new InstallationVersion(test()->root, test()->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
    $command = new AnalyzeDatabaseCommand($analyze, $version, test()->presentation, new ResultRenderer());

    return new CommandTester(new Command(null, $command));
}

test('legacy output is preserved and fails when a table fails', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = tester(maintenance());
    expect($tester->execute([]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toBe("NOTE: Analyzing All Kadupul Database Tables\nNOTE: Repairing Tables for Main Database\nNOTE: Analyzing Table -> 'host' Successful\nNOTE: Analyzing Table -> 'settings' Failed\n");
});

test('json output', function (): void {
    $tester = tester(maintenance());
    expect($tester->execute(['--json' => true]))->toBe(Command::FAILURE)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'database' => 'main', 'binlog_enabled' => false, 'tables' => [['name' => 'host', 'ok' => true], ['name' => 'settings', 'ok' => false]]]);
});

test('local option reaches the use case', function (): void {
    $tester = tester(maintenance());
    expect($tester->execute(['--json' => true, '--local' => true]))->toBe(Command::FAILURE)
        ->and(json_decode($tester->getDisplay(), true)['database'])->toBe('local');
});

test('all tables analyzed returns success', function (): void {
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn(false);
    $maintenance->method('binlogEnabled')->willReturn(false);
    $maintenance->method('tables')->willReturn(['host']);
    $maintenance->method('analyze')->willReturn(true);
    $tester = tester($maintenance);

    expect($tester->execute(['--json' => true]))->toBe(Command::SUCCESS)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'binlog_enabled' => false, 'tables' => [['name' => 'host', 'ok' => true]]]);
});

test('access denied fails without naming the account', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->expects($this->never())->method('tables');
    $tester = tester($maintenance);
    expect($tester->execute(['--as' => 'someone']))->toBe(1)
        ->and($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
});

test('legacy version line', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Version);
    $tester = tester(maintenance());
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("Kadupul Analyze Database Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group\n");
});

test('missing version file fails only the version line', function (): void {
    // The command reads the version file only for a version request. A normal
    // run still reaches the analyzer and reflects its per-table failures.
    (new Filesystem())->remove($this->root . '/include/cacti_version');
    $this->presentation->forLegacy(LegacyRequest::Version);
    $tester = tester(maintenance());
    expect($tester->execute([]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toBe("ERROR: Database analysis failed\n");
    $this->presentation->forLegacy(LegacyRequest::Run);
    expect($tester->execute([]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toStartWith("NOTE: Analyzing All Kadupul Database Tables\n");
});

test('legacy help matches the original script', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Help);
    $tester = tester(maintenance());
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("Kadupul Analyze Database Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group\n"
        . "\nusage: analyze_database.php [-d|--debug]\n\n"
        . "A utility to recalculate the cardinality of indexes within the Kadupul database.\n"
        . "It's important to periodically run this utility especially on larger systems.\n\n"
        . "Optional:\n"
        . "     --local   - Perform the action on the Remote Data Collector if run from there\n"
        . "-d | --debug   - Display verbose output during execution\n\n");
});

test('every original flag is mapped', function (): void {
    $map = new AnalyzeDatabaseLegacyArguments();
    foreach (['-d', '--debug', '--local'] as $flag) {
        expect($map->translate([$flag])[1])->toBeNull();
    }
    foreach (['--version', '-V', '-v'] as $flag) {
        expect($map->translate([$flag])[1])->toBe(LegacyRequest::Version);
    }
    foreach (['--help', '-H', '-h'] as $flag) {
        expect($map->translate([$flag])[1])->toBe(LegacyRequest::Help);
    }
    expect($map->translate(['--as=ops']))->toBe([['--as' => 'ops'], null])
        ->and($map->invalid('--x'))->toBe(['ERROR: Invalid Parameter --x', '']);
});

test('human output uses symfony style', function (): void {
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->method('tables')->willReturn(['host', 'settings']);
    $maintenance->method('analyze')->willReturn(true);
    $tester = tester($maintenance);
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('[OK] Analyzed 2 tables.');
});

test('human output warns when a table fails', function (): void {
    $tester = tester(maintenance());
    expect($tester->execute([]))->toBe(Command::FAILURE);
    $display = $tester->getDisplay();
    expect($display)->toContain('settings: failed')
        ->toContain('[WARNING] Analyzed 2 tables; 1 failed.');
});

test('human failure goes to stderr', function (): void {
    $tester = tester($this->createStub(DatabaseMaintenance::class));
    expect($tester->execute(['--as' => 'someone'], ['capture_stderr_separately' => true]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toContain('[ERROR] Unknown or unauthorized operator.');
});

test('empty operator is invalid', function (): void {
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->expects($this->never())->method($this->anything());
    $tester = tester($maintenance);
    expect($tester->execute(['--as' => '']))->toBe(Command::INVALID);
    // select() was never reached, so no operator lookup could have run.
    $this->expectException(\LogicException::class);
    $this->access->actor();
});

test('collector local run needs no main database', function (): void {
    // The real connection middleware, on a collector whose config.php has
    // no rdatabase_* settings: any use of main throws on connect.
    (new Filesystem())->dumpFile($this->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$poller_id = 3;\n");
    $middleware = new InstallationConnectionMiddleware(fn(): InstallationConfiguration => new InstallationConfiguration($this->root));
    $main = DriverManager::getConnection(['driver' => 'pdo_mysql', 'driverOptions' => ['kadupul_target' => 'main']], (new Configuration())->setMiddlewares([$middleware]));
    $this->access = new CliConsoleAccess($this->db, $main);
    $maintenance = maintenance();
    $maintenance->expects($this->once())->method('tables')->with(DatabaseTarget::Local);
    $tester = tester($maintenance);
    expect($tester->execute(['--json' => true, '--local' => true]))->toBe(Command::FAILURE)
        ->and(json_decode($tester->getDisplay(), true)['database'])->toBe('local');
    // DBAL converts only driver exceptions on connect, so the typed one
    // must arrive as itself, not wrapped in a DBAL exception.
    $this->expectException(MainDatabaseNotConfigured::class);
    $this->expectExceptionMessage('Main database is not configured.');
    $main->fetchOne('SELECT 1');
});

test('collector run checks the operator on main', function (): void {
    // The local copy disables admin, so only a lookup on main succeeds.
    $this->db->executeStatement("UPDATE user_auth SET enabled = '' WHERE id = 1");
    $this->access = new CliConsoleAccess($this->db, installation());
    $tester = tester(maintenance());
    expect($tester->execute(['--json' => true]))->toBe(Command::FAILURE)
        ->and(json_decode($tester->getDisplay(), true)['database'])->toBe('main')
        ->and($tester->execute(['--json' => true, '--local' => true]))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'denied']);
});

test('missing main database is named', function (): void {
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn(true);
    $maintenance->method('binlogEnabled')->willThrowException(new MainDatabaseNotConfigured());
    $tester = tester($maintenance);
    expect($tester->execute(['--json' => true]))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'error' => 'Main database is not configured']);
});

test('missing main is named through the real connection stack', function (): void {
    // A collector with no rdatabase_* settings, run without --local: the
    // first query on main opens it through DBAL and the real middleware.
    (new Filesystem())->dumpFile($this->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$poller_id = 3;\n");
    $configuration = new InstallationConfiguration($this->root);
    $middleware = new InstallationConnectionMiddleware(fn(): InstallationConfiguration => $configuration);
    $main = DriverManager::getConnection(['driver' => 'pdo_mysql', 'driverOptions' => ['kadupul_target' => 'main']], (new Configuration())->setMiddlewares([$middleware]));
    $this->access = new CliConsoleAccess($this->db, $main);
    $maintenance = new DbalDatabaseMaintenance($this->db, $main, new CollectorIdentity($configuration), new LegacyOperatorLog($this->root, new Filesystem(), new MockClock()));
    $tester = tester($maintenance);
    expect($tester->execute(['--json' => true]))->toBe(Command::FAILURE)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'error' => 'Main database is not configured']);
    $this->presentation->forLegacy(LegacyRequest::Run);
    expect($tester->execute([]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toBe("ERROR: Main database is not configured\n");
});

test('matching text alone does not name the main database', function (): void {
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn(true);
    $maintenance->method('binlogEnabled')->willThrowException(new \RuntimeException('Main database is not configured.'));
    $tester = tester($maintenance);
    expect($tester->execute(['--json' => true]))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'failed', 'error' => 'Database analysis failed']);
});

test('unexpected failure hides its message', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->method('tables')->willThrowException(new \Error("SQLSTATE[28000] Access denied for user 'cacti'@'db.internal'"));
    $tester = tester($maintenance);
    expect($tester->execute([]))->toBe(1)
        ->and($tester->getDisplay())->toBe("ERROR: Database analysis failed\n");
});

test('help lists no hidden shim options', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'help', 'kadupul:database:analyze'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1']);
    $process->mustRun();
    $help = $process->getOutput();
    foreach (['--local', '--debug', '--as=AS', '--json', 'Recalculate index cardinality'] as $expected) {
        expect($help)->toContain($expected);
    }
    expect($help)->not->toContain('output-mode')
        ->not->toContain('legacy-');
});
