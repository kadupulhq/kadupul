<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The rule and incident page stores on MariaDB or MySQL, over the shipped
 * cacti.sql tables in a schema this test owns and drops: the real realm
 * checks (DbalRuleAccess, DbalIncidentAccess), the real device visibility
 * projection (DbalManagementVisibility), InnoDB row locks and the audit
 * sink in a private directory.
 */

namespace AlertPagesDatabaseTest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\EvaluationReport;
use Kadupul\Alerting\Application\Port\RuleStateStore;
use Kadupul\Alerting\Application\Port\RuleStore;
use Kadupul\Alerting\Application\Port\UnusableRuleRecord;
use Kadupul\Alerting\Application\Query\AcknowledgeOutcome;
use Kadupul\Alerting\Application\Query\AlertingAccessDenied;
use Kadupul\Alerting\Application\Rule\RuleDefinition;
use Kadupul\Alerting\Application\Rule\RuleSubmission;
use Kadupul\Alerting\Application\Rule\RuleSubmissionRefused;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Alerting\Infrastructure\Dbal\DbalEvaluationCursor;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentAccess;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentCatalog;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalNotificationQueue;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleAccess;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleCatalog;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalTransactionRunner;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;
use Kadupul\Alerting\Infrastructure\Dbal\SeriesVisibility;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalManagementVisibility;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Symfony\Component\Clock\MockClock;

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// CI installs the application with --no-dev, so autoload-dev does not map the shared test fakes.
$applicationLoader->addPsr4('Kadupul\\Tests\\', dirname(__DIR__) . '/Symfony/');
const TABLES = ['alert_rule', 'alert_rule_state', 'alert_incident', 'alert_notification', 'alert_baseline_sample', 'settings', 'host', 'data_local', 'data_template_rrd', 'graph_local',
    'data_template_data', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_auth_perms', 'user_auth_group_perms'];

const VIEWER = 42;
const ADMIN = 1;
const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->schema = '';
    $this->project = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these alert page tests were not run.');
    }
    $this->schema = 'alert_pages_' . bin2hex(random_bytes(6));
    $this->database = connect();
    $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
    $this->database->executeStatement('USE `' . $this->schema . '`');
    $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\s*\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table);
        $this->database->executeStatement(rtrim($create[0], ';'));
    }
    $this->database->insert('settings', ['name' => 'auth_method', 'value' => '1']);
    $this->database->insert('settings', ['name' => 'graph_auth_method', 'value' => '1']);
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => '0']);
    // Devices are denied by default, with device 1 granted as an exception.
    $this->database->insert('user_auth', ['id' => VIEWER, 'username' => 'operator', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2]);
    $this->database->insert('user_auth_perms', ['user_id' => VIEWER, 'item_id' => 1, 'type' => 3]);
    foreach ([8, 29, 30] as $realm) {
        $this->database->insert('user_auth_realm', ['realm_id' => $realm, 'user_id' => VIEWER]);
    }
    foreach ([[1, 'Core router'], [2, 'Payroll server']] as [$id, $description]) {
        $this->database->executeStatement('INSERT INTO host (id, description, hostname) VALUES (?, ?, ?)', [$id, $description, 'host' . $id]);
    }
    foreach ([[101, 1], [201, 2], [301, 0]] as [$localDataId, $hostId]) {
        $this->database->insert('data_local', ['id' => $localDataId, 'host_id' => $hostId, 'data_template_id' => 1, 'snmp_query_id' => 0, 'snmp_index' => '']);
        $this->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => 'traffic_in', 'data_template_id' => 1, 'hash' => '']);
    }

    $this->project = sys_get_temp_dir() . '/kadupul-alert-pages-' . bin2hex(random_bytes(6));
    expect(mkdir($this->project . '/log', 0700, true))->toBeTrue();
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(VIEWER, 'operator'));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $visibility = new SeriesVisibility(new DbalManagementVisibility($this->database));
    $audit = new LegacyAuditTrail($this->project);
    $clock = new MockClockAdapter(new MockClock('@' . NOW));
    $this->rules = new DbalRuleStore($this->database, $visibility, $clock, new DbalRuleAccess($console, $this->database), $audit, $configuration);
    $this->ruleCatalog = new DbalRuleCatalog($this->database, $visibility);
    $this->incidents = new DbalIncidentStore($this->database, $visibility, new DbalIncidentAccess($console, $this->database), $audit, $configuration);
    $this->incidentCatalog = new DbalIncidentCatalog($this->database, $visibility);
});

