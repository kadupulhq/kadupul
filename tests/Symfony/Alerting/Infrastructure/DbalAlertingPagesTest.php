<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\DbalAlertingPages;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\Port\IncidentAccess;
use Kadupul\Alerting\Application\Port\RuleAccess;
use Kadupul\Alerting\Application\Port\RuleStore;
use Kadupul\Alerting\Application\Query\AcknowledgeOutcome;
use Kadupul\Alerting\Application\Query\AlertingAccessDenied;
use Kadupul\Alerting\Application\ReadModel\NotificationView;
use Kadupul\Alerting\Application\Rule\RuleDefinition;
use Kadupul\Alerting\Application\Rule\RuleSubmission;
use Kadupul\Alerting\Application\Rule\RuleSubmissionRefused;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentCatalog;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleCatalog;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStore;
use Kadupul\Alerting\Infrastructure\Dbal\SeriesVisibility;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ManagementVisibility;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Symfony\Component\Clock\MockClock;

// The rule and incident page stores on SQLite, with the real audit sink in a
// private directory. Device visibility is a fixed allowlist standing in for
// ManagementVisibility, whose own rules are tested in IdentityAccess; the
// InnoDB tables, locks and the real visibility projection are covered by
// tests/integration/AlertPagesDatabaseTest.php.

const VIEWER = 42;
/** Full device access: device policy allow and no device exceptions. */
const ADMIN = 1;
const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->devices = [VIEWER => [1], ADMIN => [1, 2]];
    $this->revoked = false;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        "CREATE TABLE alert_rule (id INTEGER PRIMARY KEY AUTOINCREMENT, local_data_id INT NOT NULL, rrd_name BLOB NOT NULL, kind TEXT NOT NULL DEFAULT 'threshold', comparator TEXT NULL, trigger_threshold REAL NULL, clear_threshold REAL NULL, baseline_direction TEXT NULL, baseline_deviations REAL NULL, baseline_clear_deviations REAL NULL, baseline_floor REAL NULL, baseline_min_samples INT NULL, for_cycles INT NOT NULL DEFAULT 1, owner_id INT NOT NULL DEFAULT 0)",
        'CREATE TABLE alert_rule_state (rule_id INTEGER PRIMARY KEY, incident_open INT NOT NULL DEFAULT 0, consecutive_breaches INT NOT NULL DEFAULT 0, consecutive_oks INT NOT NULL DEFAULT 0, is_unknown INT NOT NULL DEFAULT 0, last_observed_at INT NULL)',
        "CREATE TABLE alert_incident (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL, status TEXT NOT NULL, active_rule_id INT NULL UNIQUE, opened_at INT NOT NULL, acknowledged_at INT NULL, acknowledged_by INT NULL, ended_at INT NULL, local_data_id INT NOT NULL DEFAULT 0, rrd_name BLOB NOT NULL DEFAULT '', rule_kind TEXT NOT NULL DEFAULT 'threshold')",
        "CREATE TABLE alert_notification (id INTEGER PRIMARY KEY AUTOINCREMENT, incident_id INT NOT NULL, kind TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', attempts INT NOT NULL DEFAULT 0, queued_at INT NOT NULL, next_attempt_at INT NOT NULL, sent_at INT NULL, last_error TEXT NOT NULL DEFAULT '', observed_value REAL NOT NULL, threshold REAL NOT NULL)",
        'CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INT NOT NULL DEFAULT 0)',
        "CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT NOT NULL DEFAULT '', deleted TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INT NOT NULL, data_source_name TEXT NOT NULL)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)',
        "CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT NOT NULL DEFAULT '', policy_hosts INT NOT NULL DEFAULT 1)",
        'CREATE TABLE user_auth_perms (user_id INT NOT NULL, item_id INT NOT NULL, type INT NOT NULL)',
    ] as $ddl) {
        $this->database->executeStatement($ddl);
    }
    $this->database->insert('host', ['id' => 1, 'description' => 'Core <router>']);
    $this->database->insert('host', ['id' => 2, 'description' => 'Payroll server']);
    // The viewer's device policy denies and lists device 1 as an exception.
    $this->database->insert('user_auth', ['id' => VIEWER, 'username' => 'operator', 'policy_hosts' => 2]);
    $this->database->insert('user_auth_perms', ['user_id' => VIEWER, 'item_id' => 1, 'type' => 3]);
    $this->database->insert('user_auth', ['id' => ADMIN, 'username' => 'admin', 'policy_hosts' => 1]);
    addSeries(101, 1);
    addSeries(201, 2);
    addSeries(301, 0);

    $this->project = sys_get_temp_dir() . '/kadupul-alerting-pages-' . bin2hex(random_bytes(6));
    expect(mkdir($this->project . '/log', 0700, true))->toBeTrue();
    $visibility = new SeriesVisibility(new class ($this->devices) implements ManagementVisibility {
        /** @param array<int, list<int>> $devices */
        public function __construct(private array $devices) {}

        public function forActor(int $actorId): array
        {
            $ids = implode(', ', array_merge([0], $this->devices[$actorId] ?? []));

            return ['graphs' => 'SELECT 0', 'devices' => "SELECT h.id FROM host h WHERE h.id IN ($ids) AND h.id > 0"];
        }
    });
    $clock = new MockClockAdapter(new MockClock('@' . NOW));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $audit = new LegacyAuditTrail($this->project);
    $ruleAccess = $this->createStub(RuleAccess::class);
    $ruleAccess->method('authorize')->willReturn(new Actor(VIEWER, 'operator'));
    $ruleAccess->method('assertCurrent')->willReturnCallback(fn(int $id) => $this->revoked ? throw new AlertingAccessDenied(false) : null);
    $incidentAccess = $this->createStub(IncidentAccess::class);
    $incidentAccess->method('assertCurrent')->willReturnCallback(fn(int $id) => $this->revoked ? throw new AlertingAccessDenied(false) : null);
    $this->rules = new DbalRuleStore($this->database, $visibility, $clock, $ruleAccess, $audit, $configuration);
    $this->ruleCatalog = new DbalRuleCatalog($this->database, $visibility);
    $this->incidents = new DbalIncidentStore($this->database, $visibility, $incidentAccess, $audit, $configuration);
    $this->incidentCatalog = new DbalIncidentCatalog($this->database, $visibility);
});

