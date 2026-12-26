<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Baseline rules on MariaDB or MySQL over the shipped cacti.sql tables, in a
 * schema this test owns and drops: the alert_baseline_sample upsert, whose
 * ON DUPLICATE KEY UPDATE assignments run left to right on these engines,
 * history written and read back by the evaluator across weeks and a daylight
 * saving change, and an unreadable baseline row in real InnoDB columns.
 */

namespace AlertBaselineDatabaseTest;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\EvaluationReport;
use Kadupul\Alerting\Application\Port\SeriesObservation;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\BaselineCalendar;
use Kadupul\Alerting\Domain\Rule\HourBucket;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Infrastructure\Dbal\DbalEvaluationCursor;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalNotificationQueue;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalTransactionRunner;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Symfony\Component\Clock\MockClock;

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// CI installs the application with --no-dev, so autoload-dev does not map the shared test fakes.
$applicationLoader->addPsr4('Kadupul\\Tests\\', dirname(__DIR__) . '/Symfony/');
const TABLES = ['alert_rule', 'alert_rule_state', 'alert_incident', 'alert_notification', 'alert_baseline_sample', 'settings', 'host', 'data_local', 'data_template_data', 'data_template_rrd', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last'];
const ZONE = 'Europe/Berlin';
const STEP = 300;

beforeEach(function (): void {
    $this->schema = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these alert baseline tests were not run.');
    }
    parse_str(str_replace(';', '&', substr($dsn, strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->schema = 'alert_baseline_' . bin2hex(random_bytes(6));
    $this->connection = [
        'driver' => 'pdo_mysql',
        'host' => is_string($target['host'] ?? null) ? $target['host'] : '127.0.0.1',
        'port' => (int) ($target['port'] ?? 3306),
        'user' => (string) (getenv($prefix . 'USER') ?: 'root'),
        'password' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        'charset' => 'utf8mb4',
    ];
    $this->database = DriverManager::getConnection($this->connection);
    $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
    $this->database->executeStatement('USE `' . $this->schema . '`');
    // The legacy session modes (lib/database.php) so the shipped zero-date DDL loads on MySQL too.
    $this->database->executeStatement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
    $this->database->executeStatement("SET time_zone = '+00:00'");

    $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\s*\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table);
        $this->database->executeStatement(rtrim($create[0], ';'));
    }
    $this->database->insert('settings', ['name' => 'dsstats_enable', 'value' => 'on']);
    $this->clock = new MockClock(new \DateTimeImmutable('@0'));
});

afterEach(function (): void {
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
});

function source(): DsstatsBaselineSource
{
    return new DsstatsBaselineSource(test()->database, new \DateTimeZone(ZONE));
}

function evaluate(?RecordingLogger $logger = null): EvaluationReport
{
    $evaluate = new EvaluateRules(
        new DsstatsRateSource(test()->database),
        source(),
        new DbalRuleRepository(test()->database),
        new DbalRuleStateStore(test()->database),
        new DbalIncidentRepository(test()->database),
        new DbalNotificationQueue(test()->database),
        new DbalEvaluationCursor(test()->database),
        new MockClockAdapter(test()->clock),
        new DbalTransactionRunner(test()->database),
        $logger ?? new RecordingLogger(),
    );

    return $evaluate(100, 30.0);
}

/** A data source without a device and a baseline rule on its traffic_in: k 3, clear 2, floor 1, above the band only. */
function watch(int $ruleId, int $localDataId): void
{
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => 0]);
    test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'rrd_step' => STEP, 'name' => 'ds ' . $localDataId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => 'traffic_in']);
    test()->database->insert('alert_rule', ['id' => $ruleId, 'local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'kind' => 'baseline', 'baseline_direction' => 'above', 'baseline_deviations' => 3, 'baseline_clear_deviations' => 2, 'baseline_floor' => 1, 'baseline_min_samples' => 4, 'for_cycles' => 1]);
}

/** One dsstats cycle for the series, written as dsstats_poller_output() writes it. */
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

function at(string $local): int
{
    return (new \DateTimeImmutable($local, new \DateTimeZone(ZONE)))->getTimestamp();
}

test('the upsert counts each sample once in the shipped table', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $nine = at('2026-11-09 09:00:00');
    $source = source();

    foreach ([[10.0, 300], [20.0, 600], [20.0, 600], [99.0, 400], [30.0, 900]] as [$rate, $offset]) {
        $source->record([new SeriesObservation($series, new Observation($rate, $nine + $offset, STEP))]);
    }

    $row = $this->database->fetchAssociative('SELECT sample_count, sample_sum, sample_sum_squares, last_observed_at FROM alert_baseline_sample');
    expect($row)->toBeArray();
    // A repeated or older sample adds nothing; the sums and count read last_observed_at before it moves.
    expect([(int) $row['sample_count'], (float) $row['sample_sum'], (float) $row['sample_sum_squares'], (int) $row['last_observed_at']])->toBe([3, 60.0, 1400.0, $nine + 900])
        ->and($source->history([new SeriesObservation($series, new Observation(1.0, at('2026-11-16 09:30:00'), STEP))]))->toEqual(['7:traffic_in' => [new HourBucket(3, 20.0, 200.0)]]);
});

