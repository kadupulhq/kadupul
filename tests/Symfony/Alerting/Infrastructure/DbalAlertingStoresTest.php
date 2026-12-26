<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Infrastructure\DbalAlertingStores;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\NotificationMail;
use Kadupul\Alerting\Application\Port\NotificationContent;
use Kadupul\Alerting\Application\Port\RunLock;
use Kadupul\Alerting\Application\Port\UnusableRuleRecord;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Incident\Incident;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Domain\Rule\BaselineDirection;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Alerting\Infrastructure\Dbal\DbalEvaluationCursor;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalNotificationQueue;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRunLock;
use Kadupul\Alerting\Infrastructure\Dbal\DbalTransactionRunner;
use Kadupul\Alerting\Infrastructure\Dbal\RuleRevision;
use Kadupul\Alerting\Infrastructure\Dbal\StoredAlertingRowUnreadable;
use Kadupul\Alerting\Infrastructure\Dbal\StoredValue;
use Kadupul\Tests\Alerting\Fakes\StoredIncidents;

// The alerting stores' SQL on SQLite, which runs the same statements. The
// shipped InnoDB tables, the engine's transactions and the evaluator against
// them are covered by tests/integration/AlertPersistenceDatabaseTest.php.

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        "CREATE TABLE alert_rule (id INTEGER PRIMARY KEY, local_data_id INT NOT NULL, rrd_name BLOB NOT NULL, kind TEXT NOT NULL DEFAULT 'threshold', comparator TEXT NULL, trigger_threshold REAL NULL, clear_threshold REAL NULL, baseline_direction TEXT NULL, baseline_deviations REAL NULL, baseline_clear_deviations REAL NULL, baseline_floor REAL NULL, baseline_min_samples INT NULL, for_cycles INT NOT NULL DEFAULT 1, owner_id INT NOT NULL DEFAULT 0)",
        'CREATE TABLE alert_rule_state (rule_id INTEGER PRIMARY KEY, incident_open INT NOT NULL DEFAULT 0, consecutive_breaches INT NOT NULL DEFAULT 0, consecutive_oks INT NOT NULL DEFAULT 0, is_unknown INT NOT NULL DEFAULT 0, last_observed_at INT NULL)',
        "CREATE TABLE alert_incident (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL, status TEXT NOT NULL, active_rule_id INT NULL UNIQUE, opened_at INT NOT NULL, acknowledged_at INT NULL, acknowledged_by INT NULL, ended_at INT NULL, local_data_id INT NOT NULL DEFAULT 0, rrd_name BLOB NOT NULL DEFAULT '', rule_kind TEXT NOT NULL DEFAULT 'threshold')",
        'CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INT NOT NULL DEFAULT 0)',
        "CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT NOT NULL DEFAULT '', snmp_community TEXT NULL, deleted TEXT NOT NULL DEFAULT '', disabled TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE alert_notification (id INTEGER PRIMARY KEY AUTOINCREMENT, incident_id INT NOT NULL, kind TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', attempts INT NOT NULL DEFAULT 0, queued_at INT NOT NULL, next_attempt_at INT NOT NULL, sent_at INT NULL, last_error TEXT NOT NULL DEFAULT '', observed_value REAL NOT NULL, threshold REAL NOT NULL)",
        'CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INT NOT NULL, data_source_name TEXT NOT NULL)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)',
    ] as $ddl) {
        $this->database->executeStatement($ddl);
    }
});

function addRule(int $id, int $localDataId, string $rrdName = 'traffic_in', string $comparator = 'gt', int $forCycles = 2): void
{
    test()->database->insert('alert_rule', ['id' => $id, 'local_data_id' => $localDataId, 'rrd_name' => $rrdName, 'comparator' => $comparator, 'trigger_threshold' => 90.5, 'clear_threshold' => 80, 'for_cycles' => $forCycles]);
}

function addSeries(int $localDataId, int $hostId, string $rrdName = 'traffic_in'): void
{
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => $hostId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => $rrdName]);
}

test('rules are read in id order after the cursor', function (): void {
    addRule(9, 109, 'traffic_out', 'ge', 3);
    addRule(4, 104);
    addRule(2, 102);
    addRule(6, 106);
    addSeries(109, 0, 'traffic_out');
    addSeries(104, 0);
    addSeries(102, 0);
    // Rule 6's data source is gone: it is never evaluated again.
    $rules = new DbalRuleRepository($this->database);

    expect($rules->batchAfter(2, 10))->toEqual([
        new AlertRule(4, new SeriesKey(104, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.5, 80.0, 2)),
        new AlertRule(9, new SeriesKey(109, 'traffic_out'), new ThresholdRule(Comparator::GreaterOrEqual, 90.5, 80.0, 3)),
    ])
        ->and(array_map(static fn(AlertRule $rule): int => $rule->id, $rules->batchAfter(0, 1)))->toBe([2])
        ->and($rules->batchAfter(9, 10))->toBe([]);
});