afterEach(function (): void {
    foreach (glob($this->project . '/log/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    @rmdir($this->project . '/log');
    @rmdir($this->project);
});

test('rule cannot reference data source outside viewer permissions', function (): void {
    foreach ([201 => 'traffic_in', 999 => 'traffic_in', 101 => 'traffic_out'] as $localDataId => $name) {
        try {
            $this->rules->create(VIEWER, threshold($localDataId, $name));
            $this->fail('A rule on data source ' . $localDataId . '/' . $name . ' was saved.');
        } catch (RuleSubmissionRefused $refused) {
            // The hidden data source, a missing one and a missing RRD name read alike.
            expect($refused->getMessage())->toBe(RuleStore::SERIES_UNAVAILABLE);
        }
    }
    expect(rows('alert_rule'))->toBe(0);

    // A visible rule cannot be moved onto the hidden data source either.
    $id = $this->rules->create(VIEWER, threshold(101));
    $revision = $this->ruleCatalog->find(VIEWER, $id)?->revision ?? '';
    expect(fn() => $this->rules->update(VIEWER, $id, $revision, threshold(201)))->toThrow(function (RuleSubmissionRefused $refused): void {
        expect($refused->getMessage())->toBe(RuleStore::SERIES_UNAVAILABLE);
    }, message: 'The rule was moved to a hidden data source.');
    expect((int) $this->database->fetchOne('SELECT local_data_id FROM alert_rule WHERE id = ?', [$id]))->toBe(101);

    // A data source without a device is visible, and the owner is the actor.
    $this->rules->create(VIEWER, threshold(301));
    expect(array_map(
        static fn(array $row): array => [(int) $row['local_data_id'], (int) $row['owner_id']],
        $this->database->fetchAllAssociative('SELECT local_data_id, owner_id FROM alert_rule ORDER BY id'),
    ))->toBe([[101, VIEWER], [301, VIEWER]]);
});

test('rules on hidden data sources cannot be listed read edited or deleted', function (): void {
    $hidden = insertRule(201);
    $visible = insertRule(101);
    $gone = insertRule(555);

    expect(array_map(static fn($rule): int => $rule->id, $this->ruleCatalog->page(VIEWER, 1)->rules))->toBe([$visible])
        ->and($this->ruleCatalog->page(VIEWER, 1)->total)->toBe(1)
        ->and($this->ruleCatalog->find(VIEWER, $hidden))->toBeNull();
    $view = $this->ruleCatalog->find(VIEWER, $visible);
    expect($view?->device)->toBe('Core <router>')
        ->and($view->seriesExists)->toBeTrue();
    // A gone data source no longer names its device, so it fails closed:
    // only full device access sees, corrects or deletes the rule.
    expect($this->ruleCatalog->find(VIEWER, $gone))->toBeNull()
        ->and($this->ruleCatalog->find(ADMIN, $gone)?->seriesExists)->toBeFalse()
        ->and(array_map(static fn($rule): int => $rule->id, $this->ruleCatalog->page(ADMIN, 1)->rules))->toBe([$hidden, $visible, $gone]);

    foreach ([$hidden, $gone] as $rule) {
        foreach (['update', 'delete'] as $operation) {
            expect(fn() => $operation === 'update'
                    ? $this->rules->update(VIEWER, $rule, 'x', threshold(101))
                    : $this->rules->delete(VIEWER, $rule, 'x'))->toThrow(function (RuleSubmissionRefused $refused): void {
                        expect($refused->getMessage())->toBe(RuleStore::NOT_FOUND);
                    }, message: $operation . ' changed hidden rule ' . $rule . '.');
        }
    }
    expect(rows('alert_rule'))->toBe(3);
    $this->rules->delete(ADMIN, $gone, $this->ruleCatalog->find(ADMIN, $gone)->revision ?? '');
    expect(rows('alert_rule'))->toBe(2);
});

test('incidents of hidden rules cannot be listed viewed or acknowledged', function (): void {
    $hidden = openIncident(insertRule(201));
    $visible = openIncident(insertRule(101));

    expect(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(VIEWER, true, 1)->incidents))->toBe([$visible])
        ->and($this->incidentCatalog->find(VIEWER, $hidden, NOW))->toBeNull()
        ->and($this->incidentCatalog->find(VIEWER, $visible, NOW))->not->toBeNull()
        ->and($this->incidents->acknowledge(VIEWER, $hidden, NOW))->toBe(AcknowledgeOutcome::NotFound)
        ->and($this->incidents->acknowledge(VIEWER, 9999, NOW))->toBe(AcknowledgeOutcome::NotFound)
        ->and(incidentRow($hidden))->toBe(['open', null, null]);
});

test('an incident of a deleted data source is visible only with full device access', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->delete('data_template_rrd', ['local_data_id' => 101]);
    $this->database->delete('data_local', ['id' => 101]);

    // The viewer could see data source 101, but a gone data source no
    // longer names its device; it fails closed and reads as missing.
    expect($this->incidentCatalog->page(VIEWER, false, 1)->incidents)->toBe([])
        ->and($this->incidentCatalog->page(VIEWER, false, 1)->total)->toBe(0)
        ->and($this->incidentCatalog->find(VIEWER, $incident, NOW))->toBeNull()
        ->and($this->incidents->acknowledge(VIEWER, $incident, NOW))->toBe(AcknowledgeOutcome::NotFound)
        ->and(incidentRow($incident))->toBe(['open', null, null]);

    $shown = $this->incidentCatalog->find(ADMIN, $incident, NOW);
    expect([$shown?->view->series->localDataId, $shown?->view->series->rrdName, $shown?->view->series->seriesExists])->toBe([101, 'traffic_in', false])
        ->and(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(ADMIN, false, 1)->incidents))->toBe([$incident])
        ->and($this->incidents->acknowledge(ADMIN, $incident, NOW))->toBe(AcknowledgeOutcome::Acknowledged);

    // One device exception removes full access.
    $this->database->insert('user_auth_perms', ['user_id' => ADMIN, 'item_id' => 2, 'type' => 3]);
    expect($this->incidentCatalog->find(ADMIN, $incident, NOW))->toBeNull();

    // A deny device policy without exceptions is not full access either.
    $this->database->insert('user_auth', ['id' => 7, 'username' => 'nobody', 'policy_hosts' => 2]);
    expect($this->incidentCatalog->find(7, $incident, NOW))->toBeNull();
});

