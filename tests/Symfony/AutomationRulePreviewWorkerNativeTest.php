<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Automation\Domain\RulePreviewFilters;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged graph and tree rule preview workers against cacti.sql, in
 * a signed-in native session, and compares their lists with those that
 * automation_graph_rules.php and automation_tree_rules.php printed. It also
 * covers the refusals of the column list of the graph rule editor.
 */
abstract class AutomationRulePreviewWorkerNativeFixture extends TestCase
{
    use NativeWorkerCandidate;

    use UnremovableWorkerBuffer;

    protected const int ACTOR = 9;

    protected const array DEVICE_COLUMNS = ['Description', 'Hostname', 'Device Template Name', 'Status'];

    protected string $session = '';

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('rule-preview', 'bin/automation-rule-preview.php');
        if (self::$candidate !== '') {
            mkdir(self::$candidate . '/sessions', 0700);
        }
    }

    /**
     * Graph rule 50 and tree rules 60 (devices) and 61 (graphs) select by the
     * 10.0.0 network or by title. Device 8 is removed, 9 is in another network,
     * and account 9 may not see device 10. Tree rule 62 selects nothing.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_rule_preview_');
        // An installed system: include/auth.php sends any other version to the installer.
        $this->db->prepare('UPDATE version SET cacti = ?')->execute([trim((string) file_get_contents(self::$candidate . '/include/cacti_version'))]);
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1'), ('num_rows_table', '15'), ('i18n_language_support', '0');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES (9, 'operator', 'fixture-hash', 0, 'Operator', 'on', 2, 1, 1, 1);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 23);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (9, 10, 3), (9, 2, 4);
            DELETE FROM host_template;
            INSERT INTO host_template (id, hash, name) VALUES (1, 'a', 'Linux <x>'), (2, 'b', 'Switch');
            INSERT INTO host (id, host_template_id, description, hostname, status, disabled, deleted, snmp_community) VALUES
                (5, 1, 'Alpha', '10.0.0.9', 3, '', '', 'secret'), (6, 0, 'Beta <b>', '10.0.0.10', 1, '', '', ''), (7, 2, 'Gamma', '10.0.0.11', 3, 'on', '', ''),
                (8, 1, 'Removed', '10.0.0.12', 3, '', 'on', ''), (9, 1, 'Outside', '192.0.2.1', 3, '', '', ''), (10, 1, 'Delta', '10.0.0.100', 0, '', '', '');
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, 'a', 'Traffic', '', ''), (2, 'b', 'Unseen', '', '');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index) VALUES
                (21, 1, 5, 40, 12, '2'), (22, 1, 8, 0, 0, ''), (23, 0, 0, 0, 0, ''), (24, 1, 6, 0, 0, ''), (25, 1, 5, 40, 13, '10');
            INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (0, 1, 'Traffic', ''), (21, 1, 't', 'Alpha - load <in>'),
                (22, 1, 't', 'Removed - load'), (23, 0, 't', 'Site load'), (24, 1, 't', 'Beta - traffic'), (25, 1, 't', 'Alpha - errors');
            INSERT INTO automation_graph_rules (id, name, snmp_query_id, graph_type_id, enabled) VALUES (50, 'Interfaces', 40, 12, 'on'), (51, 'No criteria', 40, 12, 'on'), (52, 'No file', 41, 12, 'on'), (53, 'Not polled', 42, 12, 'on');
            INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (60, 'Devices', 1, 0, 3, 1, 'on'), (61, 'Graphs', 1, 0, 2, 1, 'on'), (62, 'No criteria', 1, 0, 3, 1, 'on');
            INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES
                (50, 1, 1, 0, 'h.hostname', 3, '10.0.0.'), (52, 1, 1, 0, 'h.hostname', 3, '10.0.0.'), (53, 1, 1, 0, 'h.hostname', 3, '10.0.0.'),
                (60, 3, 1, 0, 'h.hostname', 3, '10.0.0.'), (60, 1, 1, 0, 'h.hostname', 3, '192.'), (61, 3, 1, 0, 'gtg.title_cache', 1, 'load')");
    }

    /** Data query 40 reads interface.xml and was polled, 41 names no file and 42 was never polled. Graph 21 shows index 2 of device 5. */
    protected function dataQueries(): void
    {
        $this->db->exec("INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES
                (40, 'a', '<path_cacti>/resource/snmp_queries/interface.xml', 'Interfaces', '', 0, 2), (41, 'b', '<path_cacti>/resource/snmp_queries/absent.xml', 'Absent', '', 0, 2),
                (42, 'c', '<path_cacti>/resource/snmp_queries/interface.xml', 'Not polled', '', 0, 2);
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (12, 'a', 40, 'In', 1), (13, 'b', 40, 'Errors', 1);
            INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES
                (5, 40, 'ifOperStatus', 'Up', '10', ''), (5, 40, 'ifDescr', 'eth9', '10', ''), (5, 40, 'ifOperStatus', 'Up', '2', ''), (5, 40, 'ifDescr', 'eth <1>', '2', ''),
                (5, 40, 'ifOperStatus', 'Down', '1', ''), (5, 40, 'ifDescr', 'eth1', '1', ''), (6, 40, 'ifOperStatus', 'Up', '1', ''), (6, 40, 'ifDescr', 'eth0', '1', ''),
                (9, 40, 'ifOperStatus', 'Up', '1', ''), (9, 40, 'ifDescr', 'other', '1', ''), (5, 40, 'notInTheFile', 'x', '1', ''), (5, 41, 'ifDescr', 'x', '1', '');
            INSERT INTO automation_graph_rule_items (rule_id, sequence, operation, field, operator, pattern) VALUES (50, 1, 0, 'ifOperStatus', 7, 'Up');
            INSERT INTO data_local (id, data_template_id, host_id, snmp_query_id, snmp_index) VALUES (31, 0, 5, 40, '2'), (35, 0, 5, 40, '10');
            INSERT INTO data_template_data (id, local_data_id, name, name_cache) VALUES (311, 31, 'x', 'x'), (351, 35, 'x', 'x');
            INSERT INTO data_template_rrd (id, hash, local_data_id) VALUES (312, 'a', 31), (352, 'b', 35);
            INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES (21, 312), (25, 352);
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) SELECT MIN(id), 311, '12' FROM data_input_fields WHERE type_code = 'output_type';
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) SELECT MIN(id), 351, '13' FROM data_input_fields WHERE type_code = 'output_type'");
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    protected function page(string $family, int $rule, string $panel, array $options = []): ?array
    {
        $nonce = bin2hex(random_bytes(16));
        $process = $this->preview($family, ['rule' => $rule, 'panel' => $panel, 'options' => RulePreviewFilters::from($options)->query(), 'nonce' => $nonce]);
        self::assertSame(['', 0], [$process->getErrorOutput(), $process->getExitCode()]);
        $answer = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'ok', 'actor' => self::ACTOR, 'rule' => $rule, 'panel' => $panel, 'nonce' => $nonce], array_diff_key($answer, ['page' => 1]));

        return $answer['page'];
    }

    /** @param array<string, mixed> $command */
    protected function preview(string $family, array $command): Process
    {
        $page = '/fixture/automation_' . $family . '_rules.php';

        return $this->start('bin/legacy-' . $family . '-rule-preview.php', json_encode($command + ['actor' => self::ACTOR, 'credential' => hash('sha256', 'fixture-hash'),
            'session_id' => $this->session(), 'session_path' => self::$candidate . '/sessions', 'page_path' => $page, 'nonce' => str_repeat('a', 32),
            'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'], 'cookies' => [], 'query' => []], JSON_THROW_ON_ERROR));
    }

    /** @return array{int, array<string, mixed>} the exit status and the answer, which is empty when there is none */
    protected function fields(string $command): array
    {
        $process = $this->start('bin/legacy-automation-rule-fields.php', $command);
        self::assertSame('', $process->getErrorOutput());
        $answer = explode('KADUPUL_AUTOMATION_RULE_FIELDS_RESULT=', $process->getOutput(), 2)[1] ?? '{}';

        return [(int) $process->getExitCode(), json_decode($answer, true, 8, JSON_THROW_ON_ERROR)];
    }

    protected function start(string $worker, string $command): Process
    {
        return (new ApplicationWorker(self::$candidate, $worker))->run($command, ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => '1']);
    }

    /** Signs the account in as the application does, once for each test. */
    protected function session(): string
    {
        if ($this->session === '') {
            $seed = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'], null, [
                'KADUPUL_BROWSER_DENIAL_WORKER_DSN' => preg_replace('/;dbname=[^;]*/', '', self::$dsn) . ';dbname=' . $this->schema,
            ], json_encode(['root' => realpath(self::$candidate), 'actor' => self::ACTOR, 'credential' => hash('sha256', 'fixture-hash'), 'database' => false], JSON_THROW_ON_ERROR));
            $seed->mustRun();
            $this->session = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
        }

        return $this->session;
    }
}