dataset('unreadable rules', function (): iterable {
    yield 'unknown comparator' => ['comparator', 'gte'];
    yield 'empty data source name' => ['rrd_name', ''];
    yield 'zero for_cycles' => ['for_cycles', 0];
    yield 'clear on the breaching side' => ['clear_threshold', 95];
    yield 'text threshold' => ['trigger_threshold', 'high'];
});

test('a rule the form cannot write is reported', function (string $column, mixed $value): void {
    addRule(3, 103);
    addSeries(103, 0, $column === 'rrd_name' ? '' : 'traffic_in');
    $this->database->update('alert_rule', [$column => $value], ['id' => 3]);
    addRule(4, 104);
    addSeries(104, 0);

    // The unreadable row stands in its place; it does not hide rule 4.
    [$unusable, $next] = (new DbalRuleRepository($this->database))->batchAfter(0, 10);

    expect($unusable)->toBeInstanceOf(UnusableRuleRecord::class)
        ->and($unusable->ruleId)->toBe(3)
        ->and($unusable->reason)->toContain('alert_rule 3')
        ->and($next)->toBeInstanceOf(AlertRule::class)
        ->and($next->id)->toBe(4);
})->with('unreadable rules');

function addBaselineRule(int $id, int $localDataId): void
{
    test()->database->insert('alert_rule', ['id' => $id, 'local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'kind' => 'baseline', 'baseline_direction' => 'above', 'baseline_deviations' => 3.0, 'baseline_clear_deviations' => 2.5, 'baseline_floor' => 0.25, 'baseline_min_samples' => 5, 'for_cycles' => 2]);
}

test('a baseline rule is read with its parameters', function (): void {
    addBaselineRule(4, 104);
    addRule(5, 105);
    addSeries(104, 0);
    addSeries(105, 0);

    expect((new DbalRuleRepository($this->database))->batchAfter(0, 10))->toEqual([
        new AlertRule(4, new SeriesKey(104, 'traffic_in'), new BaselineRule(3.0, 2.5, 0.25, 2, BaselineDirection::Above, 5)),
        new AlertRule(5, new SeriesKey(105, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.5, 80.0, 2)),
    ]);
});

dataset('unreadable baseline rules', function (): iterable {
    yield 'unknown kind' => [['kind' => 'Baseline']];
    yield 'unknown direction' => [['baseline_direction' => 'up']];
    yield 'missing direction' => [['baseline_direction' => null]];
    yield 'missing multiplier' => [['baseline_deviations' => null]];
    yield 'text multiplier' => [['baseline_deviations' => 'wide']];
    yield 'clear wider than trigger' => [['baseline_clear_deviations' => 4.0]];
    yield 'zero floor' => [['baseline_floor' => 0]];
    yield 'missing minimum samples' => [['baseline_min_samples' => null]];
    yield 'one sample' => [['baseline_min_samples' => 1]];
    yield 'more samples than the history kept' => [['baseline_min_samples' => 9]];
    yield 'a threshold column as well' => [['comparator' => 'gt']];
    yield 'a threshold rule with a baseline column' => [['kind' => 'threshold', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80]];
    yield 'a threshold rule without its thresholds' => [['kind' => 'threshold', 'baseline_direction' => null, 'baseline_deviations' => null, 'baseline_clear_deviations' => null, 'baseline_floor' => null, 'baseline_min_samples' => null]];
});

test('an unreadable baseline rule is quarantined not fatal', function (array $columns): void {
    addBaselineRule(3, 103);
    addSeries(103, 0);
    $this->database->update('alert_rule', $columns, ['id' => 3]);
    addBaselineRule(4, 104);
    addSeries(104, 0);

    [$unusable, $next] = (new DbalRuleRepository($this->database))->batchAfter(0, 10);

    expect($unusable)->toBeInstanceOf(UnusableRuleRecord::class)
        ->and($unusable->ruleId)->toBe(3)
        ->and($unusable->reason)->toContain('alert_rule 3')
        ->and($next)->toBeInstanceOf(AlertRule::class)
        ->and($next->condition)->toBeInstanceOf(BaselineRule::class);
})->with('unreadable baseline rules');

test('orphans are rules with a gone series and something to end', function (): void {
    $this->database->insert('host', ['id' => 50]);
    $this->database->insert('host', ['id' => 51, 'deleted' => 'on']);
    $this->database->insert('host', ['id' => 52, 'disabled' => 'on']);
    addSeries(101, 50);
    addSeries(102, 51);
    addSeries(103, 52);
    addSeries(104, 0);
    addSeries(105, 53);
    addSeries(106, 50, 'traffic_out');
    addSeries(108, 50);
    $cases = [
        1 => 101, // exists
        2 => 102, // device marked deleted on a remote collector
        3 => 103, // device disabled: not an orphan
        4 => 104, // no device (host_id 0): not an orphan
        5 => 105, // device row gone
        6 => 106, // data source no longer has traffic_in
        7 => 107, // data source gone
        8 => 108, // gone, but nothing stored to end
    ];
    foreach ($cases as $rule => $localDataId) {
        addRule($rule, $localDataId, $localDataId === 108 ? 'missing' : 'traffic_in');
        if ($rule !== 8) {
            $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'last_observed_at' => 100]);
        }
    }
    // Deleted rules: one with state, one with an active incident, one with only an ended incident.
    $this->database->insert('alert_rule_state', ['rule_id' => 20]);
    $this->database->insert('alert_incident', ['rule_id' => 21, 'status' => 'open', 'active_rule_id' => 21, 'opened_at' => 100]);
    $this->database->insert('alert_incident', ['rule_id' => 22, 'status' => 'closed', 'opened_at' => 100, 'ended_at' => 200]);
    // An orphan whose only stored thing is its active incident.
    addRule(30, 130);
    $this->database->insert('alert_incident', ['rule_id' => 30, 'status' => 'acknowledged', 'active_rule_id' => 30, 'opened_at' => 100, 'acknowledged_at' => 110, 'acknowledged_by' => 1]);

    $rules = new DbalRuleRepository($this->database);
    expect($rules->orphanedRuleIds(10))->toBe([2, 5, 6, 7, 20, 21, 30])
        ->and($rules->orphanedRuleIds(3))->toBe([2, 5, 6], 'The limit takes the lowest ids.');
});