test('an incident is visible through the series it opened on not its rules current series', function (): void {
    // Opened on hidden data source 201; the rule is then moved to 101,
    // which the viewer can see. The old incident stays hidden.
    $rule = insertRule(201);
    $old = openIncident($rule);
    $this->database->update('alert_incident', ['status' => 'orphaned', 'active_rule_id' => null, 'ended_at' => NOW - 30], ['id' => $old]);
    $this->database->update('alert_rule', ['local_data_id' => 101], ['id' => $rule]);
    $new = openIncident($rule);

    expect(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(VIEWER, false, 1)->incidents))->toBe([$new])
        ->and($this->incidentCatalog->page(VIEWER, false, 1)->total)->toBe(1)
        ->and($this->incidentCatalog->find(VIEWER, $old, NOW))->toBeNull()
        ->and($this->incidents->acknowledge(VIEWER, $old, NOW))->toBe(AcknowledgeOutcome::NotFound)
        ->and($this->incidentCatalog->find(VIEWER, $new, NOW)?->view->series->localDataId)->toBe(101);

    // The reverse: an incident opened on a visible series stays visible
    // after its rule moves to a hidden one, but the rule is not shown.
    $this->database->update('alert_rule', ['local_data_id' => 201], ['id' => $rule]);
    $detail = $this->incidentCatalog->find(VIEWER, $new, NOW);
    expect([$detail?->view->series->localDataId, $detail?->view->series->device, $detail?->view->ruleId, $detail?->view->rule])->toBe([101, 'Core <router>', $rule, null])
        ->and($this->incidents->acknowledge(VIEWER, $new, NOW))->toBe(AcknowledgeOutcome::Acknowledged);

    // Full device access sees both, with the rule.
    expect(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(ADMIN, false, 1)->incidents))->toBe([$new, $old])
        ->and($this->incidentCatalog->find(ADMIN, $old, NOW)?->view->rule?->id)->toBe($rule);
});

