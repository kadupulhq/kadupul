<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The alerting rate source against what the real dsstats_poller_output()
 * (lib/dsstats.php) writes on MariaDB or MySQL, with the shipped cacti.sql
 * tables created in a schema this test owns and drops. They cannot be
 * temporary tables: MySQL cannot open one twice in a query. The settings say Boost
 * is on: process_poller_output() still calls the writer then (lib/poller.php
 * :1238-1290; BoostDsstatsHandoffNativeTest runs that path), and the writer
 * reads no Boost setting, so these are the rows a Boost installation holds.
 */

namespace AlertRateSourceDatabaseTest;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
const TABLES = ['settings', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last', 'data_template_data', 'data_template_rrd', 'graph_templates_item', 'data_input_fields'];
/** The writer's database calls, over the test's connection. */
function db(): \PDO
{
    $native = $GLOBALS['alert_rate_source_db']->getNativeConnection();
    \assert($native instanceof \PDO);

    return $native;
}
function read_config_option($name)
{
    $statement = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $statement->execute([$name]);
    $value = $statement->fetchColumn();

    return $value === false ? '' : $value;
}
function cacti_sizeof($value)
{
    return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}
function db_fetch_assoc($sql)
{
    return db()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}
function db_fetch_cell_prepared($sql, $params = [])
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();

    return $value === false ? '' : $value;
}
function db_execute($sql)
{
    return db()->exec($sql) !== false;
}
function cacti_log($message, ...$arguments)
{
    $GLOBALS['alert_rate_source_log'][] = $message;
}
if (!function_exists(__NAMESPACE__ . '\dsstats_poller_output')) {
    $root = dirname(__DIR__, 2);
    foreach (['/lib/dsstats.php' => 'dsstats_poller_output', '/lib/functions.php' => 'array_rekey'] as $file => $function) {
        $source = file_get_contents($root . $file);
        if (!is_string($source)) {
            throw new \RuntimeException('Unable to read ' . $file);
        }
        eval('namespace ' . __NAMESPACE__ . ';' . test_php_function_source($source, $function));
    }
    // set_error_handler() resolves this name globally.
    if (!function_exists('dsstats_error_handler')) {
        eval('function dsstats_error_handler($errno, $errmsg) { return false; }');
    }
}

const COUNTER_ID = 501;
const GAUGE_ID = 502;

beforeEach(function (): void {
    $this->schema = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these rate source tests were not run.');
    }
    parse_str(str_replace(';', '&', substr($dsn, strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->schema = 'alert_rate_' . bin2hex(random_bytes(6));
    $this->database = DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => is_string($target['host'] ?? null) ? $target['host'] : '127.0.0.1',
        'port' => (int) ($target['port'] ?? 3306),
        'user' => (string) (getenv($prefix . 'USER') ?: 'root'),
        'password' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        'charset' => 'utf8mb4',
    ]);
    $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
    $this->database->executeStatement('USE `' . $this->schema . '`');
    // The poller's own session (lib/database.php:190-221): no strict or zero-date
    // modes, so the shipped zero-date DDL loads on MySQL too, and PHP's zone,
    // as Cacti requires, because the writer formats times with date().
    $this->database->executeStatement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
    $this->database->executeStatement('SET time_zone = ?', [date('P')]);
    $GLOBALS['alert_rate_source_db'] = $this->database;
    $GLOBALS['alert_rate_source_log'] = [];

    $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\s*\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table);
        $this->database->executeStatement(rtrim($create[0], ';'));
    }
    expect(engine('data_source_stats_hourly_last'))->toBe('MEMORY')
        ->and(engine('data_source_stats_hourly_cache'))->toBe('MEMORY');

    foreach (['dsstats_enable' => 'on', 'boost_rrd_update_enable' => 'on', 'boost_redirect' => 'on'] as $name => $value) {
        $this->database->insert('settings', ['name' => $name, 'value' => $value]);
    }
    // A COUNTER on a 300-second step and a GAUGE on a 60-second step.
    foreach ([[COUNTER_ID, 'traffic_in', 2, 300], [GAUGE_ID, 'load_1min', 1, 60]] as [$id, $name, $type, $step]) {
        $this->database->insert('data_template_data', ['local_data_id' => $id, 'rrd_step' => $step, 'name' => $name]);
        $this->database->insert('data_template_rrd', ['local_data_id' => $id, 'data_source_name' => $name, 'data_source_type_id' => $type, 'rrd_maximum' => 'U']);
    }
});