test('the data source name must match exactly', function (): void {
    addSeries(101, 0, 'Traffic_In');
    addRule(1, 101);
    $this->database->insert('alert_rule_state', ['rule_id' => 1]);

    expect((new DbalRuleRepository($this->database))->orphanedRuleIds(10))->toBe([1]);
});

test('every state field survives a reload', function (): void {
    $store = new DbalRuleStateStore($this->database);
    $states = [
        1 => new RuleState(true, 3, 0, true, 1_800_000_000),
        2 => new RuleState(true, 0, 2, false, 1_800_000_060),
        3 => new RuleState(false, RuleState::COUNTER_LIMIT, 0, false, 5),
        4 => new RuleState(),
    ];
    foreach ($states as $id => $state) {
        $store->save($id, $state);
    }
    $store->save(1, $states[1]);

    expect($store->load([4, 3, 2, 1, 1, 99]))->toEqual($states)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_rule_state'))->toBe(4);

    $store->delete([2]);
    expect(array_keys($store->load([1, 2, 3, 4])))->toBe([1, 3, 4]);
    $store->delete([]);
    $store->delete([3, 4, 3, 99]);
    expect(array_keys($store->load([1, 2, 3, 4])))->toBe([1])
        ->and($store->load([]))->toBe([]);
});

test('states are read in chunks', function (): void {
    $store = new DbalRuleStateStore($this->database);
    foreach (range(1, 1001) as $id) {
        $store->save($id, new RuleState(false, 1, 0, false, $id));
    }

    $loaded = $store->load(range(1, 1001));

    expect($loaded)->toHaveCount(1001)
        ->and($loaded[1001]->lastObservedAt())->toBe(1001);
});

dataset('impossible state rows', function (): iterable {
    yield 'closed with an ok run' => [['incident_open' => 0, 'consecutive_oks' => 2, 'last_observed_at' => 100]];
    yield 'unknown while closed' => [['is_unknown' => 1, 'last_observed_at' => 100]];
    yield 'negative count' => [['incident_open' => 1, 'consecutive_breaches' => -1, 'last_observed_at' => 100]];
    yield 'flag of 2' => [['incident_open' => 2, 'last_observed_at' => 100]];
    yield 'open with no observation' => [['incident_open' => 1, 'consecutive_breaches' => 1]];
    yield 'text count' => [['consecutive_breaches' => 'x1', 'last_observed_at' => 100]];
});

test('a state row no verdict sequence can reach is reported', function (array $row): void {
    $this->database->insert('alert_rule_state', ['rule_id' => 7] + $row);
    $store = new DbalRuleStateStore($this->database);
    $store->save(8, new RuleState(false, 1, 0, false, 100));

    $loaded = $store->load([7, 8]);

    expect($loaded[7])->toBeInstanceOf(UnusableRuleRecord::class)
        ->and($loaded[7]->ruleId)->toBe(7)
        ->and($loaded[7]->reason)->toContain('alert_rule_state 7')
        ->and($loaded[8])->toEqual(new RuleState(false, 1, 0, false, 100), 'One unreadable row does not hide the others.');

    // Deleting does not read the row, so an unreadable one goes too.
    $store->delete([7]);
    expect(array_keys($store->load([7, 8])))->toBe([8]);
})->with('impossible state rows');

