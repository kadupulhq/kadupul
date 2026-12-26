<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The alert evaluator with its DBAL stores on MariaDB or MySQL, over the
 * shipped cacti.sql tables in a schema this test owns and drops. Rates are
 * written the way dsstats_poller_output() writes them (lib/dsstats.php
 * :924-940): a cache row with the sample time and the rate, and the last row
 * with the same rate in `calculated`. AlertRateSourceDatabaseTest runs the
 * real writer against the same rate source.
 */

namespace AlertPersistenceDatabaseTest;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\EvaluationReport;
use Kadupul\Alerting\Application\Port\IncidentRepository;
use Kadupul\Alerting\Application\Port\RuleStateStore;
use Kadupul\Alerting\Application\Port\UnusableRuleRecord;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Incident\Incident;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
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
use Kadupul\Tests\Alerting\Fakes\StoredIncidents;
use Symfony\Component\Clock\MockClock;

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// CI installs the application with --no-dev, so autoload-dev does not map the shared test fakes.
$applicationLoader->addPsr4('Kadupul\\Tests\\', dirname(__DIR__) . '/Symfony/');
const TABLES = ['alert_rule', 'alert_rule_state', 'alert_incident', 'alert_notification', 'alert_baseline_sample', 'settings', 'host', 'data_local', 'data_template_data', 'data_template_rrd', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last'];

const NOW = 1_800_000_000;
const STEP = 300;

beforeEach(function (): void {
    $this->schema = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these alert persistence tests were not run.');
    }
    parse_str(str_replace(';', '&', substr($dsn, strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->schema = 'alert_persist_' . bin2hex(random_bytes(6));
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

    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->states = new CountingStates(new DbalRuleStateStore($this->database));
    $this->incidents = new DbalIncidentRepository($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
});

function evaluate(?IncidentRepository $incidents = null, int $batchSize = 100, float $budgetSeconds = 30.0, ?RecordingLogger $logger = null): EvaluationReport
{
    $evaluate = new EvaluateRules(
        new DsstatsRateSource(test()->database),
        new DsstatsBaselineSource(test()->database),
        new DbalRuleRepository(test()->database),
        test()->states,
        $incidents ?? test()->incidents,
        new DbalNotificationQueue(test()->database),
        new DbalEvaluationCursor(test()->database),
        new MockClockAdapter(test()->clock),
        new DbalTransactionRunner(test()->database),
        $logger ?? new RecordingLogger(),
    );

    return $evaluate($batchSize, $budgetSeconds);
}

/** A device, a data source on it and a rule on its traffic_in (gt 90, clear 80). */
function watch(int $ruleId, int $localDataId, int $hostId, int $forCycles = 1): void
{
    if ($hostId > 0 && test()->database->fetchOne('SELECT COUNT(*) FROM host WHERE id = ?', [$hostId]) == 0) {
        test()->database->insert('host', ['id' => $hostId, 'description' => 'device ' . $hostId, 'hostname' => '192.0.2.' . $hostId]);
    }
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => $hostId]);
    test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'rrd_step' => STEP, 'name' => 'ds ' . $localDataId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => 'traffic_in']);
    test()->database->insert('alert_rule', ['id' => $ruleId, 'local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'for_cycles' => $forCycles]);
}

/** One dsstats cycle for the series; a NULL rate is a counter's first cycle after a restart. */
function sample(int $localDataId, int $time, ?float $rate): void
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

function at(int $time): void
{
    test()->clock->sleep($time - test()->clock->now()->getTimestamp());
}

/** @return array<string, int|null>|false */
function stateRow(int $ruleId): array|false
{
    $row = test()->database->fetchAssociative('SELECT incident_open, consecutive_breaches, consecutive_oks, is_unknown, last_observed_at FROM alert_rule_state WHERE rule_id = ?', [$ruleId]);

    return $row === false ? false : array_map(static fn(mixed $value): ?int => $value === null ? null : (int) $value, $row);
}

/** @return list<string> the kind of each queued notification, oldest first */
function notifications(): array
{
    return array_map('strval', test()->database->fetchFirstColumn('SELECT kind FROM alert_notification ORDER BY id'));
}

test('state and incident written in one transaction', function (): void {
    watch(1, 101, 10, forCycles: 2);
    $this->states->save(1, new RuleState(false, 1, 0, false, NOW - STEP));
    $before = stateRow(1);
    sample(101, NOW, 95.0);

    expect(fn() => evaluate(new FailingIncidents($this->incidents)))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('injected failure after the incident insert');
    }, message: 'The injected incident failure was not reported.');

    expect($before)->toBe(['incident_open' => 0, 'consecutive_breaches' => 1, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW - STEP])
        ->and(stateRow(1))->toBe($before, 'The state saved before the incident insert was rolled back with it.')
        ->and(StoredIncidents::forRule($this->database, 1))->toBe([], 'The incident insert was rolled back.')
        ->and($this->database->isTransactionActive())->toBeFalse();

    // The same observation is still new, so the retry opens the incident.
    // InnoDB does not return the rolled-back insert's auto-increment id.
    evaluate();
    $incidents = StoredIncidents::forRule($this->database, 1);
    expect($incidents)->toHaveCount(1)
        ->and([$incidents[0]->status, $incidents[0]->openedAt])->toBe([IncidentStatus::Open, NOW])
        ->and(stateRow(1))->toBe(['incident_open' => 1, 'consecutive_breaches' => 2, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW]);
});