test('an incident of a deleted rule is still shown through its series', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->rules->delete(VIEWER, $rule, revision($rule));

    $detail = $this->incidentCatalog->find(VIEWER, $incident, NOW);
    expect([$detail?->view->ruleId, $detail?->view->rule, $detail?->view->incident?->status->value])->toBe([$rule, null, 'orphaned'])
        ->and($this->incidents->acknowledge(VIEWER, $incident, NOW))->toBe(AcknowledgeOutcome::Ended)
        ->and($this->incidentCatalog->find(7, $incident, NOW))->toBeNull('an actor who sees no device');
});

test('deleting a rule with an open incident orphans it and keeps its queued notification', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 1, 'consecutive_breaches' => 3]);
    $this->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'queued_at' => NOW - 60, 'next_attempt_at' => NOW - 60, 'observed_value' => 99, 'threshold' => 90]);

    $revision = $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '';
    $this->rules->delete(VIEWER, $rule, $revision);

    expect(rows('alert_rule'))->toBe(0)
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and(array_map(
            static fn(mixed $value): mixed => $value === null ? null : (is_numeric($value) ? (int) $value : $value),
            array_values($this->database->fetchAssociative('SELECT status, active_rule_id, ended_at FROM alert_incident WHERE id = ?', [$incident]) ?: []),
        ))->toBe(['orphaned', null, NOW]);
    // No notification is queued for the orphan; the queued one is still sent.
    expect($this->database->fetchAllNumeric('SELECT kind, status FROM alert_notification'))->toBe([['opened', 'queued']])
        ->and(lastAudit())->toBe(['alerting.rule.delete', 'rule', (string) $rule, 'allowed', 'succeeded']);
});