test('incidents open close and orphan the active incident only', function (): void {
    $incidents = new DbalIncidentRepository($this->database);
    addRule(1, 101);

    $incidents->open(1, 100);
    $incidents->close(1, 200);
    $incidents->open(1, 300);
    expect($incidents->orphan([1], 400))->toBe(1)
        ->and($incidents->orphan([1], 500))->toBe(0, 'An ended incident is not ended again.')
        ->and($incidents->orphan([2], 500))->toBe(0)
        ->and($incidents->orphan([], 500))->toBe(0);

    expect(StoredIncidents::forRule($this->database, 1))->toEqual([
        new Incident(1, 1, IncidentStatus::Closed, 100, 200),
        new Incident(2, 1, IncidentStatus::Orphaned, 300, 400),
    ]);
});

test('a second active incident or a close with none fails', function (): void {
    $incidents = new DbalIncidentRepository($this->database);
    addRule(1, 101);
    $incidents->open(1, 100);

    try {
        $incidents->open(1, 200);
        $this->fail('A second active incident was opened.');
    } catch (UnusableRuleRecord $e) {
        expect($e->ruleId)->toBe(1)
            ->and($e->reason)->toContain('already has an open or acknowledged incident');
    }
    expect(fn() => $incidents->close(2, 300))->toThrow(function (UnusableRuleRecord $e): void {
        expect([$e->ruleId, $e->reason])->toBe([2, 'it recovered, but it has no open or acknowledged incident to close.']);
    }, message: 'A recovery closed an incident that does not exist.');
});

test('orphaning ends every active incident of the rules in one call', function (): void {
    $incidents = new DbalIncidentRepository($this->database);
    foreach ([1, 2, 3] as $rule) {
        addRule($rule, 100 + $rule);
        $incidents->open($rule, 100);
    }

    expect($incidents->orphan([1, 3, 3, 9], 400))->toBe(2);

    expect(StoredIncidents::forRule($this->database, 1)[0]->status)->toBe(IncidentStatus::Orphaned)
        ->and(StoredIncidents::forRule($this->database, 2)[0]->status)->toBe(IncidentStatus::Open)
        ->and(StoredIncidents::forRule($this->database, 3)[0]->status)->toBe(IncidentStatus::Orphaned);
});

test('an acknowledged incident closes and keeps its acknowledgement', function (): void {
    $this->database->insert('alert_incident', ['rule_id' => 4, 'status' => 'acknowledged', 'active_rule_id' => 4, 'opened_at' => 100, 'acknowledged_at' => 110, 'acknowledged_by' => 3]);
    $incidents = new DbalIncidentRepository($this->database);

    $incidents->close(4, 200);

    expect(StoredIncidents::forRule($this->database, 4))->toEqual([new Incident(1, 4, IncidentStatus::Closed, 100, 200, 110, 3)]);
});

dataset('unreadable incidents', function (): iterable {
    yield 'unknown status' => [['status' => 'resolved', 'active_rule_id' => null, 'ended_at' => 200]];
    yield 'ended but still active' => [['status' => 'closed', 'active_rule_id' => 5, 'ended_at' => 200]];
    yield 'open but not active' => [['status' => 'open', 'active_rule_id' => null]];
    yield 'closed with no end' => [['status' => 'closed', 'active_rule_id' => null]];
});

test('an incident row the lifecycle cannot reach is reported', function (array $row): void {
    $this->database->insert('alert_incident', $row + ['rule_id' => 5, 'opened_at' => 100]);

    $this->expectException(StoredAlertingRowUnreadable::class);
    $this->expectExceptionMessage('alert_incident 1');
    StoredIncidents::forRule($this->database, 5);
})->with('unreadable incidents');

test('the cursor is a setting written only when it moves', function (): void {
    $cursor = new DbalEvaluationCursor($this->database);
    expect($cursor->position())->toBe(0);

    $cursor->moveTo(0);
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'alerting_evaluation_cursor'"))->toBeFalse('Moving to where it is writes nothing.');

    $cursor->moveTo(42);
    expect($cursor->position())->toBe(42);
    $cursor->moveTo(0);
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'alerting_evaluation_cursor'"))->toBe('0');

    $this->expectException(\InvalidArgumentException::class);
    $cursor->moveTo(-1);
});

test('a cursor setting that is not an id is reported', function (): void {
    foreach (['abc', '-5', '07'] as $value) {
        $this->database->executeStatement("REPLACE INTO settings (name, value) VALUES ('alerting_evaluation_cursor', ?)", [$value]);
        expect(fn() => (new DbalEvaluationCursor($this->database))->position())->toThrow(function (StoredAlertingRowUnreadable $e): void {
            expect($e->getMessage())->toContain('alerting_evaluation_cursor');
        }, message: 'Accepted cursor ' . $value);
    }
});