pest()->extend(AutomationRulePreviewWorkerNativeFixture::class);

test('matching devices follow the rule the filters and the order', function (): void {
    $page = $this->page('graph', 50, 'devices');
    expect(array_intersect_key($page, array_flip(['columns', 'rows', 'links', 'total', 'choices'])))->toBe([
        'columns' => [...self::DEVICE_COLUMNS, 'ID', 'Graphs', 'Data Sources'],
        'rows' => [
            ['Alpha', '10.0.0.9', 'Linux <x>', 'Up', '5', '2', '0'],
            ['Beta <b>', '10.0.0.10', '', 'Down', '6', '1', '0'],
            ['Delta', '10.0.0.100', 'Linux <x>', 'Unknown', '10', '0', '0'],
            ['Gamma', '10.0.0.11', 'Switch', 'Disabled', '7', '0', '0'],
        ],
        'links' => array_map(static fn(int $id): array => ['device' => $id, 'graph' => 0], [5, 6, 10, 7]),
        'total' => 4,
        'choices' => ['host_template_id' => ['1' => 'Linux <x>', '2' => 'Switch']],
    ]);
    expect($page['per_page'])->toBe(15, 'the default of the settings');

    $names = fn(array $options, int $rule = 50): array => array_column($this->page('graph', $rule, 'devices', $options)['rows'], 0);
    foreach ([
        'any status' => [['host_status' => -1], ['Alpha', 'Beta <b>', 'Delta', 'Gamma']],
        'disabled' => [['host_status' => -2], ['Gamma']],
        'enabled' => [['host_status' => -3], ['Alpha', 'Beta <b>', 'Delta']],
        'not up' => [['host_status' => -4], ['Beta <b>', 'Delta', 'Gamma']],
        'up' => [['host_status' => 3], ['Alpha']],
        'without a template' => [['host_template_id' => 0], ['Beta <b>']],
        'of a template' => [['host_template_id' => 1], ['Alpha', 'Delta']],
        'searched by hostname' => [['filter' => '0.0.10'], ['Beta <b>', 'Delta']],
        'searched by template' => [['filter' => 'switch'], ['Gamma']],
        'searched by a quote' => [['filter' => "'"], []],
        'ordered by address' => [['sort_column' => 'hostname', 'sort_direction' => 'DESC'], ['Delta', 'Gamma', 'Beta <b>', 'Alpha']],
        'ordered by a graph column' => [['sort_column' => 'title_cache'], ['Alpha', 'Beta <b>', 'Delta', 'Gamma']],
    ] as $case => [$options, $expected]) {
        expect($names($options))->toBe($expected, $case);
    }
    expect($names([], 51))->toBe([], 'a rule without criteria selects nothing');

    $second = $this->page('graph', 50, 'devices', ['rows' => 3, 'page' => 2]);
    expect([array_column($second['rows'], 0), $second['total'], $second['per_page']])->toBe([['Gamma'], 4, 3]);
    $this->db->exec("UPDATE settings SET value = '0' WHERE name = 'num_rows_table'");
    $this->session = ''; // a session keeps the settings that it read
    expect($this->page('graph', 50, 'devices')['per_page'])->toBe(25, 'an unusable default');
    expect($this->page('graph', 99, 'devices'))->toBeNull('an unknown rule');
    expect($this->page('graph', 60, 'devices'))->toBeNull('a rule of the other kind');
});

