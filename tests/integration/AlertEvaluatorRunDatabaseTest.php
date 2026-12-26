<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * kadupul:alerting:evaluate with its DBAL settings, named locks and stores on
 * MariaDB or MySQL, over the shipped cacti.sql tables in a schema this test
 * owns and drops. Each run uses its own session, as two processes would.
 * Delivery is a recording drain: the real one starts the legacy worker,
 * which needs a configured installation.
 */

namespace AlertEvaluatorRunDatabaseTest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\Port\RateSource;
use Kadupul\Alerting\Application\Port\RunLock;
use Kadupul\Alerting\Application\RunAlerting;
use Kadupul\Alerting\Infrastructure\Dbal\DbalAlertingSettings;
use Kadupul\Alerting\Infrastructure\Dbal\DbalEvaluationCursor;
use Kadupul\Alerting\Infrastructure\Dbal\DbalInactiveWarningRecord;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalNotificationQueue;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRunLock;
use Kadupul\Alerting\Infrastructure\Dbal\DbalTransactionRunner;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;
use Kadupul\Alerting\Infrastructure\Symfony\EvaluateCommand;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Kadupul\Tests\Alerting\Fakes\RecordingNotificationDrain;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// CI installs the application with --no-dev, so autoload-dev does not map the shared test fakes.
$applicationLoader->addPsr4('Kadupul\\Tests\\', dirname(__DIR__) . '/Symfony/');
const TABLES = ['alert_rule', 'alert_rule_state', 'alert_incident', 'alert_notification', 'alert_baseline_sample', 'settings', 'host', 'data_local', 'data_template_data', 'data_template_rrd', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last'];

const NOW = 1_800_000_000;
const STEP = 300;

beforeEach(function (): void {
    $this->sessions = [];
    $this->schema = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these alert evaluator run tests were not run.');
    }
    $this->schema = 'alert_run_' . bin2hex(random_bytes(6));
    $this->database = connect();
    $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
    useOf($this->database, $this->schema);

    $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\s*\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table);
        $this->database->executeStatement(rtrim($create[0], ';'));
    }
    $this->database->insert('settings', ['name' => 'dsstats_enable', 'value' => 'on']);
    $this->database->insert('settings', ['name' => 'alerting_enable', 'value' => 'on']);

    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->drain = new RecordingNotificationDrain();
    $this->logger = new RecordingLogger();
    watch(1, 101);
    sample(101, NOW, 95.0);
});

afterEach(function (): void {
    foreach ($this->sessions as $session) {
        $session->close();
    }
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
});

function connect(): Connection
{
    parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';

    return DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => is_string($target['host'] ?? null) ? $target['host'] : '127.0.0.1',
        'port' => (int) ($target['port'] ?? 3306),
        'user' => (string) (getenv($prefix . 'USER') ?: 'root'),
        'password' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        'charset' => 'utf8mb4',
    ]);
}

function useOf(Connection $connection, string $schema): void
{
    $connection->executeStatement('USE `' . $schema . '`');
    // The legacy session modes (lib/database.php) so the shipped zero-date DDL loads on MySQL too.
    $connection->executeStatement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
    $connection->executeStatement("SET time_zone = '+00:00'");
}

/** A new session on this test's schema, as another evaluator process would open. */
function session(?string $schema = null): Connection
{
    $session = connect();
    useOf($session, $schema ?? test()->schema);
    test()->sessions = [...test()->sessions, $session];

    return $session;
}

/** The command wired as services.yaml wires it, on one session. */
function command(Connection $session, ?\Closure $rates = null): CommandTester
{
    $source = new DsstatsRateSource($session);
    $clock = new MockClockAdapter(test()->clock);
    $evaluate = new EvaluateRules(
        $rates === null ? $source : $rates($source),
        new DsstatsBaselineSource($session),
        new DbalRuleRepository($session),
        new DbalRuleStateStore($session),
        new DbalIncidentRepository($session),
        new DbalNotificationQueue($session),
        new DbalEvaluationCursor($session),
        $clock,
        new DbalTransactionRunner($session),
        test()->logger,
    );

    return new CommandTester(new EvaluateCommand(new RunAlerting(new DbalAlertingSettings($session), new DbalRunLock($session), $evaluate, test()->drain, $clock, test()->logger, new DbalInactiveWarningRecord($session)), test()->logger));
}