test('the runner commits or rolls back the whole work', function (): void {
    $runner = new DbalTransactionRunner($this->database);
    $store = new DbalRuleStateStore($this->database);

    $runner->run(static function () use ($store): void {
        $store->save(1, new RuleState(false, 1, 0, false, 100));
    });
    expect(fn() => $runner->run(static function () use ($store): void {
        $store->save(2, new RuleState(false, 1, 0, false, 100));
        throw new \RuntimeException('incident write failed');
    }))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('incident write failed');
    }, message: 'The failure was not rethrown.');

    expect(array_keys($store->load([1, 2])))->toBe([1])
        ->and($this->database->isTransactionActive())->toBeFalse();
});

test('the runner leaves a callers transaction to the caller', function (): void {
    $runner = new DbalTransactionRunner($this->database);
    $store = new DbalRuleStateStore($this->database);

    $this->database->beginTransaction();
    $store->save(1, new RuleState(false, 1, 0, false, 100));
    $runner->run(static function () use ($store): void {
        $store->save(2, new RuleState(false, 1, 0, false, 100));
    });
    try {
        $runner->run(static function () use ($store): void {
            $store->save(3, new RuleState(false, 1, 0, false, 100));
            throw new \RuntimeException('failed');
        });
    } catch (\RuntimeException) {
    }
    expect($this->database->isTransactionActive())->toBeTrue('The runner did not commit or end the caller\'s transaction.')
        ->and(array_keys($store->load([1, 2, 3])))->toBe([1, 2]);
    $this->database->rollBack();

    expect($store->load([1, 2, 3]))->toBe([]);
});

test('stored values are read only in their canonical form', function (): void {
    expect(StoredValue::int('12', 'r', 'c'))->toBe(12)
        ->and(StoredValue::int(-3, 'r', 'c'))->toBe(-3)
        ->and(StoredValue::float('1.5', 'r', 'c'))->toBe(1.5)
        ->and(StoredValue::float(2, 'r', 'c'))->toBe(2.0)
        ->and(StoredValue::nullableInt(null, 'r', 'c'))->toBeNull();
    foreach (['', ' 1', '1.0', '01', '99999999999999999999', null, 1.0] as $value) {
        expect(fn() => StoredValue::int($value, 'r', 'c'))->toThrow(StoredAlertingRowUnreadable::class, message: 'Accepted ' . var_export($value, true));
    }
    $this->expectException(StoredAlertingRowUnreadable::class);
    StoredValue::float('x', 'r', 'c');
});

test('an incident records the series its rule watched when it opened', function (): void {
    $incidents = new DbalIncidentRepository($this->database);
    addRule(6, 106, 'traffic_out');
    $opened = $incidents->open(6, 100);
    // Moving the rule later does not move the incident.
    $this->database->update('alert_rule', ['local_data_id' => 999, 'rrd_name' => 'other'], ['id' => 6]);
    expect(array_map('strval', $this->database->fetchNumeric('SELECT local_data_id, rrd_name FROM alert_incident WHERE id = ?', [$opened]) ?: []))->toBe(['106', 'traffic_out']);

    expect(fn() => $incidents->open(77, 100))->toThrow(function (\RuntimeException $refused): void {
        expect($refused->getMessage())->toBe('Alert rule 77 disappeared while its incident was being opened.');
    }, message: 'An incident opened for a rule that does not exist.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_incident'))->toBe(1);
});

test('open and close return the incident they changed', function (): void {
    $incidents = new DbalIncidentRepository($this->database);
    $this->database->insert('alert_incident', ['rule_id' => 9, 'status' => 'closed', 'opened_at' => 10, 'ended_at' => 20]);
    addRule(5, 105);
    addRule(6, 106, 'traffic_out');

    expect($incidents->open(5, 100))->toBe(2)
        ->and($incidents->open(6, 100))->toBe(3)
        ->and($incidents->close(5, 200))->toBe(2)
        ->and($incidents->close(6, 300))->toBe(3)
        ->and(StoredIncidents::forRule($this->database, 5))->toEqual([new Incident(2, 5, IncidentStatus::Closed, 100, 200)]);
});

test('lock returns the rule as the batch reads it while it and its series exist', function (): void {
    addRule(3, 103);
    addSeries(103, 0);
    addRule(5, 105);
    $rules = new DbalRuleRepository($this->database);

    $locked = $rules->lock(3);
    expect($locked)->toBeInstanceOf(AlertRule::class)
        ->and($locked->equals($rules->batchAfter(0, 10)[0]))->toBeTrue()
        ->and($locked)->toEqual(new AlertRule(3, new SeriesKey(103, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.5, 80.0, 2)))
        ->and($rules->lock(4))->toBeNull('No rule row.')
        ->and($rules->lock(5))->toBeNull('No data source: the series is gone.');

    $this->database->update('alert_rule', ['trigger_threshold' => 95], ['id' => 3]);
    $edited = $rules->lock(3);
    expect($edited)->toBeInstanceOf(AlertRule::class)
        ->and($edited->equals($locked))->toBeFalse('The row is read again, not taken from the batch.');

    $this->database->update('alert_rule', ['comparator' => 'nope'], ['id' => 3]);
    expect($rules->lock(3))->toBeInstanceOf(UnusableRuleRecord::class);
});