test('matching objects show which graphs exist', function (): void {
    $this->dataQueries();
    $page = $this->page('graph', 50, 'graphs');
    expect(array_intersect_key($page, array_flip(['columns', 'rows', 'links', 'total', 'choices'])))->toBe([
        'columns' => ['Hostname', 'Device Status', 'Exists', 'Status', 'Description'],
        'rows' => [['10.0.0.10', 'Down', 'No', 'Up', 'eth0'], ['10.0.0.9', 'Up', 'Yes', 'Up', 'eth <1>'], ['10.0.0.9', 'Up', 'No', 'Up', 'eth9']],
        'links' => array_fill(0, 3, ['device' => 0, 'graph' => 0]),
        'total' => 3,
        'choices' => [],
    ]);

    $found = $this->page('graph', 50, 'graphs', ['filter' => 'eth', 'rows' => 1, 'page' => 2]);
    expect([array_column($found['rows'], 4), $found['total'], $found['per_page']])->toBe([['eth <1>'], 3, 1]);
    expect($this->page('graph', 50, 'graphs', ['filter' => 'nothing'])['rows'])->toBe([]);

    // Without a creation criterion every object of the devices is listed.
    $this->db->exec('DELETE FROM automation_graph_rule_items WHERE rule_id = 50');
    expect(array_column($this->page('graph', 50, 'graphs')['rows'], 4))->toBe(['eth0', 'eth1', 'eth <1>', 'eth9']);

    $this->db->exec("INSERT INTO automation_graph_rule_items (rule_id, sequence, operation, field, operator, pattern) VALUES (50, 1, 0, 'ifAlias', 1, 'x')");
    foreach ([[50, 5, 'a criterion on a column that no device reported'], [52, 3, 'a data query without its file'], [53, 3, 'a data query that no device was polled for']] as [$rule, $columns, $case]) {
        $page = $this->page('graph', $rule, 'graphs');
        expect([$page['rows'], $page['total'], count($page['columns'])])->toBe([[], 0, $columns], $case);
    }
});