function watch(int $ruleId, int $localDataId): void
{
    test()->database->insert('host', ['id' => 10, 'description' => 'device 10', 'hostname' => '192.0.2.10']);
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => 10]);
    test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'rrd_step' => STEP, 'name' => 'ds ' . $localDataId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => 'traffic_in']);
    test()->database->insert('alert_rule', ['id' => $ruleId, 'local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'for_cycles' => 1]);
}

function sample(int $localDataId, int $time, float $rate): void
{
    test()->database->executeStatement(
        'INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (?, ?, FROM_UNIXTIME(?), ?)',
        [$localDataId, 'traffic_in', $time, $rate],
    );
    test()->database->executeStatement(
        'INSERT INTO data_source_stats_hourly_last (local_data_id, rrd_name, value, calculated) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE value = VALUES(value), calculated = VALUES(calculated)',
        [$localDataId, 'traffic_in', $rate, $rate],
    );
}

function stateRows(): int
{
    return (int) test()->database->fetchOne('SELECT COUNT(*) FROM alert_rule_state');
}

/** Whether no session holds the lock, read from a session that never took it. */
function free(string $purpose): bool
{
    $probe = session();
    $lock = new DbalRunLock($probe);
    $taken = $lock->acquire($purpose);
    if ($taken) {
        expect($lock->release($purpose))->toBeTrue();
    }

    return $taken;
}

test('exits zero after evaluating and opens the incident', function (): void {
    $tester = command(session());

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toStartWith('Alert rules: 1 evaluated,')
        ->and(stateRows())->toBe(1)
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT status FROM alert_incident')))->toBe(['open'])
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT kind FROM alert_notification')))->toBe(['opened'])
        ->and($this->drain->calls)->toHaveCount(1)
        ->and(free(RunLock::EVALUATE))->toBeTrue()
        ->and(free(RunLock::DELIVER))->toBeTrue();
});

test('exits zero with an inactive message when alerting is off', function (): void {
    $this->database->executeStatement("DELETE FROM settings WHERE name = 'alerting_enable'");
    $tester = command(session());

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("inactive: alerting is disabled (alerting_enable is off).\n")
        ->and(stateRows())->toBe(0)
        ->and($this->drain->calls)->toBe([]);
});

test('exits two when dsstats is off', function (): void {
    $this->database->executeStatement("UPDATE settings SET value = '' WHERE name = 'dsstats_enable'");
    $tester = command(session());

    expect($tester->execute([]))->toBe(2)
        ->and(stateRows())->toBe(0)
        ->and(free(RunLock::EVALUATE))->toBeTrue()
        ->and(array_column($this->logger->records, 'level'))->toBe(['warning'], 'The run leaves a trace in the log.')
        ->and($this->database->fetchOne("SELECT value FROM settings WHERE name = 'alerting_inactive_warning_lastrun'"))->toBe((string) NOW);

    expect(command(session())->execute([]))->toBe(2)
        ->and($this->logger->records)->toHaveCount(1, 'Not again within the hour.');
});

test('a second concurrent run exits zero without evaluating', function (): void {
    $second = null;
    $secondStatus = null;
    $first = command(session(), function (RateSource $source) use (&$second, &$secondStatus): RateSource {
        return new InterleavedRates($source, function () use (&$second, &$secondStatus): void {
            // The first run holds the evaluation lock and has written nothing yet.
            $second = command(session());
            $secondStatus = $second->execute([]);
        });
    });

    expect($first->execute([]))->toBe(0);

    expect($secondStatus)->toBe(0)
        ->and($second?->getDisplay())->toBe("skipped: another alert evaluation is running.\n")
        ->and($first->getDisplay())->toStartWith('Alert rules: 1 evaluated,')
        ->and(stateRows())->toBe(1, 'Only the first run evaluated.')
        ->and($this->drain->calls)->toHaveCount(1, 'Only the first run delivered.')
        ->and(free(RunLock::EVALUATE))->toBeTrue();
});

test('the lock is released when evaluation fails', function (): void {
    $session = session();
    $tester = command($session, static fn(RateSource $source): RateSource => new FailingRates($source));

    expect($tester->execute([]))->toBe(1)
        ->and($this->drain->calls)->toHaveCount(1, 'Notifications already queued are still delivered.')
        ->and(free(RunLock::EVALUATE))->toBeTrue('A failed run must not keep later runs out while its session lives on.')
        ->and(free(RunLock::DELIVER))->toBeTrue()
        ->and((int) $session->fetchOne('SELECT 1'))->toBe(1, 'The failed run kept its session.');
});

test('the lock ends with the session that held it', function (): void {
    $holder = session();
    expect((new DbalRunLock($holder))->acquire(RunLock::EVALUATE))->toBeTrue()
        ->and(free(RunLock::EVALUATE))->toBeFalse();

    // A killed evaluator: its connection closes without releasing. The
    // server drops the lock once it notices, which can be after the next query.
    $holder->close();
    $deadline = hrtime(true) + 10_000_000_000;
    while (!($free = free(RunLock::EVALUATE)) && hrtime(true) < $deadline) {
        usleep(10_000);
    }

    expect($free)->toBeTrue();
});

test('the two locks are independent', function (): void {
    $holder = session();
    expect((new DbalRunLock($holder))->acquire(RunLock::DELIVER))->toBeTrue();

    $tester = command(session());
    expect($tester->execute([]))->toBe(0);

    expect(stateRows())->toBe(1, 'A running drain does not stop evaluation.')
        ->and($tester->getDisplay())->toEndWith("Notifications: another delivery is running.\n")
        ->and($this->drain->calls)->toBe([]);
});

test('another installation on the same server has its own lock', function (): void {
    $other = 'alert_run_' . bin2hex(random_bytes(6));
    $this->database->executeStatement('CREATE DATABASE `' . $other . '`');
    try {
        $mine = new DbalRunLock(session());
        $theirs = new DbalRunLock(session($other));
        expect($mine->acquire(RunLock::EVALUATE))->toBeTrue()
            ->and($theirs->acquire(RunLock::EVALUATE))->toBeTrue()
            ->and($mine->release(RunLock::EVALUATE))->toBeTrue()
            ->and($theirs->release(RunLock::EVALUATE))->toBeTrue()
            ->and($mine->release(RunLock::EVALUATE))->toBeFalse('A lock this session no longer holds is reported.');
    } finally {
        $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $other . '`');
    }
});