afterEach(function (): void {
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
});

function engine(string $table): string
{
    $create = test()->database->fetchAssociative('SHOW CREATE TABLE ' . $table);
    expect($create)->toBeArray()
        ->and(preg_match('/ENGINE=(\w+)/', (string) end($create), $engine))->toBe(1);

    return strtoupper($engine[1]);
}

/** One poller cycle through the real writer, shaped like process_poller_output()'s array. */
function poll(int $localDataId, string $name, int $time, string $reading): void
{
    $samples = ['/rra/' . $localDataId . '.rrd' => ['local_data_id' => $localDataId, 'times' => [$time => [$name => $reading]]]];
    dsstats_poller_output($samples);
}

test('reads calculated column with boost enabled', function (): void {
    $t0 = time() - 600;
    poll(COUNTER_ID, 'traffic_in', $t0, '1000');
    poll(COUNTER_ID, 'traffic_in', $t0 + 300, '4000');
    poll(GAUGE_ID, 'load_1min', $t0 + 540, '0.75');

    // The writer filled both MEMORY tables while Boost is on.
    expect(array_map('floatval', $this->database->fetchAssociative('SELECT value, calculated FROM data_source_stats_hourly_last WHERE local_data_id = ?', [COUNTER_ID]) ?: []))->toEqual(['value' => 4000.0, 'calculated' => 10.0])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM data_source_stats_hourly_cache WHERE local_data_id = ?', [COUNTER_ID]))->toBe(2);

    $source = new DsstatsRateSource($this->database);
    expect($source->available())->toBeTrue();
    $counter = new SeriesKey(COUNTER_ID, 'traffic_in');
    $gauge = new SeriesKey(GAUGE_ID, 'load_1min');

    // `calculated` (3000 / 300), not the raw reading 4000; time is the sample's.
    expect($source->currentRates([$counter, $gauge]))->toEqual([$counter->id() => new Observation(10.0, $t0 + 300, 300), $gauge->id() => new Observation(0.75, $t0 + 540, 60)])
        ->and($GLOBALS['alert_rate_source_log'])->toBe([]);
});

test('the time does not depend on the reading session time zone', function (): void {
    $t0 = time() - 60;
    poll(GAUGE_ID, 'load_1min', $t0, '2');
    $gauge = new SeriesKey(GAUGE_ID, 'load_1min');

    $this->database->executeStatement("SET time_zone = '+09:00'");

    expect((new DsstatsRateSource($this->database))->currentRates([$gauge]))->toEqual([$gauge->id() => new Observation(2.0, $t0, 60)]);
});

test('no rate is absent never zero', function (): void {
    $t0 = time() - 60;
    // A counter's first cycle has no previous reading, so `calculated` is NULL.
    poll(COUNTER_ID, 'traffic_in', $t0, '1000');
    // 'U' stores NULL for every type.
    poll(GAUGE_ID, 'load_1min', $t0, 'U');
    expect($this->database->fetchOne('SELECT calculated FROM data_source_stats_hourly_last WHERE local_data_id = ?', [COUNTER_ID]))->toBeNull();

    $missing = new SeriesKey(999, 'traffic_in');
    $otherName = new SeriesKey(COUNTER_ID, 'traffic_out');
    $wrongCase = new SeriesKey(GAUGE_ID, 'LOAD_1MIN');

    expect((new DsstatsRateSource($this->database))->currentRates([
        new SeriesKey(COUNTER_ID, 'traffic_in'), new SeriesKey(GAUGE_ID, 'load_1min'), $missing, $otherName, $wrongCase,
    ]))->toBe([]);
});