test('a failed recovery write keeps the incident open', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    sample(101, NOW + STEP, 50.0);
    at(NOW + STEP);
    $open = stateRow(1);

    expect(fn() => evaluate(new FailingIncidents($this->incidents)))->toThrow(\RuntimeException::class, message: 'The injected incident failure was not reported.');

    expect(stateRow(1))->toBe($open)
        ->and(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Open, NOW)]);
});

test('the runner leaves a callers transaction to the caller', function (): void {
    $runner = new DbalTransactionRunner($this->database);
    foreach ([5, 6, 7] as $rule) {
        watch($rule, 100 + $rule, 10);
    }
    $this->database->beginTransaction();
    $this->incidents->open(5, 100);
    try {
        $runner->run(function (): void {
            $this->incidents->open(6, 100);
            throw new \RuntimeException('inner failure');
        });
    } catch (\RuntimeException) {
    }
    $runner->run(function (): void {
        $this->incidents->open(7, 100);
    });

    expect($this->database->isTransactionActive())->toBeTrue()
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT rule_id FROM alert_incident ORDER BY rule_id')))->toBe(['5', '7']);
    $this->database->rollBack();
    expect((string) $this->database->fetchOne('SELECT COUNT(*) FROM alert_incident'))->toBe('0');
});

test('memory table reset produces unknown not recovery', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    expect($this->states->saves)->toBe(1);

    // A database restart empties both MEMORY tables.
    $this->database->executeStatement('DELETE FROM data_source_stats_hourly_last');
    $this->database->executeStatement('DELETE FROM data_source_stats_hourly_cache');
    at(NOW + STEP);
    $report = evaluate();

    expect($report->inactiveReason)->toBeNull('Empty tables are unknown, not an unavailable source.')
        ->and(stateRow(1))->toBe(['incident_open' => 1, 'consecutive_breaches' => 1, 'consecutive_oks' => 0, 'is_unknown' => 1, 'last_observed_at' => NOW])
        ->and($this->states->saves)->toBe(2);

    // A counter's first cycle after the restart has no rate yet.
    sample(101, NOW + 2 * STEP, null);
    at(NOW + 2 * STEP);
    evaluate();
    evaluate();
    expect($this->states->saves)->toBe(2, 'Staying unknown, also across reloads, writes nothing.')
        ->and(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Open, NOW)], 'No recovery during the gap.')
        ->and(notifications())->toBe(['opened'], 'Nothing is queued during the gap.');

    // The second cycle has a rate again; only a real ok recovers.
    sample(101, NOW + 3 * STEP, 50.0);
    at(NOW + 3 * STEP);
    evaluate();
    expect(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Closed, NOW, NOW + 3 * STEP)])
        ->and(stateRow(1))->toBe(['incident_open' => 0, 'consecutive_breaches' => 0, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW + 3 * STEP]);
});