test('state lock reads the stored state', function (): void {
    $states = new DbalRuleStateStore($this->database);
    $states->save(3, new RuleState(open: true, consecutiveBreaches: 2, lastObservedAt: 900));

    expect($states->lock(3))->toEqual(new RuleState(open: true, consecutiveBreaches: 2, lastObservedAt: 900))
        ->and($states->lock(4))->toBeNull();
    $this->database->update('alert_rule_state', ['consecutive_breaches' => -1], ['rule_id' => 3]);
    expect($states->lock(3))->toBeInstanceOf(UnusableRuleRecord::class);
});

test('each due notification is claimed once and settled only by its holder', function (): void {
    addRule(5, 105);
    addSeries(105, 7);
    $this->database->insert('host', ['id' => 7, 'description' => 'edge-1', 'snmp_community' => 'never-in-mail']);
    $incident = (new DbalIncidentRepository($this->database))->open(5, 900);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Opened, 95.5, 90.5, 1000);
    $queue->enqueue($incident, Transition::Opened, 96.0, 90.5, 1010);

    expect($queue->due(999, 5, 10))->toBe([], 'Not due before its queue time.')
        ->and($queue->due(1010, 5, 10))->toBe([1, 2])
        ->and($queue->due(1010, 5, 1))->toBe([1]);

    $claim = $queue->claim(1, 1010, 5, 1910);
    expect($claim)->not->toBeNull()
        ->and($claim->content)->toEqual(new NotificationContent($incident, 5, Transition::Opened, 95.5, 90.5, 900, 105, 'traffic_in', 'edge-1', 'threshold'))
        ->and([$claim->attempts, $claim->leaseUntil])->toBe([1, 1910])
        ->and($queue->claim(1, 1010, 5, 1910))->toBeNull('A held row cannot be claimed again.')
        ->and($queue->due(1010, 5, 10))->toBe([2]);

    expect($queue->markSent($claim, 1020))->toBeTrue()
        ->and($queue->markSent($claim, 1030))->toBeFalse('A settled claim is no longer held.')
        ->and(array_map('strval', $this->database->fetchNumeric('SELECT status, attempts, sent_at FROM alert_notification WHERE id = 1') ?: []))->toBe(['sent', '1', '1020']);

    // Row 2's claim expires; a second deliverer takes it and the first holder loses it.
    $first = $queue->claim(2, 1010, 5, 1910);
    expect($first)->not->toBeNull()
        ->and($queue->due(1909, 5, 10))->toBe([])
        ->and($queue->due(1910, 5, 10))->toBe([2]);
    $second = $queue->claim(2, 1910, 5, 2810);
    expect($second)->not->toBeNull()
        ->and($second->attempts)->toBe(2)
        ->and($queue->markSent($first, 1950))->toBeFalse('The first holder lost its claim and cannot mark it sent.')
        ->and($queue->markAttemptFailed($first, 'late', 2000))->toBeFalse()
        ->and($queue->markAttemptFailed($second, 'MailDeliveryFailed: x', 3000))->toBeTrue()
        ->and(array_map('strval', $this->database->fetchNumeric('SELECT status, attempts, next_attempt_at, last_error FROM alert_notification WHERE id = 2') ?: []))->toBe(['queued', '2', '3000', 'MailDeliveryFailed: x']);

    // Out of attempts: not due, not claimable, and an expired last claim fails.
    $this->database->executeStatement("UPDATE alert_notification SET attempts = 4 WHERE id = 2");
    $last = $queue->claim(2, 3000, 5, 3900);
    expect($last)->not->toBeNull()
        ->and($queue->due(3900, 5, 10))->toBe([])
        ->and($queue->claim(2, 3900, 5, 4800))->toBeNull()
        ->and($queue->failExpiredClaims(3899, 5))->toBe(0, 'A live claim is not failed.')
        ->and($queue->failExpiredClaims(3900, 5))->toBe(1)
        ->and(array_map('strval', $this->database->fetchNumeric('SELECT status, last_error FROM alert_notification WHERE id = 2') ?: []))->toBe(['failed', DbalNotificationQueue::EXPIRED]);
});

test('a recovery reads its end time and a gone series is not named', function (): void {
    addRule(5, 105);
    $incidents = new DbalIncidentRepository($this->database);
    $incidents->open(5, 900);
    $incident = $incidents->close(5, 1200);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Recovered, 10.0, 80.0, 1200);

    // Rule 5's data source row is missing.
    expect($queue->claim(1, 1200, 5, 2100)?->content)->toEqual(new NotificationContent($incident, 5, Transition::Recovered, 10.0, 80.0, 1200, ruleKind: 'threshold'));

    // The kind is the one the incident opened with, not the rule's now.
    $this->database->update('alert_rule', ['kind' => 'baseline'], ['id' => 5]);
    $queue->enqueue($incident, Transition::Recovered, 10.0, 12.5, 1200);
    expect($queue->claim(2, 1200, 5, 2100)?->content?->ruleKind)->toBe('threshold');
});