test('a tree rule lists the devices or graphs it selects', function (): void {
    expect(array_column($this->page('tree', 60, 'objects')['rows'], 0))->toBe(['Alpha', 'Beta <b>', 'Delta', 'Gamma']);
    expect($this->page('tree', 62, 'objects')['rows'])->toBe([], 'a rule without criteria');
    expect($this->page('tree', 50, 'objects'))->toBeNull('an unknown rule');

    $page = $this->page('tree', 61, 'objects', ['sort_column' => 'local_graph_id']);
    expect(array_intersect_key($page, array_flip(['columns', 'rows', 'links', 'total', 'choices'])))->toBe([
        'columns' => ['Device Description', 'Hostname', 'Device Template Name', 'Status', 'Graph Title', 'Graph ID', 'Graph Template Name'],
        'rows' => [
            ['Alpha', '10.0.0.9', 'Linux <x>', 'Up', 'Alpha - load <in>', '21', 'Traffic'],
            ['Removed', '10.0.0.12', 'Linux <x>', 'Up', 'Removed - load', '22', 'Traffic'],
            ['', '', '', 'Unknown', 'Site load', '23', ''],
        ],
        'links' => [['device' => 5, 'graph' => 21], ['device' => 8, 'graph' => 22], ['device' => 0, 'graph' => 23]],
        'total' => 3,
        // Only what the account may see: no removed or disabled device, not device 10 and not template 2.
        'choices' => ['host_id' => ['5' => 'Alpha', '6' => 'Beta <b>', '9' => 'Outside'], 'template_id' => ['1' => 'Traffic']],
    ]);

    foreach ([
        'without a device' => [['host_id' => 0], ['23']], 'of a device' => [['host_id' => 5], ['21']],
        'without a template' => [['template_id' => 0], ['23']], 'of a template' => [['template_id' => 1], ['21', '22']],
        'searched by title' => [['filter' => 'site'], ['23']], 'searched by template' => [['filter' => 'traf'], ['21', '22']],
    ] as $case => [$options, $expected]) {
        expect(array_column($this->page('tree', 61, 'objects', $options + ['sort_column' => 'local_graph_id'])['rows'], 5))->toBe($expected, $case);
    }
});