test('deleted data source closes incident as orphaned without notification', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 10);
    sample(101, NOW, 95.0);
    sample(102, NOW, 95.0);
    evaluate();

    // What api_data_source_remove() deletes for the data source.
    foreach (['data_local' => 'id', 'data_template_data' => 'local_data_id', 'data_template_rrd' => 'local_data_id', 'data_source_stats_hourly_cache' => 'local_data_id', 'data_source_stats_hourly_last' => 'local_data_id'] as $table => $column) {
        $this->database->executeStatement('DELETE FROM ' . $table . ' WHERE ' . $column . ' = 101');
    }
    at(NOW + 60);
    $report = evaluate();

    expect($report->orphaned)->toBe(1)
        ->and(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Orphaned, NOW, NOW + 60)])
        ->and(stateRow(1))->toBeFalse('The orphaned rule starts again from no state.')
        ->and(notifications())->toBe(['opened', 'opened'], 'An orphaned incident queues no notification.')
        ->and(StoredIncidents::forRule($this->database, 2))->toEqual([new Incident(2, 2, IncidentStatus::Open, NOW)], 'Other rules are untouched.');

    at(NOW + STEP);
    $again = evaluate();
    expect($again->orphaned)->toBe(0, 'An orphan is handled once.')
        ->and(StoredIncidents::forRule($this->database, 1))->toHaveCount(1)
        ->and(stateRow(1))->toBeFalse();
});

test('removed devices rrd names and rules orphan their incidents', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 11);
    watch(3, 103, 12);
    watch(4, 104, 13);
    watch(5, 105, 0);
    watch(6, 106, 14);
    foreach ([101, 102, 103, 104, 105, 106] as $id) {
        sample($id, NOW, 95.0);
    }
    evaluate();
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_incident WHERE active_rule_id IS NOT NULL'))->toBe(6);

    $this->database->executeStatement('DELETE FROM host WHERE id = 10');
    $this->database->executeStatement("UPDATE host SET deleted = 'on' WHERE id = 11");
    $this->database->executeStatement("UPDATE data_template_rrd SET data_source_name = 'traffic_out' WHERE local_data_id = 103");
    $this->database->executeStatement('DELETE FROM alert_rule WHERE id = 4');
    // The column's collation ignores case; the rule names one exact series.
    $this->database->executeStatement("UPDATE data_template_rrd SET data_source_name = 'TRAFFIC_IN' WHERE local_data_id = 106");
    at(NOW + 60);
    $report = evaluate();

    expect($report->orphaned)->toBe(5);
    foreach ([1, 2, 3, 4, 6] as $rule) {
        expect(array_map(static fn(Incident $incident): IncidentStatus => $incident->status, StoredIncidents::forRule($this->database, $rule)))->toBe([IncidentStatus::Orphaned], 'rule ' . $rule)
            ->and(stateRow($rule))->toBeFalse('rule ' . $rule);
    }

    // The device's data sources were kept and their last rates are still
    // fresh, but a rule whose series is gone is not evaluated again.
    at(NOW + 120);
    expect(evaluate()->orphaned)->toBe(0);
    foreach ([1, 2, 3, 6] as $rule) {
        expect(StoredIncidents::forRule($this->database, $rule))->toHaveCount(1, 'rule ' . $rule)
            ->and(stateRow($rule))->toBeFalse('rule ' . $rule);
    }
    expect(StoredIncidents::forRule($this->database, 5)[0]->status)->toBe(IncidentStatus::Open, 'A data source with no device is not an orphan.')
        ->and(notifications())->toBe(array_fill(0, 6, 'opened'), 'Only the six openings were queued.');
});