afterEach(function (): void {
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
    if ($this->project !== '') {
        foreach (glob($this->project . '/log/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->project . '/log');
        @rmdir($this->project);
    }
});

test('rule cannot reference data source outside viewer permissions', function (): void {
    // Device 2 is outside the viewer's device policy; the RRD name compares byte for byte.
    foreach ([[201, 'traffic_in'], [101, 'TRAFFIC_IN'], [101, 'traffic_in '], [999, 'traffic_in']] as [$localDataId, $name]) {
        try {
            // Built directly, as the form's grammar would refuse the trailing space first.
            $this->rules->create(VIEWER, new RuleDefinition(new SeriesKey($localDataId, $name), new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1)));
            $this->fail('A rule on ' . $localDataId . '/' . $name . ' was saved.');
        } catch (RuleSubmissionRefused $refused) {
            expect($refused->getMessage())->toBe(RuleStore::SERIES_UNAVAILABLE);
        }
    }
    expect(rows('alert_rule'))->toBe(0);
    $visible = $this->rules->create(VIEWER, threshold(101));
    $deviceless = $this->rules->create(VIEWER, threshold(301));
    expect(array_map(static fn($rule): int => $rule->id, $this->ruleCatalog->page(VIEWER, 1)->rules))->toBe([$visible, $deviceless])
        ->and($this->ruleCatalog->find(VIEWER, $visible)?->device)->toBe('Core router');

    // Granting the device makes the hidden data source usable.
    $this->database->insert('user_auth_perms', ['user_id' => VIEWER, 'item_id' => 2, 'type' => 3]);
    $this->rules->create(VIEWER, threshold(201));
    expect(rows('alert_rule'))->toBe(3);
});

test('an incident outside the viewers permissions cannot be viewed or acknowledged', function (): void {
    $hidden = openIncident(insertRule(201));
    $visible = openIncident(insertRule(101));
    expect($this->incidentCatalog->find(VIEWER, $hidden, NOW))->toBeNull()
        ->and(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(VIEWER, false, 1)->incidents))->toBe([$visible])
        ->and($this->incidents->acknowledge(VIEWER, $hidden, NOW))->toBe(AcknowledgeOutcome::NotFound)
        ->and($this->database->fetchOne('SELECT status FROM alert_incident WHERE id = ?', [$hidden]))->toBe('open');
});

test('incident visibility follows the recorded series and fails closed when it is gone', function (): void {
    // Full device access: device policy allow, no device exceptions.
    $this->database->insert('user_auth', ['id' => ADMIN, 'username' => 'admin', 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1]);
    $moved = insertRule(201);
    $old = openIncident($moved);
    $this->database->executeStatement("UPDATE alert_incident SET status = 'orphaned', active_rule_id = NULL, ended_at = ? WHERE id = ?", [NOW - 30, $old]);
    $this->database->update('alert_rule', ['local_data_id' => 101], ['id' => $moved]);
    $gone = openIncident(insertRule(301));
    $this->database->executeStatement('DELETE FROM data_template_rrd WHERE local_data_id = 301');
    $this->database->executeStatement('DELETE FROM data_local WHERE id = 301');

    // The viewer sees device 1 only: not the incident opened on 201
    // before its rule moved to 101, nor the one whose data source is gone.
    expect(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(VIEWER, false, 1)->incidents))->toBe([]);
    foreach ([$old, $gone] as $incident) {
        expect($this->incidentCatalog->find(VIEWER, $incident, NOW))->toBeNull()
            ->and($this->incidents->acknowledge(VIEWER, $incident, NOW))->toBe(AcknowledgeOutcome::NotFound);
    }
    expect(array_map(static fn($view): int => $view->id, $this->incidentCatalog->page(ADMIN, false, 1)->incidents))->toBe([$gone, $old])
        ->and([$this->incidentCatalog->find(ADMIN, $old, NOW)?->view->series->localDataId, $this->incidentCatalog->find(ADMIN, $gone, NOW)?->view->series->seriesExists])->toBe([201, false]);

    $this->database->insert('user_auth_perms', ['user_id' => ADMIN, 'item_id' => 2, 'type' => 3]);
    expect($this->incidentCatalog->find(ADMIN, $gone, NOW))->toBeNull('a device exception removes full access');
});