test('the cursor is not replicated to collectors', function (): void {
    // The settings query replicate_out() sends to each collector; the
    // poller replication sequence test pins it to lib/poller.php.
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/poller-replication/replicate-out-sequence.json'), true, 16, JSON_THROW_ON_ERROR);
    $query = $fixture['sql'][1];
    expect($query)->toStartWith("SELECT *\n\t\t\tFROM settings");
    $this->database->insert('settings', ['name' => 'alerting_evaluation_cursor', 'value' => '42']);
    $this->database->insert('settings', ['name' => 'alerting_inactive_warning_lastrun', 'value' => '1800000000']);
    $this->database->insert('settings', ['name' => 'alerting_batch_size', 'value' => '250']);

    $names = array_map('strval', array_column($this->database->fetchAllAssociative($query), 'name'));

    expect($names)->not->toContain('alerting_evaluation_cursor')
        ->not->toContain('alerting_inactive_warning_lastrun')
        ->toContain('alerting_enable')
        ->toContain('alerting_batch_size');
});

/** Runs $during once, inside the first rate read: a second process starting while this one evaluates. */
final class InterleavedRates implements RateSource
{
    private bool $done = false;

    public function __construct(private readonly RateSource $inner, private readonly \Closure $during) {}

    public function available(): bool
    {
        return $this->inner->available();
    }

    public function currentRates(array $keys): array
    {
        if (!$this->done) {
            $this->done = true;
            ($this->during)();
        }

        return $this->inner->currentRates($keys);
    }
}

final class FailingRates implements RateSource
{
    public function __construct(private readonly RateSource $inner) {}

    public function available(): bool
    {
        return $this->inner->available();
    }

    public function currentRates(array $keys): array
    {
        throw new \RuntimeException('injected rate read failure');
    }
}
