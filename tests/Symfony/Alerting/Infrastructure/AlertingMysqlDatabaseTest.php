<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\AlertingMysqlDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\Port\RunLock;
use Kadupul\Alerting\Application\Port\SeriesObservation;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\HourBucket;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRunLock;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;
use PDO;

// The alerting adapters whose SQL only MariaDB and MySQL run: the named run
// locks, the dsstats rate read (UNIX_TIMESTAMP) and the baseline upsert (ON
// DUPLICATE KEY UPDATE), on the shipped cacti.sql tables in a schema this
// test owns and drops. Needs KADUPUL_TEST_MYSQL_DSN; the account must be
// able to create databases and kill its own sessions.
// tests/integration/Alert*DatabaseTest.php run the evaluator and the real
// dsstats writer against the same tables.

const TABLES = ['data_source_stats_hourly_last', 'data_source_stats_hourly_cache', 'data_template_data', 'alert_baseline_sample'];
const ZONE = 'America/New_York';
const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->administrator = null;
    $this->schemas = [];
    $this->parameters = [];
    $this->connections = [];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->administrator = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, strlen('mysql:')), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $this->parameters = ['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306),
        'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'];
    $this->database = connect(schema());
});

afterEach(function (): void {
    foreach ($this->connections as $connection) {
        $connection->close();
    }
    foreach ($this->schemas as $schema) {
        $this->administrator?->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
    }
});

test('one session holds each run lock until it releases it', function (): void {
    $first = new DbalRunLock($this->database);
    $second = new DbalRunLock(connect($this->schemas[0]));

    expect($first->acquire(RunLock::EVALUATE))->toBeTrue()
        ->and($second->acquire(RunLock::EVALUATE))->toBeFalse('Busy: another session holds it.')
        ->and($second->acquire(RunLock::DELIVER))->toBeTrue('Each purpose is its own lock.')
        ->and($second->release(RunLock::EVALUATE))->toBeFalse('Only the holder releases it.')
        ->and($first->acquire(RunLock::DELIVER))->toBeFalse();

    expect($first->release(RunLock::EVALUATE))->toBeTrue()
        ->and($first->release(RunLock::EVALUATE))->toBeFalse('Nobody holds it any more.')
        ->and($second->acquire(RunLock::EVALUATE))->toBeTrue()
        ->and($second->release(RunLock::EVALUATE))->toBeTrue()
        ->and($second->release(RunLock::DELIVER))->toBeTrue();
});

test('another installation on the server takes its own lock', function (): void {
    $here = new DbalRunLock($this->database);
    $there = new DbalRunLock(connect(schema()));

    expect($here->acquire(RunLock::EVALUATE))->toBeTrue()
        ->and($there->acquire(RunLock::EVALUATE))->toBeTrue('The lock name carries the schema.')
        ->and($there->release(RunLock::EVALUATE))->toBeTrue()
        ->and($here->release(RunLock::EVALUATE))->toBeTrue();
});

test('a lost session drops its lock and releasing it reports false', function (): void {
    $lost = new DbalRunLock($this->database);
    expect($lost->acquire(RunLock::EVALUATE))->toBeTrue();
    $session = $this->database->fetchOne('SELECT CONNECTION_ID()');
    expect($session)->toBeNumeric();
    $this->administrator?->exec('KILL ' . (int) $session);

    // The killed session cannot release; the server already did.
    expect($lost->release(RunLock::EVALUATE))->toBeFalse();
    $next = new DbalRunLock(connect($this->schemas[0]));
    expect($next->acquire(RunLock::EVALUATE))->toBeTrue()
        ->and($next->release(RunLock::EVALUATE))->toBeTrue();
});

test('a lock is refused for an unknown purpose or without a selected schema', function (): void {
    expect(fn() => (new DbalRunLock($this->database))->acquire('poll'))->toThrow(function (\InvalidArgumentException $unknown): void {
        expect($unknown->getMessage())->toBe('Unknown alerting lock.');
    }, message: 'An unknown lock was requested.');

    $schemaless = connect(null);
    expect(fn() => (new DbalRunLock($schemaless))->acquire(RunLock::EVALUATE))->toThrow(function (\RuntimeException $missing): void {
        expect($missing->getMessage())->toBe('The alerting lock needs a selected database.');
    }, message: 'A lock was taken without a schema to name it by.');
});