test('a disabled device keeps its incident open and unknown for as long as it lasts', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    $this->database->executeStatement("UPDATE host SET disabled = 'on' WHERE id = 10");

    // The poller stops sampling a disabled device, so its rate goes stale.
    foreach ([3 * STEP, 86_400, 30 * 86_400] as $later) {
        at(NOW + $later);
        $report = evaluate();
        expect($report->orphaned)->toBe(0);
    }

    expect(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Open, NOW)])
        ->and(stateRow(1)['is_unknown'])->toBe(1)
        ->and($this->states->saves)->toBe(2, 'Opened once, became unknown once, then nothing.');
});

test('counters saturate within the column', function (): void {
    watch(1, 101, 10);
    $this->states->save(1, new RuleState(true, RuleState::COUNTER_LIMIT, 0, false, NOW - STEP));
    $this->database->insert('alert_incident', ['rule_id' => 1, 'status' => 'open', 'active_rule_id' => 1, 'opened_at' => NOW - STEP, 'local_data_id' => 101, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
    sample(101, NOW, 95.0);

    evaluate();

    expect(stateRow(1)['consecutive_breaches'])->toBe(RuleState::COUNTER_LIMIT)
        ->and(stateRow(1)['last_observed_at'])->toBe(NOW);
});

test('an unreadable state row skips only its rule across a cursor wrap', function (): void {
    foreach ([1, 2, 3, 4, 5] as $rule) {
        watch($rule, 100 + $rule, 10);
        sample(100 + $rule, NOW, 95.0);
    }
    // An ok run on a closed rule: no verdict sequence writes this.
    $this->database->insert('alert_rule_state', ['rule_id' => 3, 'incident_open' => 0, 'consecutive_oks' => 2, 'last_observed_at' => NOW - STEP]);
    $bad = stateRow(3);
    $logger = new RecordingLogger();
    $cursor = new DbalEvaluationCursor($this->database);

    $runs = [];
    foreach (range(1, 4) as $run) {
        // A zero budget runs one batch of two per call.
        $report = evaluate(batchSize: 2, budgetSeconds: 0.0, logger: $logger);
        $runs[] = [$report->evaluated, $report->failed, $cursor->position()];
    }

    expect($runs)->toBe([[2, 0, 2], [1, 1, 4], [1, 0, 0], [0, 0, 2]], 'The cursor passes rule 3 and wraps to rules 1 and 2.');
    foreach ([1, 2, 4, 5] as $rule) {
        expect(StoredIncidents::forRule($this->database, $rule))->toEqual([new Incident($rule < 3 ? $rule : $rule - 1, $rule, IncidentStatus::Open, NOW)], 'rule ' . $rule);
    }
    expect(StoredIncidents::forRule($this->database, 3))->toBe([])
        ->and(stateRow(3))->toBe($bad, 'The unreadable row is left for an operator.')
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['context']['rule'])->toBe(3)
        ->and($logger->records[0]['context']['reason'])->toContain('alert_rule_state 3')
        ->and($this->database->isTransactionActive())->toBeFalse();
});

test('an incident that disagrees with the state skips only that rule', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 10);
    // Rule 1 has an open incident, but no state row says so.
    $this->database->insert('alert_incident', ['rule_id' => 1, 'status' => 'open', 'active_rule_id' => 1, 'opened_at' => NOW - STEP, 'local_data_id' => 101, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
    sample(101, NOW, 95.0);
    sample(102, NOW, 95.0);
    $logger = new RecordingLogger();

    $report = evaluate(logger: $logger);

    expect([$report->evaluated, $report->failed])->toBe([1, 1])
        ->and(stateRow(1))->toBeFalse('The state save was rolled back with the refused insert.')
        ->and(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Open, NOW - STEP)])
        ->and(StoredIncidents::forRule($this->database, 2)[0]->status)->toBe(IncidentStatus::Open)
        ->and($logger->records[0]['context']['rule'])->toBe(1)
        ->and((new DbalEvaluationCursor($this->database))->position())->toBe(0)
        ->and($this->database->isTransactionActive())->toBeFalse();

    expect(evaluate()->failed)->toBe(1, 'It stays skipped until the rows agree.');
});