test('a tree rule shows the branches it would create', function (): void {
    $item = $this->db->prepare('INSERT INTO automation_tree_rule_items (id, rule_id, sequence, field, search_pattern, replace_pattern) VALUES (?, ?, 1, ?, ?, ?)');
    foreach ([
        [70, 60, 'h.description', '^(\w+).*$', 'Site\n${1}'], [71, 60, 'ht.name', '^(.*)$', '$1'], [72, 60, 'gt.name', '', ''], [73, 60, 'h.snmp_community', '^(.*)$', '$1'],
        [74, 60, '0', 'Fixed', ''], [75, 60, 'h.absent', '', ''], [76, 61, 'gtg.title_cache', '^(.*) - (.*)$', '${2}\n${1}'], [77, 60, 'description', '', ''],
        [78, 60, 'h.description', '(', ''], [79, 60, '', '', ''],
    ] as $row) {
        $item->execute($row);
    }

    $page = $this->page('tree', 60, 'trees', ['item' => 70]);
    expect($page['columns'])->toBe([...self::DEVICE_COLUMNS, 'h.description', 'Resulting Branch']);
    expect(array_map(static fn(array $row): array => array_slice($row, 4), $page['rows']))->toBe([['Alpha', 'Site / Alpha'], ['Beta <b>', 'Site / Beta'], ['Delta', 'Site / Delta'], ['Gamma', 'Site / Gamma']]);
    expect(array_column($this->page('tree', 60, 'trees', ['item' => 71])['rows'], 5))->toBe(['Linux <x>', '', 'Linux <x>', 'Switch'], 'a device without a template');
    expect(array_column($this->page('tree', 60, 'trees', ['item' => 78])['rows'], 5))->toBe(['', '', '', ''], 'a pattern that PCRE refuses');
    expect(array_column($this->page('tree', 60, 'trees', ['item' => 70, 'host_status' => -2])['rows'], 0))->toBe(['Gamma']);

    // Graphs of a removed device or of none create no branch.
    $page = $this->page('tree', 61, 'trees', ['item' => 76]);
    expect($page['rows'])->toBe([['Alpha', '10.0.0.9', 'Linux <x>', 'Up', 'Alpha - load <in>', 'load <in> / Alpha']]);
    expect(array_keys($page['choices']))->toBe(['host_template_id']);

    foreach ([72 => 'a graph field of a device rule', 75 => 'a column that does not exist', 77 => 'a column without its table'] as $id => $case) {
        $page = $this->page('tree', 60, 'trees', ['item' => $id]);
        expect([$page['columns'], $page['rows'], $page['total'], $page['per_page']])->toBe([[], [], 0, 15], $case);
    }
    foreach ([73 => 'a device credential', 74 => 'a fixed text', 79 => 'no field', 76 => 'an item of another rule', 999 => 'an unknown item'] as $id => $case) {
        expect($this->page('tree', 60, 'trees', ['item' => $id]))->toBeNull($case);
    }
});

test('a preview needs the command the session and the realm', function (): void {
    $refused = function (array $change, string $phase, string $case): void {
        $process = $this->preview('graph', $change + ['rule' => 50, 'panel' => 'devices', 'options' => RulePreviewFilters::from([])->query()]);
        expect([$process->getExitCode(), $process->getOutput()])->toBe([1, '{"status":"failed"}'], $case);
        expect(json_decode($process->getErrorOutput(), true, 4, JSON_THROW_ON_ERROR)['phase'])->toBe($phase, $case);
    };
    foreach (['no rule' => ['rule' => 0], 'a rule as text' => ['rule' => '50'], 'the panel of a tree rule' => ['panel' => 'objects'], 'no options' => ['options' => null],
        'a short nonce' => ['nonce' => 'ab'], 'a nonce with a line end' => ['nonce' => str_repeat('a', 32) . "\n"], 'an unknown key' => ['x' => 1]] as $case => $change) {
        $refused($change, 'handoff', $case);
    }
    $refused(['options' => ['rows' => 0]], 'extensions', 'options that the page refuses');
    $refused(['credential' => str_repeat('0', 64)], 'identity', 'a session of an older password');
    $this->db->exec('RENAME TABLE automation_graph_rules TO unreadable');
    $refused([], 'extensions', 'a failed read is not an unknown rule');

    $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 23');
    $process = $this->preview('tree', ['rule' => 60, 'panel' => 'objects', 'options' => []]);
    expect([$process->getExitCode(), $process->getOutput()])->toBe([0, '{"status":"ok","actor":9,"outcome":"denied"}'], $process->getErrorOutput());
});

test('the column list of a rule is read or fails', function (): void {
    $this->dataQueries();
    [$status, $answer] = $this->fields('{"snmp_query_id":40}');
    expect([$status, $answer['status'], $answer['result']['query_id']])->toBe([0, 'ok', 40]);
    expect(array_slice($answer['result']['fields'], 0, 2))->toBe(['ifIndex' => 'ifIndex - Index', 'ifOperStatus' => 'ifOperStatus - Status']);
    self::assertArrayNotHasKey('ifInOctets', $answer['result']['fields'], 'a rule cannot match an output column');
    expect($this->fields('{"snmp_query_id":41}'))->toBe([0, ['status' => 'ok', 'result' => ['query_id' => 41, 'fields' => []]]], 'a missing file');
    expect($this->fields('{"snmp_query_id":"40"}'))->toBe([1, ['status' => 'failed', 'result' => []]]);
    expect(self::withUnremovableBuffer(fn(): array => $this->fields('{"snmp_query_id":40}')))->toBe([1, []]);
});