test('changing the series or kind ends the incident but other changes keep it', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 1]);

    $this->rules->update(VIEWER, $rule, revision($rule), threshold(101, 'traffic_in', '95'));
    expect(incidentRow($incident, true))->toBe(['open', $rule, null])
        ->and(rows('alert_rule_state'))->toBe(1)
        ->and((float) $this->database->fetchOne('SELECT trigger_threshold FROM alert_rule'))->toBe(95.0);

    $this->rules->update(VIEWER, $rule, revision($rule), RuleSubmission::definition([
        'kind' => 'baseline', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '2',
        'baseline_direction' => 'above', 'baseline_deviations' => '3', 'baseline_clear_deviations' => '2', 'baseline_floor' => '0.5', 'baseline_min_samples' => '4',
    ]));
    expect(incidentRow($incident, true))->toBe(['orphaned', null, NOW])
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and(array_map(
            static fn(mixed $value): mixed => is_int($value) || $value === null || !is_numeric($value) ? $value : (int) $value,
            array_values($this->database->fetchAssociative('SELECT kind, trigger_threshold, baseline_direction, baseline_min_samples FROM alert_rule') ?: []),
        ))->toBe(['baseline', null, 'above', 4]);
});

test('a baseline rule always writes its sample count and direction', function (): void {
    $id = $this->rules->create(VIEWER, RuleSubmission::definition([
        'kind' => 'baseline', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1',
        'baseline_deviations' => '3', 'baseline_clear_deviations' => '2', 'baseline_floor' => '1',
    ]));
    expect(array_map(
        static fn(mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
        array_values($this->database->fetchAssociative('SELECT baseline_direction, baseline_min_samples FROM alert_rule WHERE id = ?', [$id]) ?: []),
    ))->toBe(['both', 4]);
});

test('edited threshold starts a new breach run without recounting the last observation', function (): void {
    $old = new ThresholdRule(Comparator::GreaterThan, 90, 80, 3);
    $series = new SeriesKey(101, 'traffic_in');
    $id = $this->rules->create(VIEWER, new RuleDefinition($series, $old));
    $state = new RuleState();
    foreach ([NOW - 600, NOW - 300] as $at) {
        $state->advanceAt($old->evaluate(95, false), $old, $at);
    }
    $states = new DbalRuleStateStore($this->database);
    $states->save($id, $state);
    // Saving an unchanged form must preserve pending observations.
    $this->rules->update(VIEWER, $id, revision($id), new RuleDefinition($series, $old));
    expect($state->equals($states->load([$id])[$id]))->toBeTrue();

    $new = new ThresholdRule(Comparator::GreaterThan, 100, 80, 3);
    $this->rules->update(VIEWER, $id, revision($id), new RuleDefinition($series, $new));
    $state = $states->load([$id])[$id];
    expect($state->consecutiveBreaches())->toBe(0)
        ->and($state->lastObservedAt())->toBe(NOW - 300)
        ->and($state->advanceAt($new->evaluate(105, false), $new, NOW - 300))->toBe(Transition::None)
        ->and($state->advanceAt($new->evaluate(105, false), $new, NOW))->toBe(Transition::None)
        ->and($state->advanceAt($new->evaluate(105, false), $new, NOW + 300))->toBe(Transition::None)
        ->and($state->advanceAt($new->evaluate(105, false), $new, NOW + 600))->toBe(Transition::Opened);
});

test('edited clear threshold resets recovery but preserves the open incident', function (): void {
    $id = insertRule(101);
    $incident = openIncident($id);
    $states = new DbalRuleStateStore($this->database);
    $states->save($id, new RuleState(true, 0, 2, true, NOW - 300));
    $new = new ThresholdRule(Comparator::GreaterThan, 90, 60, 3);
    $this->rules->update(VIEWER, $id, revision($id), new RuleDefinition(new SeriesKey(101, 'traffic_in'), $new));
    $state = $states->load([$id])[$id];
    expect($state->isOpen())->toBeTrue()
        ->and($state->isUnknown())->toBeTrue()
        ->and($state->consecutiveOks())->toBe(0)
        ->and($state->lastObservedAt())->toBe(NOW - 300)
        ->and(incidentRow($incident, true))->toBe(['open', $id, null])
        ->and($state->advanceAt($new->evaluate(50, true), $new, NOW))->toBe(Transition::None);
});

test('a stale revision is refused without a write', function (): void {
    $rule = insertRule(101);
    $revision = revision($rule);
    $this->database->update('alert_rule', ['trigger_threshold' => 91], ['id' => $rule]);
    foreach (['update', 'delete'] as $operation) {
        expect(fn() => $operation === 'update'
                ? $this->rules->update(VIEWER, $rule, $revision, threshold(101, 'traffic_in', '99'))
                : $this->rules->delete(VIEWER, $rule, $revision))->toThrow(function (RuleSubmissionRefused $refused): void {
                    expect($refused->getMessage())->toBe(RuleStore::STALE);
                }, message: 'A stale ' . $operation . ' was applied.');
    }
    expect((float) $this->database->fetchOne('SELECT trigger_threshold FROM alert_rule'))->toBe(91.0)
        ->and(lastAudit())->toBe(['alerting.rule.delete', 'rule', (string) $rule, 'allowed', 'failed']);
});

test('acknowledge records the actor and time and audits it', function (): void {
    $incident = openIncident(insertRule(101));

    expect($this->incidents->acknowledge(VIEWER, $incident, NOW))->toBe(AcknowledgeOutcome::Acknowledged)
        ->and(incidentRow($incident))->toBe(['acknowledged', NOW, VIEWER]);
    $entry = auditEntries()[0];
    expect($entry['actor'])->toBe(['id' => VIEWER])
        ->and($entry['action'])->toBe('alerting.incident.acknowledge')
        ->and($entry['target'])->toBe(['type' => 'alert_incident', 'id' => (string) $incident])
        ->and([$entry['decision'], $entry['outcome']])->toBe(['allowed', 'succeeded'])
        ->and($entry['recorded_at'])->toMatch('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/');

    $detail = $this->incidentCatalog->find(VIEWER, $incident, NOW);
    expect($detail?->view->acknowledgedBy)->toBe('operator')
        ->and($detail->view->incident?->acknowledgedAt)->toBe(NOW);

    // Repeating it keeps the first acknowledgement.
    expect($this->incidents->acknowledge(VIEWER, $incident, NOW + 60))->toBe(AcknowledgeOutcome::AlreadyAcknowledged)
        ->and(incidentRow($incident))->toBe(['acknowledged', NOW, VIEWER]);
});

test('ended incidents and revoked actors are not acknowledged', function (): void {
    $rule = insertRule(101);
    $this->database->insert('alert_incident', ['rule_id' => $rule, 'status' => 'closed', 'opened_at' => NOW - 600, 'ended_at' => NOW - 60, 'local_data_id' => 101, 'rrd_name' => 'traffic_in']);
    $closed = (int) $this->database->lastInsertId();
    expect($this->incidents->acknowledge(VIEWER, $closed, NOW))->toBe(AcknowledgeOutcome::Ended)
        ->and(incidentRow($closed))->toBe(['closed', null, null])
        ->and(array_slice(lastAudit(), 3))->toBe(['allowed', 'failed']);

    $open = openIncident($rule);
    $this->revoked = true;
    expect(fn() => $this->incidents->acknowledge(VIEWER, $open, NOW))->toThrow(AlertingAccessDenied::class, message: 'A revoked actor acknowledged the incident.');
    expect(incidentRow($open))->toBe(['open', null, null])
        ->and(array_slice(lastAudit(), 3))->toBe(['denied', 'denied']);
});

test('an expired sending claim is shown as retrying or failed', function (): void {
    $incident = openIncident(insertRule(101));
    foreach ([
        ['sending', 1, NOW + 300],
        ['sending', 2, NOW - 1],
        ['sending', 5, NOW - 1],
        ['queued', 0, NOW],
        ['queued', 3, NOW + 60],
        ['sent', 1, NOW - 600],
    ] as [$status, $attempts, $next]) {
        $this->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'status' => $status, 'attempts' => $attempts, 'queued_at' => NOW - 900, 'next_attempt_at' => $next, 'observed_value' => 1, 'threshold' => 1]);
    }
    $shown = array_map(
        static fn(NotificationView $n): array => [$n->status, $n->nextAttemptAt],
        $this->incidentCatalog->find(VIEWER, $incident, NOW)?->notifications ?? [],
    );
    expect($shown)->toBe([
        ['sending', null],
        ['retrying', NOW - 1],
        ['failed', null],
        ['queued', NOW],
        ['retrying', NOW + 60],
        ['sent', null],
    ]);
});