test('a queued mail names the series and kind the incident opened with', function (): void {
    // Opened on device edge-1's data source 105 by a threshold rule.
    addRule(5, 105);
    addSeries(105, 7);
    addSeries(106, 8, 'traffic_out');
    $this->database->insert('host', ['id' => 7, 'description' => 'edge-1']);
    $this->database->insert('host', ['id' => 8, 'description' => 'core-2']);
    $incident = (new DbalIncidentRepository($this->database))->open(5, 900);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Opened, 95.5, 90.5, 1000);
    $queue->enqueue($incident, Transition::Opened, 95.5, 90.5, 1000);
    $queue->enqueue($incident, Transition::Opened, 95.5, 90.5, 1000);

    // The rule then moves to core-2's traffic_out and becomes a baseline
    // rule; the queued notifications survive that change.
    $this->database->executeStatement("UPDATE alert_rule SET local_data_id = 106, rrd_name = 'traffic_out', kind = 'baseline', comparator = NULL, trigger_threshold = NULL, clear_threshold = NULL,
            baseline_direction = 'above', baseline_deviations = 3, baseline_clear_deviations = 2, baseline_floor = 1, baseline_min_samples = 4 WHERE id = 5");
    $content = $queue->claim(1, 1000, 5, 1900)?->content;
    expect($content)->toEqual(new NotificationContent($incident, 5, Transition::Opened, 95.5, 90.5, 900, 105, 'traffic_in', 'edge-1', 'threshold'));
    $body = NotificationMail::html($content);
    expect($body)->toContain('device edge-1, data source 105, traffic_in')
        ->toContain('Trigger threshold: 90.5')
        ->not->toContain('core-2')
        ->not->toContain('traffic_out')
        ->not->toContain('band edge');

    // An incident opened by a baseline rule keeps the band edge wording
    // after the rule becomes a threshold rule.
    addBaselineRule(6, 106);
    $baseline = (new DbalIncidentRepository($this->database))->open(6, 900);
    $queue->enqueue($baseline, Transition::Opened, 40.0, 30.0, 1000);
    $this->database->executeStatement("UPDATE alert_rule SET kind = 'threshold', comparator = 'gt', trigger_threshold = 90, clear_threshold = 80, baseline_direction = NULL,
            baseline_deviations = NULL, baseline_clear_deviations = NULL, baseline_floor = NULL, baseline_min_samples = NULL WHERE id = 6");
    $baselineContent = $queue->claim(4, 1000, 5, 1900)?->content;
    expect($baselineContent)->not->toBeNull()
        ->and(NotificationMail::html($baselineContent))->toContain('Trigger band edge: 30');

    // Once the recorded data source is gone the mail falls back to "no
    // longer defined" and names nothing of the rule's new series.
    $this->database->delete('data_template_rrd', ['local_data_id' => 105]);
    $this->database->delete('data_local', ['id' => 105]);
    $gone = $queue->claim(2, 1000, 5, 1900)?->content;
    expect($gone)->toEqual(new NotificationContent($incident, 5, Transition::Opened, 95.5, 90.5, 900, ruleKind: 'threshold'));
    $goneBody = NotificationMail::html($gone);
    expect($goneBody)->toContain('no longer defined');
    foreach (['edge-1', 'core-2', 'traffic_in', 'traffic_out', '105', '106'] as $leak) {
        expect($goneBody)->not->toContain($leak);
    }
});

test('a notification that cannot be read is claimed with no content', function (): void {
    $queue = new DbalNotificationQueue($this->database);
    // Incident 99 does not exist.
    $queue->enqueue(99, Transition::Opened, 1.0, 0.5, 100);
    $this->database->insert('alert_notification', ['incident_id' => 99, 'kind' => 'became_unknown', 'queued_at' => 100, 'next_attempt_at' => 100, 'observed_value' => 1, 'threshold' => 1]);

    foreach ([1, 2] as $id) {
        $claim = $queue->claim($id, 100, 5, 1000);
        expect($claim)->not->toBeNull()
            ->and($claim->content)->toBeNull('row ' . $id);
    }
});

test('a claim whose row moved before it was read is not held', function (): void {
    addRule(5, 105);
    $incident = (new DbalIncidentRepository($this->database))->open(5, 900);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Opened, 95.5, 90.5, 1000);
    // Another deliverer re-leases the row between this claim's UPDATE and its read.
    $this->database->executeStatement("CREATE TRIGGER release_elsewhere AFTER UPDATE OF status ON alert_notification WHEN NEW.status = 'sending' BEGIN UPDATE alert_notification SET next_attempt_at = NEW.next_attempt_at + 900 WHERE id = NEW.id; END");

    expect($queue->claim(1, 1000, 5, 1900))->toBeNull()
        ->and(array_map('strval', $this->database->fetchNumeric('SELECT status, attempts, next_attempt_at FROM alert_notification WHERE id = 1') ?: []))->toBe(['sending', '1', '2800']);
});