test('deleting a rule with an open incident orphans it on inno db', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 1, 'consecutive_breaches' => 2, 'consecutive_oks' => 0, 'is_unknown' => 0]);
    $this->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'status' => 'queued', 'queued_at' => NOW - 60, 'next_attempt_at' => NOW - 60, 'observed_value' => 99, 'threshold' => 90]);

    $this->rules->delete(VIEWER, $rule, $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '');

    expect(rows('alert_rule'))->toBe(0)
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and(typed($this->database->fetchAssociative('SELECT status, active_rule_id, ended_at FROM alert_incident WHERE id = ?', [$incident]) ?: []))->toBe(['status' => 'orphaned', 'active_rule_id' => null, 'ended_at' => NOW])
        ->and($this->database->fetchAllNumeric('SELECT kind, status FROM alert_notification'))->toBe([['opened', 'queued']]);
    // The orphan has no active rule, so a new rule may open its own incident.
    openIncident(insertRule(101));
});

test('acknowledge waits for the rule lock the evaluator holds', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $evaluator = connect();
    $evaluator->executeStatement('USE `' . $this->schema . '`');
    $evaluator->beginTransaction();
    $evaluator->fetchOne('SELECT id FROM alert_rule WHERE id = ? FOR UPDATE', [$rule]);
    $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        $this->incidents->acknowledge(VIEWER, $incident, NOW);
        $this->fail('Acknowledgement did not wait for the rule row lock.');
    } catch (LockWaitTimeoutException) {
    } finally {
        $evaluator->rollBack();
        $evaluator->close();
    }
    expect(typed($this->database->fetchAssociative('SELECT status, acknowledged_by FROM alert_incident WHERE id = ?', [$incident]) ?: []))->toBe(['status' => 'open', 'acknowledged_by' => null]);

    expect($this->incidents->acknowledge(VIEWER, $incident, NOW))->toBe(AcknowledgeOutcome::Acknowledged)
        ->and(typed($this->database->fetchAssociative('SELECT status, acknowledged_by FROM alert_incident WHERE id = ?', [$incident]) ?: []))->toBe(['status' => 'acknowledged', 'acknowledged_by' => VIEWER]);
    $entries = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->project . '/log/kadupul-audit.jsonl', FILE_IGNORE_NEW_LINES) ?: []);
    expect(array_map(static fn(array $entry): array => [$entry['outcome'], $entry['outcome'] === 'succeeded' ? $entry['actor']['id'] : null], $entries))->toBe([['failed', null], ['succeeded', VIEWER]]);
});