test('a missing rule is not found for an update or a delete', function (): void {
    $kept = insertRule(101);
    $revision = revision($kept);
    foreach (['update', 'delete'] as $operation) {
        expect(fn() => $operation === 'update'
                ? $this->rules->update(VIEWER, $kept + 1, $revision, threshold(101, 'traffic_in', '99'))
                : $this->rules->delete(VIEWER, $kept + 1, $revision))->toThrow(function (RuleSubmissionRefused $refused): void {
                    expect($refused->getMessage())->toBe(RuleStore::NOT_FOUND);
                }, message: 'A ' . $operation . ' of a missing rule was applied.');
        expect(lastAudit())->toBe(['alerting.rule.' . $operation, 'rule', (string) ($kept + 1), 'allowed', 'failed']);
    }
    expect(array_map(static fn(array $row): array => [(int) $row[0], (float) $row[1]], $this->database->fetchAllNumeric('SELECT id, trigger_threshold FROM alert_rule')))->toBe([[$kept, 90.0]]);
});

test('an acknowledgement the database did not apply is an error not a success', function (): void {
    $incident = openIncident(insertRule(101));
    // Stands in for a writer the row lock does not hold back: the UPDATE matches no row.
    $this->database->executeStatement('CREATE TRIGGER skip_acknowledgement BEFORE UPDATE ON alert_incident BEGIN SELECT RAISE(IGNORE); END');

    expect(fn() => $this->incidents->acknowledge(VIEWER, $incident, NOW))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The locked incident did not change.');
    }, message: 'An acknowledgement that changed no row was reported.');
    expect(incidentRow($incident))->toBe(['open', null, null])
        ->and($this->database->isTransactionActive())->toBeFalse()
        ->and(lastAudit())->toBe(['alerting.incident.acknowledge', 'alert_incident', (string) $incident, 'allowed', 'failed']);
});