test('a lock function that answers null is an error not a busy lock', function (): void {
    // GET_LOCK and RELEASE_LOCK answer NULL on a server-side error. SQLite
    // has neither, so these stand-ins return what such a server would.
    $native = $this->database->getNativeConnection();
    expect($native)->toBeInstanceOf(\PDO::class);
    $calls = [];
    $functions = [
        'DATABASE' => static fn(): string => 'kadupul',
        'GET_LOCK' => static function (string $name, int $timeout) use (&$calls): ?int {
            $calls[] = ['GET_LOCK', $name, $timeout];

            return null;
        },
        'RELEASE_LOCK' => static function (string $name) use (&$calls): ?int {
            $calls[] = ['RELEASE_LOCK', $name];

            return null;
        },
    ];
    foreach ($functions as $name => $callback) {
        $native->createFunction($name, $callback);
    }
    $lock = new DbalRunLock($this->database);

    expect(fn() => $lock->acquire(RunLock::EVALUATE))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The alerting lock could not be requested.');
    }, message: 'A NULL lock answer was read as busy or taken.');
    expect($lock->release(RunLock::EVALUATE))->toBeFalse('NULL: nobody held it.');
    $name = 'kadupul-alerting-evaluate-' . substr(hash('sha256', 'kadupul'), 0, 32);
    expect($calls)->toBe([['GET_LOCK', $name, 0], ['RELEASE_LOCK', $name]]);
});

test('a rule row whose data source name is not text is unusable', function (): void {
    addRule(3, 103);
    // SQLite keeps an integer in the BLOB column as an integer, as a damaged row would hold one.
    $this->database->executeStatement('UPDATE alert_rule SET rrd_name = 7 WHERE id = 3');
    $row = $this->database->fetchAssociative('SELECT * FROM alert_rule WHERE id = 3');
    expect($row)->toBeArray()
        ->and($row['rrd_name'])->toBe(7);

    $unusable = DbalRuleRepository::fromRow($row);

    expect($unusable)->toBeInstanceOf(UnusableRuleRecord::class)
        ->and($unusable->ruleId)->toBe(3)
        ->and($unusable->reason)->toContain('alert_rule 3')
        ->toContain('rrd_name is not one the rule form writes.');
});

test('a revision is refused for a column that is not a stored value', function (): void {
    addRule(3, 103);
    $row = $this->database->fetchAssociative('SELECT ' . implode(', ', RuleRevision::COLUMNS) . ' FROM alert_rule WHERE id = 3');
    expect($row)->toBeArray()
        ->and(strlen(RuleRevision::of($row)))->toBe(32);

    $this->expectException(StoredAlertingRowUnreadable::class);
    $this->expectExceptionMessage('trigger_threshold is not a stored value.');
    RuleRevision::of(['trigger_threshold' => [90.5]] + $row);
});

test('the value and threshold are stored without losing digits', function (): void {
    addRule(5, 105);
    $incident = (new DbalIncidentRepository($this->database))->open(5, 900);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Opened, 123456789.12345679, 0.1 + 0.2, 1000);

    $content = $queue->claim(1, 1000, 5, 1900)?->content;

    expect([$content?->value, $content?->threshold])->toBe([123456789.12345679, 0.1 + 0.2]);
});

test('only the holder ends a row as suppressed and it is not due again', function (): void {
    addRule(5, 105);
    $incident = (new DbalIncidentRepository($this->database))->open(5, 900);
    $queue = new DbalNotificationQueue($this->database);
    $queue->enqueue($incident, Transition::Opened, 1.0, 0.5, 1000);
    $first = $queue->claim(1, 1000, 5, 1900);
    expect($first)->not->toBeNull();
    $second = $queue->claim(1, 1900, 5, 2800);
    expect($second)->not->toBeNull();

    expect($queue->markSuppressed($first, 'administrator notification: Disabled'))->toBeFalse('A lost claim cannot settle the row.')
        ->and($queue->markSuppressed($second, 'administrator notification: Disabled'))->toBeTrue();

    expect(array_map('strval', $this->database->fetchNumeric('SELECT status, attempts, last_error FROM alert_notification WHERE id = 1') ?: []))->toBe(['suppressed', '2', 'administrator notification: Disabled'])
        ->and($queue->due(10_000, 5, 10))->toBe([])
        ->and($queue->claim(1, 10_000, 5, 10_900))->toBeNull()
        ->and($queue->failExpiredClaims(10_000, 1))->toBe(0);
});

test('only an opened or recovered incident is queued', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    (new DbalNotificationQueue($this->database))->enqueue(1, Transition::BecameUnknown, 1.0, 1.0, 100);
});