// The read-path gate, DbalRuleAccess::authorize() and
// DbalIncidentAccess::authorize(), on the cacti.sql user, group and realm
// tables. The console actor is always present, so each denial comes from
// the account or realm check; each denied account differs from an
// admitted one in a single row. The same cases run on SQLite in
// tests/Symfony/Alerting/Infrastructure/AlertingRealmCheckTest.php.
test('the read gate admits only an eligible account with the realm', function (): void {
    $this->database->executeStatement("UPDATE settings SET value = '109' WHERE name = 'guest_user'");
    $actor = 0;
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(static function () use (&$actor): Actor {
        return new Actor($actor, 'user' . $actor);
    });
    $cases = [
        'user grant' => [101, 'admitted', ['realm' => true]],
        'group grant' => [102, 'admitted', ['group' => 'on']],
        'console realm only' => [103, 'denied', []],
        'other alerting realm only' => [104, 'denied', ['other' => true]],
        'disabled group grant' => [105, 'denied', ['group' => '']],
        'locked account' => [106, 'denied', ['realm' => true, 'locked' => 'on']],
        'disabled account' => [107, 'denied', ['realm' => true, 'enabled' => '']],
        'must change password' => [108, 'denied', ['realm' => true, 'must_change_password' => 'on']],
        'guest account' => [109, 'denied', ['realm' => true]],
    ];
    foreach ([[29, 30], [30, 29]] as [$realm, $other]) {
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id > 100');
        $this->database->executeStatement('DELETE FROM user_auth_group_realm');
        $this->database->executeStatement('DELETE FROM user_auth_group_members');
        $this->database->executeStatement('DELETE FROM user_auth_group');
        $this->database->executeStatement('DELETE FROM user_auth WHERE id > 100');
        $expected = [];
        foreach ($cases as $name => [$id, $decision, $change]) {
            $this->database->insert('user_auth', [
                'id' => $id, 'username' => 'user' . $id,
                'enabled' => $change['enabled'] ?? 'on',
                'locked' => $change['locked'] ?? '',
                'must_change_password' => $change['must_change_password'] ?? null,
            ]);
            $this->database->insert('user_auth_realm', ['realm_id' => 8, 'user_id' => $id]);
            if (isset($change['realm'])) {
                $this->database->insert('user_auth_realm', ['realm_id' => $realm, 'user_id' => $id]);
            }
            if (isset($change['other'])) {
                $this->database->insert('user_auth_realm', ['realm_id' => $other, 'user_id' => $id]);
            }
            if (isset($change['group'])) {
                $this->database->insert('user_auth_group', ['id' => $id, 'name' => 'group' . $id, 'enabled' => $change['group']]);
                $this->database->insert('user_auth_group_members', ['group_id' => $id, 'user_id' => $id]);
                $this->database->insert('user_auth_group_realm', ['group_id' => $id, 'realm_id' => $realm]);
            }
            $expected[$name] = $decision;
        }
        $access = $realm === 29 ? new DbalRuleAccess($console, $this->database) : new DbalIncidentAccess($console, $this->database);
        $seen = [];
        foreach ($cases as $name => [$id]) {
            $actor = $id;
            try {
                expect($access->authorize()->id)->toBe($id);
                $seen[$name] = 'admitted';
            } catch (AlertingAccessDenied $denied) {
                expect($denied->unauthenticated)->toBeFalse($name);
                $seen[$name] = 'denied';
            }
        }
        expect($seen)->toBe($expected, 'realm ' . $realm);
    }
});

test('a revoked realm stops the write inside its transaction', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
    foreach ([fn() => $this->incidents->acknowledge(VIEWER, $incident, NOW), fn() => $this->rules->delete(VIEWER, $rule, 'x')] as $write) {
        expect(fn() => $write())->toThrow(AlertingAccessDenied::class, message: 'A write ran without the realm.');
    }
    expect(rows('alert_rule'))->toBe(1)
        ->and($this->database->fetchOne('SELECT status FROM alert_incident WHERE id = ?', [$incident]))->toBe('open');
});

// A rule edited through the rule page while the evaluator runs: the
// edit commits after the evaluator read its batch and before it locked
// the rule. Each case breaches on the old definition, so a run that
// evaluated the old row would write its state or open an incident.
test('an edited series with an open incident is left for the next run and alerts again', function (): void {
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 1, 'consecutive_breaches' => 1, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW - 300]);
    sample(101, NOW, 95.0);
    $revision = $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '';

    $report = evaluate(NOW, function () use ($rule, $revision): void {
        $this->rules->update(VIEWER, $rule, $revision, threshold(301));
    });

    expect(rows('alert_rule_state'))->toBe(0, 'No state from the old series is written over the edit.')
        ->and(typed($this->database->fetchAssociative('SELECT status, active_rule_id FROM alert_incident WHERE id = ?', [$incident]) ?: []))->toBe(['status' => 'orphaned', 'active_rule_id' => null])
        ->and(rows('alert_notification'))->toBe(0)
        ->and([$report->evaluated, $report->changed, $report->failed])->toBe([0, 1, 0]);

    sample(301, NOW + 300, 96.0);
    $next = evaluate(NOW + 300);

    expect([$next->evaluated, $next->changed, $next->failed])->toBe([1, 0, 0])
        ->and(array_map(typed(...), $this->database->fetchAllNumeric('SELECT status, local_data_id FROM alert_incident WHERE active_rule_id = ?', [$rule])))->toBe([['open', 301]], 'The moved rule opens an incident on its new series.')
        ->and($this->database->fetchAllNumeric('SELECT kind, observed_value, threshold FROM alert_notification'))->toBe([['opened', 96.0, 90.0]]);
});