test('the evaluator builds history across a daylight saving change and then breaches', function (): void {
    watch(1, 101);
    // Mondays at 10:20 wall-clock time; Berlin left summer time on 25 October 2026.
    $weeks = ['2026-10-12 10:20:00', '2026-10-19 10:20:00', '2026-10-26 10:20:00', '2026-11-02 10:20:00'];
    foreach ($weeks as $i => $local) {
        $time = at($local);
        $this->clock->sleep($time - $this->clock->now()->getTimestamp());
        sample(101, $time, 100.0 + $i % 2);
        $report = evaluate();
        expect($report->evaluated)->toBe(1, $local)
            ->and($this->database->fetchFirstColumn('SELECT id FROM alert_incident'))->toBe([], 'Unknown until four weeks of history: ' . $local);
    }
    expect((string) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample'))->toBe('4')
        ->and($this->database->fetchOne('SELECT rule_id FROM alert_rule_state'))->toBeFalse('An unknown verdict on a closed rule writes no state.');

    // The fifth Monday reads all four, two of them recorded in summer time.
    $time = at('2026-11-09 10:20:00');
    $this->clock->sleep($time - $this->clock->now()->getTimestamp());
    sample(101, $time, 110.0);
    evaluate();

    $incident = $this->database->fetchAssociative('SELECT status, opened_at FROM alert_incident WHERE rule_id = 1');
    expect(array_map('strval', (array) $incident))->toBe(['status' => 'open', 'opened_at' => (string) $time]);
    $notification = $this->database->fetchAssociative('SELECT kind, observed_value, threshold FROM alert_notification');
    expect($notification)->toBeArray()
        ->and($notification['kind'])->toBe('opened')
        ->and((float) $notification['observed_value'])->toEqualWithDelta(110.0, 1e-9);
    // Four observations 100, 101, 100, 101: mean 100.5; sample deviation 0.577 is under the floor of 1, so the edge is 100.5 + 3.
    expect((float) $notification['threshold'])->toEqualWithDelta(103.5, 1e-9);
});

test('an unreadable baseline row is quarantined and the others run', function (): void {
    watch(1, 101);
    watch(2, 102);
    // A value the column holds but no form writes: zero minimum samples.
    $this->database->update('alert_rule', ['baseline_min_samples' => 0], ['id' => 1]);
    $time = at('2026-11-09 10:20:00');
    $this->clock->sleep($time);
    sample(101, $time, 100.0);
    sample(102, $time, 100.0);
    $logger = new RecordingLogger();

    $report = evaluate($logger);

    expect([$report->evaluated, $report->failed])->toBe([1, 1])
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['context']['rule'])->toBe(1)
        ->and((string) $logger->records[0]['context']['reason'])->toContain('alert_rule 1')
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT local_data_id FROM alert_baseline_sample')))->toBe(['102'], 'Only the usable rule records history.');
});