test('a stored incident the lifecycle cannot read is shown by id with its notifications', function (): void {
    $rule = insertRule(101);
    $this->database->insert('alert_incident', ['rule_id' => $rule, 'status' => 'escalated', 'opened_at' => NOW - 600, 'local_data_id' => 101, 'rrd_name' => 'traffic_in', 'acknowledged_by' => VIEWER]);
    $incident = (int) $this->database->lastInsertId();
    $this->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'status' => 'delivered', 'attempts' => 1, 'queued_at' => NOW - 600, 'next_attempt_at' => NOW + 60, 'observed_value' => 1, 'threshold' => 1]);

    $detail = $this->incidentCatalog->find(VIEWER, $incident, NOW);

    expect($detail)->not->toBeNull()
        ->and([$detail->view->id, $detail->view->incident, $detail->view->ruleId, $detail->view->acknowledgedBy])->toBe([$incident, null, $rule, null], 'No lifecycle and no acknowledging account are read from a row the domain refuses.')
        ->and([$detail->view->series->localDataId, $detail->view->series->rrdName, $detail->view->series->seriesExists, $detail->view->series->device])->toBe([101, 'traffic_in', true, 'Core <router>'])
        ->and(array_map(static fn(NotificationView $n): array => [$n->status, $n->nextAttemptAt], $detail->notifications))->toBe([[NotificationView::UNKNOWN, null]])
        ->and(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(VIEWER, false, 1)->incidents))->toBe([$incident]);
});