test('an edited series one breach short opens nothing', function (): void {
    $rule = insertRule(101);
    $this->database->update('alert_rule', ['for_cycles' => 2], ['id' => $rule]);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 0, 'consecutive_breaches' => 1, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW - 300]);
    sample(101, NOW, 95.0);
    $revision = $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '';

    $report = evaluate(NOW, function () use ($rule, $revision): void {
        $this->rules->update(VIEWER, $rule, $revision, threshold(301));
    });

    expect(rows('alert_incident'))->toBe(0, 'No incident is recorded on the new series with the old series\' rate.')
        ->and(rows('alert_notification'))->toBe(0, 'No opened mail is queued.')
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and($report->changed)->toBe(1);
});

test('a threshold edited during the run is not evaluated with the old threshold', function (): void {
    $rule = insertRule(101);
    sample(101, NOW, 95.0);
    $revision = $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '';
    $raised = RuleSubmission::definition(['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '99', 'clear_threshold' => '80']);

    $report = evaluate(NOW, function () use ($rule, $revision, $raised): void {
        $this->rules->update(VIEWER, $rule, $revision, $raised);
    });

    expect(rows('alert_incident'))->toBe(0, '95 breached the old trigger of 90, not the new 99.')
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and([$report->evaluated, $report->changed])->toBe([0, 1]);

    expect(evaluate(NOW)->evaluated)->toBe(1)
        ->and(rows('alert_incident'))->toBe(0)
        ->and(typed($this->database->fetchAssociative('SELECT incident_open, consecutive_breaches FROM alert_rule_state WHERE rule_id = ?', [$rule]) ?: []))->toBe(['incident_open' => 0, 'consecutive_breaches' => 0]);
});

test('a data source deleted during the run writes nothing', function (): void {
    $rule = insertRule(101);
    sample(101, NOW, 95.0);

    $report = evaluate(NOW, function (): void {
        // As lib/api_data_source.php removes a data source, without touching alert_rule.
        $this->database->executeStatement('DELETE FROM data_template_rrd WHERE local_data_id = 101');
        $this->database->executeStatement('DELETE FROM data_local WHERE id = 101');
    });

    expect(rows('alert_incident'))->toBe(0, 'A rate still fresh after its data source was deleted opens nothing.')
        ->and(rows('alert_notification'))->toBe(0)
        ->and(rows('alert_rule_state'))->toBe(0)
        ->and(rows('alert_rule'))->toBe(1, 'The rule stays, for the operator to move or delete.')
        ->and(evaluate(NOW)->orphaned)->toBe(0, 'Nothing was left for the orphan sweep.')
        ->and((int) $this->database->fetchOne('SELECT id FROM alert_rule'))->toBe($rule)
        ->and([$report->evaluated, $report->changed])->toBe([0, 1]);
});

test('a state ended during the run is not written back', function (): void {
    // Moved to another series and back: the rule row reads as it did, but its state and incident were ended.
    $rule = insertRule(101);
    $incident = openIncident($rule);
    $this->database->insert('alert_rule_state', ['rule_id' => $rule, 'incident_open' => 1, 'consecutive_breaches' => 1, 'consecutive_oks' => 0, 'is_unknown' => 0, 'last_observed_at' => NOW - 300]);
    sample(101, NOW, 95.0);

    $report = evaluate(NOW, function () use ($rule): void {
        $this->rules->update(VIEWER, $rule, $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '', threshold(301));
        $this->rules->update(VIEWER, $rule, $this->ruleCatalog->find(VIEWER, $rule)?->revision ?? '', threshold(101));
    });

    expect(rows('alert_rule_state'))->toBe(0, 'An open state is not written back over the ended incident.')
        ->and($this->database->fetchOne('SELECT status FROM alert_incident WHERE id = ?', [$incident]))->toBe('orphaned')
        ->and([$report->evaluated, $report->changed])->toBe([0, 1]);

    sample(101, NOW + 300, 96.0);
    expect(evaluate(NOW + 300)->evaluated)->toBe(1)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_incident WHERE active_rule_id = ?', [$rule]))->toBe(1, 'The rule alerts again.');
});

/** One evaluator run at $now on this connection, with $edit committed between its batch reads and the rule's transaction. */
function evaluate(int $now, ?\Closure $edit = null): EvaluationReport
{
    if (test()->database->fetchOne("SELECT value FROM settings WHERE name = 'dsstats_enable'") === false) {
        test()->database->insert('settings', ['name' => 'dsstats_enable', 'value' => 'on']);
        foreach ([101, 201, 301] as $localDataId) {
            test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'rrd_step' => 300, 'name' => 'ds ' . $localDataId]);
        }
    }
    test()->database->executeStatement("SET time_zone = '+00:00'");
    $evaluate = new EvaluateRules(
        new DsstatsRateSource(test()->database),
        new DsstatsBaselineSource(test()->database),
        new DbalRuleRepository(test()->database),
        new RacingStates(new DbalRuleStateStore(test()->database), $edit),
        new DbalIncidentRepository(test()->database),
        new DbalNotificationQueue(test()->database),
        new DbalEvaluationCursor(test()->database),
        new MockClockAdapter(new MockClock('@' . $now)),
        new DbalTransactionRunner(test()->database),
        new RecordingLogger(),
    );

    return $evaluate(100, 30.0);
}