test('the rate is the calculated value at the time the writer stored it', function (): void {
    series(101, 'traffic_in', 300, 12.5, [[NOW - 300, 10.0], [NOW, 12.5]]);
    // The writer is between its two inserts: the newest cache value is not the calculated one.
    series(102, 'traffic_in', 300, 7.0, [[NOW - 300, 7.0], [NOW, 9.0]]);
    // Stored as Traffic_In: the case-insensitive join finds it, the rule names another series.
    series(103, 'Traffic_In', 300, 5.0, [[NOW, 5.0]]);
    // No polling interval, and no calculated rate yet.
    series(104, 'traffic_in', 0, 3.0, [[NOW, 3.0]]);
    series(105, 'traffic_in', 60, null, [[NOW, 1.0]]);
    series(106, 'traffic_out', 60, 0.0, [[NOW - 60, 0.0]]);

    $keys = array_map(static fn(int $id): SeriesKey => new SeriesKey($id, 'traffic_in'), [101, 102, 103, 104, 105, 107]);
    $keys[] = new SeriesKey(106, 'traffic_out');

    expect((new DsstatsRateSource($this->database))->currentRates($keys))->toEqual([
        '101:traffic_in' => new Observation(12.5, NOW, 300),
        '106:traffic_out' => new Observation(0.0, NOW - 60, 60),
    ])
        ->and((new DsstatsRateSource($this->database))->currentRates([]))->toBe([]);
});

test('a rate table of another shape fails the read instead of reading as zero', function (): void {
    // A text column the shipped schema does not have, holding what no writer stores.
    $this->database->executeStatement('ALTER TABLE data_template_data MODIFY rrd_step varchar(16) NOT NULL');
    series(101, 'traffic_in', '300 seconds', 12.5, [[NOW, 12.5]]);
    assertUnexpectedRow();

    $this->database->executeStatement("UPDATE data_template_data SET rrd_step = '300'");
    $this->database->executeStatement('ALTER TABLE data_source_stats_hourly_last MODIFY calculated varchar(16) NULL');
    $this->database->executeStatement('ALTER TABLE data_source_stats_hourly_cache MODIFY value varchar(16) NULL');
    $this->database->executeStatement("UPDATE data_source_stats_hourly_last SET calculated = 'n/a'");
    $this->database->executeStatement("UPDATE data_source_stats_hourly_cache SET value = 'n/a'");
    assertUnexpectedRow();
});

test('the baseline upsert adds each newer sample once and keeps the newest time', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $source = new DsstatsBaselineSource($this->database, new \DateTimeZone(ZONE));
    $nine = (new \DateTimeImmutable('2026-11-09 09:00:00', new \DateTimeZone(ZONE)))->getTimestamp();
    $seen = static fn(float $rate, int $at): SeriesObservation => new SeriesObservation($series, new Observation($rate, $at, 300));

    $source->record([$seen(10.0, $nine + 300)]);
    $source->record([$seen(20.0, $nine + 600)]);
    // Read again, and written late: neither is a new sample, and neither moves the time back.
    $source->record([$seen(20.0, $nine + 600)]);
    $source->record([$seen(99.0, $nine + 400)]);

    expect(array_map(
        static fn(array $row): array => array_map(static fn(mixed $value): string => (string) $value, $row),
        $this->database->fetchAllNumeric('SELECT sample_count, sample_sum, sample_sum_squares, last_observed_at FROM alert_baseline_sample'),
    ))->toBe([['2', '30', '500', (string) ($nine + 600)]]);
    // A week later the same hour of the week reads that bucket.
    expect($source->history([$seen(1.0, $nine + 7 * 86_400 + 60)]))->toEqual(['7:traffic_in' => [new HourBucket(2, 15.0, 50.0)]]);
});