function addSeries(int $localDataId, int $hostId, string $rrdName = 'traffic_in'): void
{
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => $hostId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => $rrdName]);
}

function insertRule(int $localDataId): int
{
    test()->database->insert('alert_rule', ['local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'for_cycles' => 1, 'owner_id' => 1]);

    return (int) test()->database->lastInsertId();
}

/** An open incident recording its rule's current series, as DbalIncidentRepository::open() writes it. */
function openIncident(int $rule): int
{
    $series = test()->database->fetchNumeric('SELECT local_data_id, rrd_name FROM alert_rule WHERE id = ?', [$rule]) ?: [0, ''];
    test()->database->insert('alert_incident', ['rule_id' => $rule, 'status' => 'open', 'active_rule_id' => $rule, 'opened_at' => NOW - 600, 'local_data_id' => $series[0], 'rrd_name' => $series[1]]);

    return (int) test()->database->lastInsertId();
}

function threshold(int $localDataId, string $name = 'traffic_in', string $trigger = '90'): \Kadupul\Alerting\Application\Rule\RuleDefinition
{
    return RuleSubmission::definition(['kind' => 'threshold', 'local_data_id' => (string) $localDataId, 'rrd_name' => $name, 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => $trigger, 'clear_threshold' => '80']);
}

function revision(int $rule): string
{
    return test()->ruleCatalog->find(VIEWER, $rule)?->revision ?? '';
}

function rows(string $table): int
{
    return (int) test()->database->fetchOne('SELECT COUNT(*) FROM ' . $table);
}

/** @return list<int|string|null> status, then acknowledged_at and _by, or active_rule_id and ended_at */
function incidentRow(int $id, bool $lifecycle = false): array
{
    $row = test()->database->fetchNumeric($lifecycle
        ? 'SELECT status, active_rule_id, ended_at FROM alert_incident WHERE id = ?'
        : 'SELECT status, acknowledged_at, acknowledged_by FROM alert_incident WHERE id = ?', [$id]) ?: [];

    return array_map(static fn(mixed $value): mixed => $value === null || !is_numeric($value) ? $value : (int) $value, $row);
}

/** @return list<array<string, mixed>> */
function auditEntries(): array
{
    $lines = file(test()->project . '/log/kadupul-audit.jsonl', FILE_IGNORE_NEW_LINES) ?: [];

    return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
}

/** @return list<string> action, target type and id, decision, outcome */
function lastAudit(): array
{
    $entries = auditEntries();
    $entry = end($entries);
    expect($entry)->toBeArray();

    return [$entry['action'], $entry['target']['type'] === 'alert_rule' ? 'rule' : $entry['target']['type'], $entry['target']['id'], $entry['decision'], $entry['outcome']];
}