/** One dsstats cycle for the series, written as dsstats_poller_output() writes it. */
function sample(int $localDataId, int $time, float $rate): void
{
    test()->database->executeStatement("SET time_zone = '+00:00'");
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

function connect(): Connection
{
    $dsn = (string) getenv('KADUPUL_TEST_MYSQL_DSN');
    parse_str(str_replace(';', '&', substr($dsn, strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $connection = DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => is_string($target['host'] ?? null) ? $target['host'] : '127.0.0.1',
        'port' => (int) ($target['port'] ?? 3306),
        'user' => (string) (getenv($prefix . 'USER') ?: 'root'),
        'password' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        'charset' => 'utf8mb4',
    ]);
    // The legacy session modes (lib/database.php) so the shipped zero-date DDL loads on MySQL too.
    $connection->executeStatement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");

    return $connection;
}

function threshold(int $localDataId, string $name = 'traffic_in'): RuleDefinition
{
    return RuleSubmission::definition(['kind' => 'threshold', 'local_data_id' => (string) $localDataId, 'rrd_name' => $name, 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '90', 'clear_threshold' => '80']);
}

function insertRule(int $localDataId): int
{
    test()->database->insert('alert_rule', ['local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'kind' => 'threshold', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'for_cycles' => 1, 'owner_id' => 1]);

    return (int) test()->database->lastInsertId();
}

/** An open incident recording its rule's current series, as DbalIncidentRepository::open() writes it. */
function openIncident(int $rule): int
{
    test()->database->executeStatement(
        'INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at, local_data_id, rrd_name, rule_kind) SELECT id, ?, id, ?, local_data_id, rrd_name, kind FROM alert_rule WHERE id = ?',
        ['open', NOW - 600, $rule],
    );

    return (int) test()->database->lastInsertId();
}

function rows(string $table): int
{
    return (int) test()->database->fetchOne('SELECT COUNT(*) FROM ' . $table);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function typed(array $row): array
{
    return array_map(static fn(mixed $value): mixed => is_string($value) && preg_match('/\A-?[0-9]+\z/', $value) === 1 ? (int) $value : $value, $row);
}

/**
 * Runs $edit once, after the batch's rules and states were read and before
 * any rule's transaction, as an edit another session commits would.
 */
final class RacingStates implements RuleStateStore
{
    public function __construct(private readonly RuleStateStore $inner, private ?\Closure $edit) {}

    public function load(array $ruleIds): array
    {
        $states = $this->inner->load($ruleIds);
        if ($this->edit !== null) {
            ($this->edit)();
            $this->edit = null;
        }

        return $states;
    }

    public function lock(int $ruleId): RuleState|UnusableRuleRecord|null
    {
        return $this->inner->lock($ruleId);
    }

    public function save(int $ruleId, RuleState $state): void
    {
        $this->inner->save($ruleId, $state);
    }

    public function delete(array $ruleIds): void
    {
        $this->inner->delete($ruleIds);
    }
}