test('history ages out after the last baseline rule is gone within the prune bound', function (): void {
    watch(1, 101);
    $now = at('2026-11-09 10:20:00');
    $calendar = new BaselineCalendar(new \DateTimeZone(ZONE));
    $oldest = $calendar->oldestKept($calendar->wallHour($now)) - DsstatsBaselineSource::GRACE_HOURS;
    // 6,000 (hour, data source) pairs no band can read, and the oldest hour kept.
    $rows = [];
    foreach ([$oldest - 3, $oldest - 2, $oldest - 1, $oldest] as $hour) {
        for ($id = 1; $id <= 2000; ++$id) {
            $rows[] = [$hour, $id, 'traffic_in', 1, 1.0, 1.0, 1];
        }
    }
    foreach (array_chunk($rows, 1000) as $chunk) {
        $this->database->executeStatement(
            'INSERT INTO alert_baseline_sample (local_hour, local_data_id, rrd_name, sample_count, sample_sum, sample_sum_squares, last_observed_at) VALUES '
            . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?)')),
            array_merge(...$chunk),
        );
    }
    // The last baseline rule is deleted: nothing records any more.
    $this->database->delete('alert_rule', ['id' => 1]);
    $this->clock->sleep($now);
    $old = fn(): int => (int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour < ?', [$oldest]);

    evaluate();
    expect($old())->toBe(1000, 'One run removes at most 5,000 pairs.');
    evaluate();
    expect($old())->toBe(0, 'The next run removes the rest.')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample'))->toBe(2000, 'The oldest hour kept stays.');
});

test('a prune blocked by another sessions lock leaves the runs rules evaluated', function (): void {
    watch(1, 101);
    watch(2, 102);
    $this->database->update('alert_rule', ['kind' => 'threshold', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'baseline_direction' => null, 'baseline_deviations' => null, 'baseline_clear_deviations' => null, 'baseline_floor' => null, 'baseline_min_samples' => null], ['id' => 2]);
    $now = at('2026-11-09 10:20:00');
    $calendar = new BaselineCalendar(new \DateTimeZone(ZONE));
    // Four earlier weeks of 100 for the baseline series, and old rows a prune must remove.
    foreach (array_slice($calendar->priorWeeks($calendar->wallHour($now)), 0, 4) as $hour) {
        $this->database->insert('alert_baseline_sample', ['local_hour' => $hour, 'local_data_id' => 101, 'rrd_name' => 'traffic_in', 'sample_count' => 1, 'sample_sum' => 100, 'sample_sum_squares' => 10000, 'sample_mean' => 100, 'sample_m2' => 0, 'last_observed_at' => $hour * 3600]);
    }
    $old = $calendar->oldestKept($calendar->wallHour($now)) - DsstatsBaselineSource::GRACE_HOURS - 1;
    foreach ([500, 501, 502] as $id) {
        $this->database->insert('alert_baseline_sample', ['local_hour' => $old, 'local_data_id' => $id, 'rrd_name' => 'traffic_in', 'sample_count' => 1, 'sample_sum' => 1, 'sample_sum_squares' => 1, 'last_observed_at' => 1]);
    }
    $this->clock->sleep($now);
    sample(101, $now, 110.0);
    sample(102, $now, 95.0);
    // Another session holds the old rows, and the evaluator gives up waiting after a second.
    $holder = DriverManager::getConnection($this->connection);
    $holder->executeStatement('USE `' . $this->schema . '`');
    $holder->beginTransaction();
    $holder->fetchAllAssociative('SELECT local_data_id FROM alert_baseline_sample WHERE local_hour <= ? FOR UPDATE', [$old]);
    $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    $logger = new RecordingLogger();

    try {
        $report = evaluate($logger);
    } finally {
        $holder->rollBack();
        $holder->close();
    }

    expect($report->evaluated)->toBe(2)
        ->and($report->pruneFailed)->toBeTrue()
        ->and(array_map('strval', $this->database->fetchFirstColumn("SELECT rule_id FROM alert_incident WHERE status = 'open' ORDER BY rule_id")))->toBe(['1', '2'], 'The baseline and the threshold rule both opened.')
        ->and((string) $this->database->fetchOne('SELECT COUNT(*) FROM alert_rule_state'))->toBe('2')
        ->and($logger->records)->toBe([[
            'level' => 'error',
            'message' => 'Baseline history was not pruned ({error}); its rows are retried next run.',
            'context' => ['error' => \Doctrine\DBAL\Exception\LockWaitTimeoutException::class],
        ]])
        ->and((string) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour = ?', [$old]))->toBe('3', 'The rows stay.');

    $next = evaluate();

    expect($next->pruneFailed)->toBeFalse()
        ->and((string) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour = ?', [$old]))->toBe('0', 'The next run removes them.');
});