test('more orphans than a batch are ended over several runs', function (): void {
    foreach ([1, 2, 3, 4, 5, 9] as $rule) {
        watch($rule, 100 + $rule, 10);
        sample(100 + $rule, NOW, 95.0);
    }
    evaluate();
    $this->database->executeStatement('DELETE FROM data_local WHERE id IN (101, 102, 103, 104, 105)');

    $runs = [];
    foreach (range(1, 4) as $run) {
        at(NOW + $run * STEP);
        sample(109, NOW + $run * STEP, 95.0);
        $report = evaluate(batchSize: 2);
        $runs[] = [$report->orphaned, $report->evaluated];
    }

    expect($runs)->toBe([[2, 1], [2, 1], [1, 1], [0, 1]], 'At most a batch of orphans per run, and rule 9 is evaluated every run.');
    foreach ([1, 2, 3, 4, 5] as $rule) {
        expect(array_map(static fn(Incident $incident): IncidentStatus => $incident->status, StoredIncidents::forRule($this->database, $rule)))->toBe([IncidentStatus::Orphaned], 'rule ' . $rule)
            ->and(stateRow($rule))->toBeFalse('rule ' . $rule);
    }
    expect(StoredIncidents::forRule($this->database, 9)[0]->status)->toBe(IncidentStatus::Open)
        ->and(notifications())->toBe(array_fill(0, 6, 'opened'), 'Only the six openings were queued.');
});

test('an orphan with an unreadable state row is removed', function (): void {
    watch(1, 101, 10);
    $this->database->insert('alert_incident', ['rule_id' => 1, 'status' => 'open', 'active_rule_id' => 1, 'opened_at' => NOW - STEP, 'local_data_id' => 101, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
    $this->database->insert('alert_rule_state', ['rule_id' => 1, 'incident_open' => 2, 'last_observed_at' => NOW - STEP]);
    $this->database->executeStatement('DELETE FROM data_local WHERE id = 101');

    $report = evaluate();

    expect([$report->orphaned, $report->failed])->toBe([1, 0])
        ->and(stateRow(1))->toBeFalse()
        ->and(StoredIncidents::forRule($this->database, 1))->toEqual([new Incident(1, 1, IncidentStatus::Orphaned, NOW - STEP, NOW)])
        ->and(evaluate()->orphaned)->toBe(0);
});

/** Counts saves, so a test can tell an unchanged state from a rewritten one. */
final class CountingStates implements RuleStateStore
{
    public int $saves = 0;

    public function __construct(private readonly RuleStateStore $inner) {}

    public function load(array $ruleIds): array
    {
        return $this->inner->load($ruleIds);
    }

    public function lock(int $ruleId): RuleState|UnusableRuleRecord|null
    {
        return $this->inner->lock($ruleId);
    }

    public function save(int $ruleId, RuleState $state): void
    {
        ++$this->saves;
        $this->inner->save($ruleId, $state);
    }

    public function delete(array $ruleIds): void
    {
        $this->inner->delete($ruleIds);
    }
}

/** Writes the incident row, then fails, as a lost connection after the insert would. */
final readonly class FailingIncidents implements IncidentRepository
{
    public function __construct(private IncidentRepository $inner) {}

    public function open(int $ruleId, int $observedAt): int
    {
        $this->inner->open($ruleId, $observedAt);
        throw new \RuntimeException('injected failure after the incident insert');
    }

    public function close(int $ruleId, int $observedAt): int
    {
        $this->inner->close($ruleId, $observedAt);
        throw new \RuntimeException('injected failure after the incident update');
    }

    public function orphan(array $ruleIds, int $at): int
    {
        return $this->inner->orphan($ruleIds, $at);
    }
}