function assertUnexpectedRow(): void
{
    expect(fn() => (new DsstatsRateSource(test()->database))->currentRates([new SeriesKey(101, 'traffic_in')]))->toThrow(function (\UnexpectedValueException $error): void {
        expect($error->getMessage())->toBe('The dsstats tables returned an unexpected row.');
    }, message: 'A row of another shape was read.');
}

test('large baseline rates preserve variance and warm up legacy history', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $source = new DsstatsBaselineSource($this->database, new \DateTimeZone('UTC'));
    $now = (new \DateTimeImmutable('2026-11-09 09:00:00', new \DateTimeZone('UTC')))->getTimestamp();
    $seen = static fn(float $rate, int $at): SeriesObservation => new SeriesObservation($series, new Observation($rate, $at, 300));
    foreach ([1, 2, 3, 4] as $week) {
        foreach ([-1.0, 1.0, -1.0, 1.0] as $index => $delta) {
            $entry = $seen(100000000 + $delta, $now - $week * 604800 + $index * 300);
            $source->record([$entry]);
            $source->record([$entry]);
        }
    }
    $rule = new \Kadupul\Alerting\Domain\Rule\BaselineRule(3, 2, 0.1);
    $band = $rule->band($source->history([$seen(100000001, $now)])[$series->id()]);
    expect($band)->not->toBeNull()
        ->and($band->mean)->toEqualWithDelta(100000000, 1e-8)
        ->and($band->deviation)->toEqualWithDelta(sqrt(16 / 15), 1e-8)
        ->and($rule->evaluate(100000001, $band))->toBe(\Kadupul\Alerting\Domain\Evaluation\Verdict::Ok);

    $source->record([$seen(10, $now)]);
    $this->database->executeStatement('UPDATE alert_baseline_sample SET sample_mean = NULL, sample_m2 = NULL, sample_count = 12 WHERE last_observed_at = ?', [$now]);
    $source->record([$seen(20, $now)]);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE sample_mean IS NULL'))->toBe(1);
    $source->record([$seen(20, $now + 300)]);
    $source->record([$seen(22, $now + 600)]);
    $history = $source->history([$seen(1, $now + 604800)]);
    expect($history[$series->id()][0])->toEqual(new HourBucket(2, 21, 2));
});

/**
 * One data source as dsstats_poller_output() leaves it: its last
 * calculated rate and its hourly cache values at each time.
 *
 * @param list<array{int, float}> $cache
 */
function series(int $localDataId, string $rrdName, int|string $step, ?float $calculated, array $cache): void
{
    test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'data_template_id' => 1, 'data_input_id' => 1, 'name' => 'ds', 'data_source_path' => '', 'rrd_step' => $step]);
    test()->database->insert('data_source_stats_hourly_last', ['local_data_id' => $localDataId, 'rrd_name' => $rrdName, 'value' => $calculated, 'calculated' => $calculated]);
    foreach ($cache as [$at, $value]) {
        test()->database->executeStatement('INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (?, ?, FROM_UNIXTIME(?), ?)', [$localDataId, $rrdName, $at, $value]);
    }
}

/** A new schema with the shipped tables, dropped in tearDown(). */
function schema(): string
{
    $schema = 'alerting_adapters_' . bin2hex(random_bytes(8));
    test()->administrator?->exec('CREATE DATABASE `' . $schema . '`');
    test()->schemas = [...test()->schemas, $schema];
    test()->administrator?->exec('USE `' . $schema . '`');
    $sql = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match))->toBe(1, $table);
        test()->administrator?->exec($match[0]);
    }

    return $schema;
}

function connect(?string $schema): Connection
{
    $parameters = test()->parameters;
    if ($schema !== null) {
        $parameters['dbname'] = $schema;
    }
    $connection = DriverManager::getConnection($parameters);
    // The time zone the poller and the dsstats writer share; UNIX_TIMESTAMP() must not depend on it.
    $connection->executeStatement("SET time_zone = '+05:30'");
    test()->connections = [...test()->connections, $connection];

    return $connection;
}