test('a cache row that disagrees with the last rate has no known time', function (): void {
    $t0 = time() - 120;
    poll(GAUGE_ID, 'load_1min', $t0, '3');
    $gauge = new SeriesKey(GAUGE_ID, 'load_1min');
    $source = new DsstatsRateSource($this->database);
    expect($source->currentRates([$gauge]))->toEqual([$gauge->id() => new Observation(3.0, $t0, 60)]);

    // The writer's cache insert landed and its last-value insert has not yet.
    $this->database->executeStatement(
        'INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (?, ?, FROM_UNIXTIME(?), 4)',
        [GAUGE_ID, 'load_1min', $t0 + 60],
    );
    expect($source->currentRates([$gauge]))->toBe([], 'An old rate must not take a newer sample time.');

    poll(GAUGE_ID, 'load_1min', $t0 + 60, '4');
    expect($source->currentRates([$gauge]))->toEqual([$gauge->id() => new Observation(4.0, $t0 + 60, 60)]);
});

test('unavailable when dsstats is off with boost on', function (): void {
    $this->database->update('settings', ['value' => ''], ['name' => 'dsstats_enable']);
    $source = new DsstatsRateSource($this->database);

    expect($source->available())->toBeFalse();

    // And the writer then stores nothing, so nothing could be read.
    poll(GAUGE_ID, 'load_1min', time(), '1');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM data_source_stats_hourly_last'))->toBe(0);
});

test('a data source with no polling interval has no rate', function (): void {
    // rrd_step 0 gives no freshness window (ADR 0011 decision 4), so it is unknown.
    $noStep = 503;
    $this->database->insert('data_template_data', ['local_data_id' => $noStep, 'rrd_step' => 0, 'name' => 'load_5min']);
    $this->database->insert('data_template_rrd', ['local_data_id' => $noStep, 'data_source_name' => 'load_5min', 'data_source_type_id' => 1, 'rrd_maximum' => 'U']);
    $t0 = time() - 30;
    poll($noStep, 'load_5min', $t0, '1.5');
    poll(GAUGE_ID, 'load_1min', $t0, '0.5');
    expect((float) $this->database->fetchOne('SELECT calculated FROM data_source_stats_hourly_last WHERE local_data_id = ?', [$noStep]))->toEqual(1.5);

    $gauge = new SeriesKey(GAUGE_ID, 'load_1min');
    expect((new DsstatsRateSource($this->database))->currentRates([new SeriesKey($noStep, 'load_5min'), $gauge]))->toEqual([$gauge->id() => new Observation(0.5, $t0, 60)]);
});

test('more data sources than one query takes are all read', function (): void {
    // The adapter reads 500 data sources per query; 1001 needs three.
    $t0 = time() - 30;
    $keys = [];
    $expected = [];
    foreach (array_chunk(range(10_001, 11_001), 250) as $ids) {
        $data = $cache = $last = [];
        foreach ($ids as $id) {
            $data[] = '(' . $id . ', 60, \'bulk\')';
            $cache[] = '(' . $id . ", 'bulk', FROM_UNIXTIME(" . $t0 . '), ' . $id . ')';
            $last[] = '(' . $id . ", 'bulk', " . $id . ', ' . $id . ')';
            $key = new SeriesKey($id, 'bulk');
            $keys[] = $key;
            $expected[$key->id()] = new Observation((float) $id, $t0, 60);
        }
        $this->database->executeStatement('INSERT INTO data_template_data (local_data_id, rrd_step, name) VALUES ' . implode(',', $data));
        $this->database->executeStatement('INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES ' . implode(',', $cache));
        $this->database->executeStatement('INSERT INTO data_source_stats_hourly_last (local_data_id, rrd_name, value, calculated) VALUES ' . implode(',', $last));
    }

    $found = (new DsstatsRateSource($this->database))->currentRates($keys);

    expect($found)->toHaveCount(1001)
        ->toEqual($expected);
});
