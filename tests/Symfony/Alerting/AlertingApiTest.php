<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\AlertingApi;

use Kadupul\Tests\IdentityAccess\ApiTestCase;

// Incidents and alert rules over /v1, from the firewall to the cacti.sql tables.

abstract class AlertingApiFixture extends ApiTestCase
{
    protected const array TABLES = [...parent::TABLES, 'host', 'graph_local', 'data_local', 'data_template_rrd', 'user_auth_perms', 'user_auth_group_perms', 'alert_rule', 'alert_incident', 'alert_notification'];
    protected const int OPENED = 1_799_990_000;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([29, 30] as $realm) {
            $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => $realm]);
        }
        foreach ([1 => 'core', 2 => 'payroll'] as $id => $name) {
            $this->database->insert('host', ['id' => $id, 'description' => $name, 'hostname' => "192.0.2.$id", 'snmp_community' => 'secret-community', 'notes' => 'secret note']);
            $this->database->insert('data_local', ['id' => $id * 100 + 1, 'host_id' => $id]);
            $this->database->insert('data_template_rrd', ['local_data_id' => $id * 100 + 1, 'data_source_name' => 'traffic_in']);
        }
        $this->rule(5, 101, ['comparator' => 'gt', 'trigger_threshold' => 90.5, 'clear_threshold' => 80, 'for_cycles' => 3]);
        $this->rule(6, 201, ['kind' => 'baseline', 'baseline_direction' => 'above', 'baseline_deviations' => 3, 'baseline_clear_deviations' => 2.5, 'baseline_floor' => 0.25, 'baseline_min_samples' => 6]);
        $this->incident(1, 5, 101, ['status' => 'closed', 'ended_at' => self::OPENED + 60]);
        $this->incident(2, 5, 101, ['status' => 'acknowledged', 'active_rule_id' => 5, 'acknowledged_at' => self::OPENED + 30, 'acknowledged_by' => 1]);
        $this->incident(3, 6, 201, ['status' => 'open', 'active_rule_id' => 6]);
    }

    /** @param array<string, float|int|string> $values */
    protected function rule(int $id, int $source, array $values): void
    {
        $this->database->insert('alert_rule', $values + ['id' => $id, 'local_data_id' => $source, 'rrd_name' => 'traffic_in']);
    }

    /** @param array<string, int|string> $values */
    protected function incident(int $id, int $rule, int $source, array $values): void
    {
        $this->database->insert('alert_incident', $values + ['id' => $id, 'rule_id' => $rule, 'opened_at' => self::OPENED, 'local_data_id' => $source, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
        $this->database->insert('alert_notification', ['incident_id' => $id, 'kind' => 'opened', 'queued_at' => 1, 'next_attempt_at' => 1, 'last_error' => 'secret mail error', 'observed_value' => 1, 'threshold' => 1]);
    }

    /** Account 2 holds the realms given and may see only device 1. */
    protected function addScopedAccount(int ...$realms): void
    {
        $this->addUser(2, 'scoped', $realms);
        $this->database->update('user_auth', ['policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2], ['id' => 2]);
        $this->database->insert('user_auth_perms', ['user_id' => 2, 'item_id' => 1, 'type' => 3]);
    }
}

uses(AlertingApiFixture::class);

test('incidents are listed newest first', function (): void {
    expect($this->get('/v1/incidents'))->toBe([
        'incidents' => [
            ['name' => 'incidents/3', 'state' => 'OPEN', 'alertRule' => 'alertRules/6', 'dataSourceId' => 201, 'rrdName' => 'traffic_in', 'openTime' => '2027-01-15T05:13:20Z', 'endTime' => null, 'acknowledgeTime' => null, 'acknowledgedBy' => null],
            ['name' => 'incidents/2', 'state' => 'ACKNOWLEDGED', 'alertRule' => 'alertRules/5', 'dataSourceId' => 101, 'rrdName' => 'traffic_in', 'openTime' => '2027-01-15T05:13:20Z', 'endTime' => null, 'acknowledgeTime' => '2027-01-15T05:13:50Z', 'acknowledgedBy' => 'admin'],
            ['name' => 'incidents/1', 'state' => 'CLOSED', 'alertRule' => 'alertRules/5', 'dataSourceId' => 101, 'rrdName' => 'traffic_in', 'openTime' => '2027-01-15T05:13:20Z', 'endTime' => '2027-01-15T05:14:20Z', 'acknowledgeTime' => null, 'acknowledgedBy' => null],
        ],
        'nextPageToken' => null,
    ])
        ->and((string) $this->response()->getContent())->not->toContain('secret');
});

test('alert rules are listed with their condition', function (): void {
    expect($this->get('/v1/alertRules'))->toBe([
        'alertRules' => [
            [
                'name' => 'alertRules/5', 'type' => 'THRESHOLD', 'deviceDisplayName' => 'core', 'dataSourceId' => 101, 'rrdName' => 'traffic_in',
                'threshold' => ['comparator' => 'GREATER_THAN', 'triggerValue' => 90.5, 'clearValue' => 80, 'cycles' => 3],
                'baseline' => null, 'activeIncident' => 'incidents/2',
            ],
            [
                'name' => 'alertRules/6', 'type' => 'BASELINE', 'deviceDisplayName' => 'payroll', 'dataSourceId' => 201, 'rrdName' => 'traffic_in',
                'threshold' => null,
                'baseline' => ['direction' => 'ABOVE', 'deviations' => 3, 'clearDeviations' => 2.5, 'deviationFloor' => 0.25, 'minSamples' => 6, 'cycles' => 1],
                'activeIncident' => 'incidents/3',
            ],
        ],
        'nextPageToken' => null,
    ])
        ->and((string) $this->response()->getContent())->not->toContain('secret');
});

test('every comparator and direction has a name', function (): void {
    foreach (['ge' => 80, 'lt' => 99, 'le' => 99] as $comparator => $clear) {
        $this->rule(10 + $clear + ord($comparator[1]), 101, ['comparator' => $comparator, 'trigger_threshold' => 90, 'clear_threshold' => $clear]);
    }
    foreach (['below', 'both'] as $index => $direction) {
        $this->rule(300 + $index, 101, ['kind' => 'baseline', 'baseline_direction' => $direction, 'baseline_deviations' => 3, 'baseline_clear_deviations' => 2, 'baseline_floor' => 1, 'baseline_min_samples' => 4]);
    }
    $rules = $this->get('/v1/alertRules')['alertRules'];
    $comparators = array_filter(array_column(array_filter(array_column($rules, 'threshold')), 'comparator'));
    $directions = array_column(array_filter(array_column($rules, 'baseline')), 'direction');
    sort($comparators);
    sort($directions);

    expect($comparators)->toBe(['GREATER_OR_EQUAL', 'GREATER_THAN', 'LESS_OR_EQUAL', 'LESS_THAN'])
        ->and($directions)->toBe(['ABOVE', 'BELOW', 'BOTH']);
});

test('a row that cannot be read is listed, not hidden', function (): void {
    $this->incident(4, 5, 101, ['status' => 'sideways']);
    $this->incident(5, 5, 101, ['status' => 'orphaned', 'ended_at' => self::OPENED + 5]);
    $this->rule(7, 101, ['kind' => 'sideways']);
    $incidents = array_column($this->get('/v1/incidents')['incidents'], null, 'name');
    $rules = array_column($this->get('/v1/alertRules')['alertRules'], null, 'name');

    expect($incidents['incidents/4'])->toBe(['name' => 'incidents/4', 'state' => 'STATE_UNSPECIFIED', 'alertRule' => 'alertRules/5', 'dataSourceId' => 101, 'rrdName' => 'traffic_in', 'openTime' => null, 'endTime' => null, 'acknowledgeTime' => null, 'acknowledgedBy' => null])
        ->and($incidents['incidents/5']['state'])->toBe('ORPHANED')
        ->and($rules['alertRules/7'])->toMatchArray(['type' => 'TYPE_UNSPECIFIED', 'threshold' => null, 'baseline' => null, 'activeIncident' => null]);
});

test('ended incidents can be left out', function (string $query, array $expected): void {
    expect(array_column($this->get('/v1/incidents' . $query)['incidents'], 'name'))->toBe($expected);
})->with([
    ['?active=true', ['incidents/3', 'incidents/2']],
    ['?active=false', ['incidents/1']],
    ['?active=', ['incidents/3', 'incidents/2', 'incidents/1']],
]);

test('pages follow each other until the last', function (string $list): void {
    $all = array_column($this->get('/v1/' . $list)[$list], 'name');
    $names = [];
    $uri = "/v1/$list?pageSize=1";
    for ($token = ''; $token !== null; $token = $page['nextPageToken']) {
        $page = $this->get($uri . ($token === '' ? '' : '&pageToken=' . $token));
        $names = [...$names, ...array_column($page[$list], 'name')];
    }

    expect($names)->toBe($all)->and(count($all))->toBeGreaterThan(1);
})->with(['incidents', 'alertRules']);

test('a list request that cannot be read names the field', function (string $uri, string $field): void {
    $error = $this->get('/v1/' . $uri)['error'];

    expect($error['code'])->toBe(400)
        ->and(array_column($error['details'][0]['fieldViolations'], 'field'))->toBe([$field]);
})->with([['incidents?active=yes', 'active'], ['incidents?active[]=true', 'active'], ['alertRules?active=true', 'active'], ['alertRules?pageToken=x', 'pageToken']]);

test('an account sees the alerts of the devices the web shows it', function (): void {
    $this->addScopedAccount(8, 29, 30);
    // Rule 5 has moved to a data source of a device account 2 may not see.
    $this->database->update('alert_rule', ['local_data_id' => 201], ['id' => 5]);
    $this->rule(8, 101, ['comparator' => 'gt', 'trigger_threshold' => 1, 'clear_threshold' => 1]);

    $incidents = $this->get('/v1/incidents', 2)['incidents'];
    expect(array_column($incidents, 'alertRule', 'name'))->toBe(['incidents/2' => null, 'incidents/1' => null])
        ->and(array_column($this->get('/v1/alertRules', 2)['alertRules'], 'name'))->toBe(['alertRules/8']);
});

test('each list needs its own realm and the console', function (): void {
    foreach ([[8, 29], [8, 30], [29, 30]] as $index => $realms) {
        $this->addUser(10 + $index, 'account ' . $index, $realms);
    }
    $status = function (string $list, ?int $account): int {
        $this->get('/v1/' . $list, $account);

        return $this->response()->getStatusCode();
    };

    expect($status('alertRules', 10))->toBe(200)
        ->and($status('incidents', 10))->toBe(403)
        ->and($status('alertRules', 11))->toBe(403)
        ->and($status('incidents', 11))->toBe(200)
        ->and($status('alertRules', 12))->toBeIn([401, 403])
        ->and($status('incidents', 12))->toBeIn([401, 403])
        ->and($status('incidents', null))->toBe(401)
        ->and($status('alertRules', null))->toBe(401);
});
