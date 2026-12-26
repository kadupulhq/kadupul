<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\AutomationRuleWriterDatabase;

use PDO;

// Historical database oracle for what the retired PHP pages wrote for a
// rule's criteria: the page's own functions, run against tables made from
// cacti.sql. The rule settings forms and bulk actions already moved to Symfony;
// these are the item saves, moves, removals and the single-rule removal that
// remain (Device Selection writes of graph rules moved to Symfony too and are only
// checked to be refused), plus the realm that guards both pages. The Symfony item editors run
// the same scenarios and assert the same rows, apart from the differences listed
// in docs/migrations/automation-rules-batch.md.

const GRAPH_ACTION = 2;
const TREE_ACTION = 4;
const TABLES = ['automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rules', 'automation_tree_rule_items', 'host', 'host_template', 'host_snmp_cache', 'graph_local', 'graph_templates', 'graph_templates_graph', 'data_local', 'settings'];
const DUMP = [
    'automation_graph_rules' => 'id',
    'automation_graph_rule_items' => 'id',
    'automation_match_rule_items' => 'id',
    'automation_tree_rules' => 'id',
    'automation_tree_rule_items' => 'id',
];
const GRAPH_FUNCTIONS = ['save', 'automation_graph_rules_item_movedown', 'automation_graph_rules_item_moveup', 'automation_graph_rules_item_remove', 'automation_graph_rules_remove', 'graph_rule_settings_expired', 'graph_rule_device_criteria_moved', 'graph_rule_device_item_moved'];
const TREE_FUNCTIONS = ['automation_tree_rules_form_save', 'automation_tree_rules_item_movedown', 'automation_tree_rules_item_moveup', 'automation_tree_rules_item_remove', 'automation_tree_rules_remove', 'tree_rule_settings_expired'];

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'autorules_' . bin2hex(random_bytes(6));
    $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
    $this->admin->exec('USE `' . $this->schema . '`');
    $this->admin->exec("SET SESSION sql_mode = ''");
    $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    foreach (TABLES as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match))->toBe(1, $table);
        $this->admin->exec($match[0]);
    }
    foreach ([
        "INSERT INTO automation_graph_rules (id, name, snmp_query_id, graph_type_id, enabled) VALUES (1, 'Traffic', 1, 12, 'on'), (2, 'Disk', 3, 17, '')",
        "INSERT INTO automation_graph_rule_items (id, rule_id, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 0, 'ifOperStatus', 7, 'Up'), (2, 1, 2, 1, 'ifIP', 16, ''), (3, 1, 3, 1, 'ifHwAddr', 16, ''), (4, 2, 1, 0, 'ifOperStatus', 7, 'Up')",
        // Rule 1 owns Device Selection Criteria (type 1) and, as a tree rule, Object Selection Criteria (type 3).
        "INSERT INTO automation_match_rule_items (id, rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 1, 0, 'h.snmp_sysDescr', 8, ''), (2, 1, 1, 2, 1, 'h.snmp_version', 12, '2'), (3, 1, 3, 1, 0, 'ht.name', 1, 'Linux'), (4, 1, 3, 2, 1, 'h.hostname', 1, 'core'), (5, 2, 1, 1, 0, 'ht.name', 1, 'Linux')",
        "INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (1, 'New Device', 1, 0, 3, 1, 'on'), (2, 'New Graph', 1, 0, 2, 1, '')",
        "INSERT INTO automation_tree_rule_items (id, rule_id, sequence, field, sort_type, propagate_changes, search_pattern, replace_pattern) VALUES (1, 1, 1, 'ht.name', 1, '', '^(.*)\$', '\${1}'), (2, 1, 2, 'h.hostname', 1, 'on', 'x', ''), (3, 1, 3, '0', 2, '', 'Header', ''), (4, 2, 1, 'gtg.title_cache', 1, '', 'y', '')",
        "INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (1, 1, 'ifDescr', 'eth0', '1', ''), (1, 1, 'if''Name', 'x', '2', '')",
        // The shipped default is 'on'; the fixture does not load the settings defaults, so it is stated.
        "INSERT INTO settings (name, value) VALUES ('deletion_verification', '')",
    ] as $sql) {
        $this->admin->exec($sql);
    }
    $this->directory = sys_get_temp_dir() . '/autorules-' . bin2hex(random_bytes(6));
    mkdir($this->directory, 0700);
});

afterEach(function (): void {
    if (isset($this->schema)) {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
    if (isset($this->directory) && is_dir($this->directory)) {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }
});

test('device selection writes of a graph rule are refused because symfony owns them', function (): void {
    $before = snapshot();
    $forms = [
        ['id' => '1', 'item_id' => '0', 'sequence' => '3', 'operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'save_component_automation_match_item' => '1'],
        ['id' => '1', 'item_id' => '1', 'sequence' => '1', 'operation' => '4', 'save_component_automation_match_item' => '1'],
    ];
    foreach ($forms as $post) {
        $run = graph('save', $post);
        expect($run['tables'])->toBe($before)
            ->and($run['redirects'])->toBe(['Cache-Control: private, no-store'])
            ->and($run['output'])->toBe('This Graph Rule form has expired. Open the rule again and use its current form.')
            ->and($run['logs'])->toBe([]);
    }
    foreach (['1', ' 1'] as $type) {
        $run = graph('graph_rule_device_criteria_moved', [], ['id' => '1', 'item_id' => '1', 'rule_type' => $type]);
        expect($run['tables'])->toBe($before)
            ->and($run['output'])->toBe('This Graph Rule form has expired. Open the rule again and use its current form.');
    }
    // Graph Creation (rule type 2) and every other type still reach the legacy functions.
    $run = graph('graph_rule_device_criteria_moved', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
    expect($run['output'])->toBe('');
    // The match rows are not reachable through the move and removal functions either.
    foreach (['automation_graph_rules_item_movedown', 'automation_graph_rules_item_remove'] as $function) {
        expect(graph($function, [], ['id' => '1', 'item_id' => '1', 'rule_type' => '1'])['tables'])->toBe($before);
    }
});

test('the dispatch calls the device selection guard before any write', function (): void {
    // The switch is top-level code of the page, which the fixture cannot run (it includes auth.php),
    // so this reads its source: each Device Selection-capable action calls the guard first.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/Fixtures/automation-rule-writers/graph.php.txt');
    foreach (['item_movedown' => 'automation_graph_rules_item_movedown', 'item_moveup' => 'automation_graph_rules_item_moveup', 'item_remove' => 'automation_graph_rules_item_remove'] as $action => $writer) {
        expect(preg_match("/case '" . $action . "':\\s+graph_rule_device_criteria_moved\\(\\);\\s+" . $writer . '\\(\\);/', $source))->toBe(1, $action);
    }
    expect(preg_match("/case 'item_edit':\\s+graph_rule_device_item_moved\\(\\);\\s+top_header\\(\\);/", $source))->toBe(1);
});

test('an old device selection item link opens the symfony editor', function (): void {
    $edit = graph('graph_rule_device_item_moved', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '1']);
    $new = graph('graph_rule_device_item_moved', [], ['id' => '1', 'rule_type' => '1']);
    $list = graph('graph_rule_device_item_moved', [], ['rule_type' => '1']);
    $other = graph('graph_rule_device_item_moved', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '2']);

    expect($edit['redirects'])->toBe(['Location: app.php/automation/graph-rules/1/criteria/device/2/edit'])
        ->and($new['redirects'])->toBe(['Location: app.php/automation/graph-rules/1/criteria/device/new'])
        ->and($list['redirects'])->toBe(['Location: app.php/automation/graph-rules'])
        ->and($other['redirects'])->toBe([]);
});

test('both pages are guarded by the automation realm', function (): void {
    $realms = declaredRealms();

    expect($realms['automation_graph_rules.php'])->toBe(23)
        ->and($realms['automation_tree_rules.php'])->toBe(23);
});

test('a saved graph creation item is inserted and the editor reopens', function (): void {
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '1', 'field' => 'ifName', 'operator' => '7', 'pattern' => 'eth', 'save_component_automation_graph_rule_item' => '1']);

    expect(array_values(row($run, 'automation_graph_rule_items', 5)))->toBe(['5', '1', '4', '1', 'ifName', '7', 'eth'])
        ->and($run['redirects'])->toBe(['Location: automation_graph_rules.php?header=false&action=edit&id=1&rule_type=2'])
        ->and(messages($run))->toBe(['Save Successful.']);
});

test('a saved graph creation item replaces the stored row and keeps its rule', function (): void {
    $run = graph('save', ['id' => '1', 'item_id' => '2', 'sequence' => '9', 'operation' => '2', 'field' => 'ifAlias', 'operator' => '1', 'pattern' => 'uplink', 'save_component_automation_graph_rule_item' => '1']);

    expect(array_values(row($run, 'automation_graph_rule_items', 2)))->toBe(['2', '1', '9', '2', 'ifAlias', '1', 'uplink'])
        ->and($run['tables']['automation_graph_rule_items'])->toHaveCount(4);
});

test('a graph creation item field not in the data query is saved when it is a plain name', function (): void {
    // The legacy guard only rejects a name that quoting would change; a plain unknown name is stored.
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => 'noSuchField', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

    expect(row($run, 'automation_graph_rule_items', 5)['field'])->toBe('noSuchField');
});

test('a graph creation item field needing quotes and no column is refused without a write', function (): void {
    $before = snapshot();
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => "x' OR '1", 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Location: automation_graph_rules.php?header=false&action=edit&id=1'])
        ->and($run['logs'])->toHaveCount(1)
        ->and($run['logs'][0])->toContain('SQL Injection in Graph Automation');
});

test('a graph creation item field needing quotes is accepted when the snmp cache has it', function (): void {
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => "if'Name", 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

    expect(row($run, 'automation_graph_rule_items', 5)['field'])->toBe("if'Name");
});

test('an item with a bad sequence or operator writes nothing and reopens the editor', function (): void {
    $before = snapshot();
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => 'first', 'operation' => '0', 'field' => 'ifName', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Location: automation_graph_rules.php?header=false&action=item_edit&id=1&item_id=0&rule_type=2']);
    \PHPUnit\Framework\Assert::assertArrayHasKey('sequence', $run['errors']);
});

test('an item with a bad operator or sort type writes nothing', function (): void {
    $before = snapshot();
    $operator = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => 'ifName', 'operator' => 'contains', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);
    $sort = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => 'alpha', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

    expect($operator['tables'])->toBe($before);
    \PHPUnit\Framework\Assert::assertArrayHasKey('operator', $operator['errors']);
    expect($sort['tables'])->toBe($before);
    \PHPUnit\Framework\Assert::assertArrayHasKey('sort_type', $sort['errors']);
});

test('a save without an item marker raises the generic error and writes nothing', function (): void {
    $before = snapshot();
    $run = graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Location: automation_graph_rules.php?header=false'])
        ->and(messages($run))->toBe(['Save Failed.']);
});

test('an old rule settings form answers 409 and writes nothing', function (): void {
    $before = snapshot();
    $run = graph('save', ['id' => '1', 'name' => 'Ignored', 'save_component_automation_graph_rule' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Cache-Control: private, no-store'])
        ->and($run['output'])->toBe('This Graph Rule form has expired. Open the rule again and use its current form.');
});

test('moving a graph creation item swaps sequences with its neighbour in the same rule', function (): void {
    $down = graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
    expect(sequences($down, 'automation_graph_rule_items'))->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 1]);

    // Both moves run on one database: after item 1 moved down, item 3's lower neighbour is item 1.
    $up = graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);
    expect(sequences($up, 'automation_graph_rule_items'))->toBe([1 => 3, 2 => 1, 3 => 2, 4 => 1]);
});

test('moving the edge items changes nothing', function (): void {
    $before = sequences(graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '9', 'rule_type' => '2']), 'automation_graph_rule_items');
    $first = graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
    $last = graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);

    expect(sequences($first, 'automation_graph_rule_items'))->toBe($before)
        ->and(sequences($last, 'automation_graph_rule_items'))->toBe($before);
});

test('moving with an unknown rule type changes nothing', function (): void {
    $before = snapshot();
    $run = graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '9']);

    expect($run['tables'])->toBe($before);
});

test('removing an item deletes only that row of the named kind', function (): void {
    $action = graph('automation_graph_rules_item_remove', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '2']);
    expect(ids($action, 'automation_graph_rule_items'))->toBe([1, 3, 4])
        ->and($action['tables']['automation_match_rule_items'])->toHaveCount(5);
});

test('removing an item does not check that it belongs to the rule in the request', function (): void {
    // Legacy deletes by item ID alone, so a request naming rule 2 removes an item of rule 1.
    $run = graph('automation_graph_rules_item_remove', [], ['id' => '2', 'item_id' => '1', 'rule_type' => '2']);

    expect(ids($run, 'automation_graph_rule_items'))->toBe([2, 3, 4]);
});

test('the rule and kind in the request do not scope a move removal or save', function (): void {
    // Item 4 belongs to rule 2. Naming rule 1 swaps its sequence with rule 1's item 2.
    $move = graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '4', 'rule_type' => '2']);
    expect(sequences($move, 'automation_graph_rule_items'))->toBe([1 => 1, 2 => 1, 3 => 3, 4 => 2]);

    // A save naming another rule's item ID moves that row into the requested rule.
    $save = graph('save', ['id' => '1', 'item_id' => '4', 'sequence' => '7', 'operation' => '0', 'field' => 'ifName', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);
    expect(row($save, 'automation_graph_rule_items', 4)['rule_id'])->toBe('1');
});

test('moving an item that shares its sequence changes nothing', function (): void {
    $this->admin->exec('UPDATE automation_graph_rule_items SET sequence = 2 WHERE id = 3');
    $before = sequences(graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '9', 'rule_type' => '2']), 'automation_graph_rule_items');
    $run = graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);

    // The neighbour is the nearest strictly lower sequence: item 3 skips item 2, which shares its 2, and trades with item 1.
    expect(sequences($run, 'automation_graph_rule_items'))->toBe([1 => 2, 2 => 2, 3 => 1, 4 => 1])
        ->and($before)->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 1]);
});

test('removing a rule deletes its criteria of both kinds and leaves tree rule criteria', function (): void {
    $run = graph('automation_graph_rules_remove', [], ['id' => '1']);

    expect(ids($run, 'automation_graph_rules'))->toBe([2])
        ->and(ids($run, 'automation_graph_rule_items'))->toBe([4]);
    // Rule 1's type 3 criteria belong to Tree Rule 1 and stay.
    expect(ids($run, 'automation_match_rule_items'))->toBe([3, 4, 5]);
});

test('removing a rule asks for confirmation when deletion verification is on', function (): void {
    $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
    $run = graph('automation_graph_rules_remove', [], ['id' => '1']);

    expect($run['tables'])->toBe(snapshot())
        ->and(array_column($run['calls'], 0))->toBe(['top_header', 'form_confirm', 'bottom_footer'])
        ->and($run['calls'][1][1])->toBe(["Are you sure you want to delete the Rule 'Traffic'?", 'automation_graph_rules.php', 'automation_graph_rules.php?action=remove&id=1']);
});

test('removal with confirmation deletes when verification is on', function (): void {
    $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
    $graph = graph('automation_graph_rules_remove', [], ['id' => '1', 'confirm' => '1']);
    $tree = tree('automation_tree_rules_remove', [], ['id' => '1', 'confirm' => '1']);

    expect(ids($graph, 'automation_graph_rules'))->toBe([2])
        ->and(ids($tree, 'automation_tree_rules'))->toBe([2])
        ->and($graph['calls'])->toBe([]);
});

test('the tree rule confirmation names the rule in capitals', function (): void {
    $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
    $run = tree('automation_tree_rules_remove', [], ['id' => '1']);

    expect($run['calls'][1][1][0])->toBe("Are you sure you want to DELETE the Rule 'New Device'?")
        ->and(array_slice($run['calls'][1][1], 1))->toBe(['automation_tree_rules.php', 'automation_tree_rules.php?action=remove&id=1'])
        ->and($run['tables']['automation_tree_rules'])->toHaveCount(2);
});

test('a saved tree creation item is inserted with its propagate flag', function (): void {
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => '2', 'propagate_changes' => 'on', 'search_pattern' => '^(.*)$', 'replace_pattern' => '${1}', 'save_component_automation_tree_rule_item' => '1']);

    expect(array_values(row($run, 'automation_tree_rule_items', 5)))->toBe(['5', '1', '4', 'h.hostname', '2', 'on', '^(.*)$', '${1}'])
        ->and($run['redirects'])->toBe(['Location: automation_tree_rules.php?header=false&action=edit&id=1&rule_type=4']);
});

test('a tree creation item without the propagate box stores it empty', function (): void {
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '2', 'sequence' => '2', 'field' => 'h.hostname', 'sort_type' => '1', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

    expect(row($run, 'automation_tree_rule_items', 2)['propagate_changes'])->toBe('');
});

test('a fixed string tree item needs no column and an empty field is allowed', function (): void {
    $string = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => '0', 'sort_type' => '1', 'search_pattern' => 'Header', 'save_component_automation_tree_rule_item' => '1']);
    $empty = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'sort_type' => '1', 'search_pattern' => 'Header', 'save_component_automation_tree_rule_item' => '1']);

    expect(row($string, 'automation_tree_rule_items', 5)['field'])->toBe('0')
        ->and(row($empty, 'automation_tree_rule_items', 6)['field'])->toBe('');
});

test('a tree creation item naming an unknown column is refused back to the editor', function (): void {
    $before = snapshot();
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.nosuchcolumn', 'sort_type' => '1', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Location: automation_tree_rules.php?header=false&action=item_edit&id=1&item_id=0&rule_type=4']);
});

test('a tree creation item needs a search pattern', function (): void {
    $before = snapshot();
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => '1', 'search_pattern' => '', 'save_component_automation_tree_rule_item' => '1']);

    expect($run['tables'])->toBe($before);
    \PHPUnit\Framework\Assert::assertArrayHasKey('search_pattern', $run['errors']);
});

test('a saved tree match item is stored as type three', function (): void {
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '3', 'operation' => '2', 'field' => 'ht.name', 'operator' => '1', 'pattern' => 'Switch', 'save_component_automation_match_item' => '1']);

    expect(array_values(row($run, 'automation_match_rule_items', 6)))->toBe(['6', '1', '3', '3', '2', 'ht.name', '1', 'Switch'])
        ->and($run['redirects'])->toBe(['Location: automation_tree_rules.php?header=false&action=edit&id=1&rule_type=3']);
});

test('a tree match item on a graph title is refused even for a graph leaf rule that offers it', function (): void {
    $before = snapshot();
    // Rule 2 has leaf type Graph, so its form offers gtg.title; the save strips gtg. only on the graph rule page.
    $run = tree('automation_tree_rules_form_save', ['id' => '2', 'item_id' => '0', 'sequence' => '1', 'operation' => '0', 'field' => 'gtg.title', 'operator' => '1', 'pattern' => 'x', 'save_component_automation_match_item' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Location: automation_tree_rules.php?header=false&action=item_edit&id=2&item_id=0&rule_type=3'])
        ->and(implode("\n", $run['logs']))->toContain('Tree automation');
});

test('an old tree rule settings form answers 409 and writes nothing', function (): void {
    $before = snapshot();
    $run = tree('automation_tree_rules_form_save', ['id' => '1', 'name' => 'x', 'save_component_automation_tree_rule' => '1']);

    expect($run['tables'])->toBe($before)
        ->and($run['redirects'])->toBe(['Cache-Control: private, no-store'])
        ->and($run['output'])->toBe('This Tree Rule form has expired. Open the rule again and use its current form.');
});

test('moving a tree creation item swaps sequences inside its rule', function (): void {
    $down = tree('automation_tree_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '4']);
    expect(sequences($down, 'automation_tree_rule_items'))->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 1]);

    $up = tree('automation_tree_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '4']);
    expect(sequences($up, 'automation_tree_rule_items'))->toBe([1 => 3, 2 => 1, 3 => 2, 4 => 1]);
});

test('moving a tree match item stays inside its rule and type', function (): void {
    $run = tree('automation_tree_rules_item_moveup', [], ['id' => '1', 'item_id' => '4', 'rule_type' => '3']);

    expect(sequences($run, 'automation_match_rule_items'))->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 1, 5 => 1]);
});

test('removing a tree item deletes only that row', function (): void {
    $action = tree('automation_tree_rules_item_remove', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '4']);
    expect(ids($action, 'automation_tree_rule_items'))->toBe([1, 2, 4]);

    $match = tree('automation_tree_rules_item_remove', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '3']);
    expect(ids($match, 'automation_match_rule_items'))->toBe([1, 2, 4, 5]);
});

test('removing a tree rule deletes its criteria and leaves graph rule criteria', function (): void {
    $run = tree('automation_tree_rules_remove', [], ['id' => '1']);

    expect(ids($run, 'automation_tree_rules'))->toBe([2])
        ->and(ids($run, 'automation_tree_rule_items'))->toBe([4])
        ->and(ids($run, 'automation_match_rule_items'))->toBe([1, 2, 5]);
});

test('the device match preview applies the stored criteria without writing', function (): void {
    $this->admin->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'a', 'Linux'), (2, 'b', 'Switch')");
    $this->admin->exec("INSERT INTO host (id, description, hostname, host_template_id, snmp_version, deleted) VALUES (10, 'core', 'core1', 1, 2, ''), (11, 'edge', 'edge1', 2, 2, ''), (12, 'old', 'old1', 1, 1, ''), (13, 'gone', 'gone1', 1, 2, 'on')");
    $before = snapshot();

    // Graph Rule 2's only Device Selection Criterion is: template name contains Linux.
    $rule2 = call('get_matching_hosts', [['id' => 2], 1]);
    $tree = call('get_matching_hosts', [['id' => 1], 3]);
    $none = call('get_matching_hosts', [['id' => 99], 1]);

    expect(array_column($rule2['result'], 'host_id'))->toBe([10, 12]);
    // Tree rule 1: ht.name contains Linux AND h.hostname contains core.
    expect(array_column($tree['result'], 'host_id'))->toBe([10]);
    // A rule without criteria matches nothing rather than every device.
    expect($none['result'])->toBe([])
        ->and($rule2['tables'])->toBe($before);
});

test('native preview shares poller matches and applies only its own tree header', function (): void {
    $this->admin->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'a', 'Linux'), (2, 'b', 'Switch')");
    $this->admin->exec("INSERT INTO host (id, description, hostname, host_template_id, deleted) VALUES (10, 'core <one>', 'core1', 1, ''), (11, 'edge', 'edge1', 2, '')");
    $before = snapshot();
    $preview = fn(string $family, int $id, string $panel, array $options) => page('automation_graph_rules.php', [], '', [], [], ['preview' => [$family, $id, $panel, $options + ['rows' => 10]]])['result'];
    $page = $preview('graph', 2, 'devices', []);
    expect($page['total'])->toBe(1)
        ->and($page['rows'][0])->toBe(['core <one>', 'core1', 'Linux', 'Unknown', '10', '0', '0'])
        ->and($preview('graph', 2, 'devices', ['filter' => 'edge'])['total'])->toBe(0)
        ->and($page['links'][0])->toBe(['device' => 10, 'graph' => 0])
        ->and($preview('tree', 1, 'trees', ['item' => 1])['rows'][0][5])->toBe('Linux')
        ->and($preview('tree', 1, 'trees', ['item' => 4]))->toBeNull()
        ->and($preview('tree', 1, 'trees', ['item' => 3]))->toBeNull()
        ->and(snapshot())->toBe($before);
});

test('query preview uses only the matching cached objects and reports existence', function (): void {
    createPreviewTables(['snmp_query', 'snmp_query_graph', 'graph_templates_item', 'data_template_rrd', 'data_template_data', 'data_input_data', 'data_input_fields']);
    $this->admin->exec("INSERT INTO host_template (id, name) VALUES (1, 'Linux')");
    $this->admin->exec("INSERT INTO host (id, hostname, host_template_id) VALUES (10, 'core1', 1)");
    $this->admin->exec("INSERT INTO snmp_query (id, xml_path) VALUES (3, '<path_cacti>/resource/snmp_queries/interface.xml')");
    $this->admin->exec("INSERT INTO snmp_query_graph (id, snmp_query_id) VALUES (17, 3)");
    $this->admin->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid)
            VALUES (10,3,'ifOperStatus','Up','1',''), (10,3,'ifDescr','eth1','1',''), (10,3,'ifOperStatus','Down','2','')");
    $page = page('automation_graph_rules.php', [], '', [], [], ['preview' => ['graph', 2, 'graphs', ['rows' => 10]]])['result'];
    expect($page['total'])->toBe(1)
        ->and(array_slice($page['rows'][0], 0, 3))->toBe(['core1', 'Unknown', 'No'])
        ->and($page['rows'][0])->toContain('eth1');
});

test('graph leaf object preview links the matching device and graph', function (): void {
    createPreviewTables(['user_auth', 'user_auth_perms', 'user_auth_group', 'user_auth_group_perms', 'user_auth_group_members', 'settings_user']);
    $this->admin->exec("INSERT INTO user_auth (id, username) VALUES (1, 'test')");
    $this->admin->exec("INSERT INTO host (id, description, hostname) VALUES (10, 'core', 'core1')");
    $this->admin->exec("INSERT INTO graph_local (id, host_id) VALUES (11, 10)");
    $this->admin->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (12, 11, 'Traffic')");
    $this->admin->exec("INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (2, 3, 1, 0, 'gtg.title_cache', 1, 'Traffic')");
    $page = page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 2, 'objects', ['rows' => 10]]])['result'];
    expect($page['total'])->toBe(1)
        ->and($page['links'][0])->toBe(['device' => 10, 'graph' => 11])
        ->and($page['rows'][0])->toContain('Traffic');
});

test('a stored credential field cannot become a tree heading', function (): void {
    $this->admin->exec("UPDATE automation_tree_rule_items SET field='h.snmp_community' WHERE id=1");
    $page = page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 1, 'trees', ['item' => 1, 'rows' => 10]]])['result'];
    expect($page)->toBeNull();
});

/** @param list<string> $tables */
function createPreviewTables(array $tables): void
{
    $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    foreach ($tables as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match))->toBe(1, $table);
        test()->admin->exec($match[0]);
    }
}

test('graph leaf header can preview a stored graph local column', function (): void {
    $this->admin->exec("INSERT INTO host (id, description, hostname, deleted) VALUES (10, 'core', 'core1', '')");
    $this->admin->exec("INSERT INTO graph_local (id, host_id, snmp_index) VALUES (11, 10, 'et42')");
    $this->admin->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (12, 11, 'Traffic')");
    $this->admin->exec("INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (2, 3, 1, 0, 'gtg.title_cache', 1, 'Traffic')");
    $this->admin->exec("UPDATE automation_tree_rule_items SET field='gl.snmp_index', search_pattern='^et(.*)$', replace_pattern='\${1}' WHERE id=4");
    $page = page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 2, 'trees', ['item' => 4, 'rows' => 10]]])['result'];
    expect($page['total'])->toBe(1)
        ->and(array_slice($page['rows'][0], -2))->toBe(['et42', '42'])
        ->and($page['links'][0])->toBe(['device' => 10, 'graph' => 0]);
});

/** @return array<string, int> script => realm */
function declaredRealms(): array
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
    $realms = [];
    foreach (['automation_graph_rules.php', 'automation_tree_rules.php'] as $script) {
        expect(preg_match("/^    '" . preg_quote($script, '/') . "' => (\\d+),/m", $source, $match))->toBe(1, $script);
        $realms[$script] = (int) $match[1];
    }

    return $realms;
}

/** @return array<string, list<array<string, mixed>>> */
function snapshot(): array
{
    $tables = [];
    foreach (DUMP as $table => $order) {
        $tables[$table] = test()->admin->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);
    }

    return strings($tables);
}

/** Rows read here and rows the child process reported differ only in scalar types. */
function strings(mixed $value): mixed
{
    return is_array($value) ? array_map(strings(...), $value) : (string) $value;
}

/**
 * @param array{tables: array<string, list<array<string, mixed>>>} $run
 * @return array<string, mixed>
 */
function row(array $run, string $table, int $id): array
{
    foreach ($run['tables'][$table] as $row) {
        if ((int) $row['id'] === $id) {
            return $row;
        }
    }
    test()->fail($table . ' has no row ' . $id);
}

/** @return list<int> */
function ids(array $run, string $table): array
{
    return array_map(static fn(array $row): int => (int) $row['id'], $run['tables'][$table]);
}

/** @return array<int, int> */
function sequences(array $run, string $table): array
{
    $sequences = [];
    foreach ($run['tables'][$table] as $row) {
        $sequences[(int) $row['id']] = (int) $row['sequence'];
    }

    return $sequences;
}

/** @return list<string> */
function messages(array $run): array
{
    return array_values(array_map(static fn(array $message): string => $message['message'], $run['messages']));
}

/**
 * @param array<string, string> $post
 * @param array<string, string> $get
 * @return array<string, mixed>
 */
function graph(string $entry, array $post, array $get = []): array
{
    return page('automation_graph_rules.php', GRAPH_FUNCTIONS, $entry, $post, $get);
}

/**
 * @param array<string, string> $post
 * @param array<string, string> $get
 * @return array<string, mixed>
 */
function tree(string $entry, array $post, array $get = []): array
{
    return page('automation_tree_rules.php', TREE_FUNCTIONS, $entry, $post, $get);
}

/**
 * A function of lib/api_automation.php, called as the previews and the poller call it.
 *
 * @param list<mixed> $arguments
 * @return array<string, mixed>
 */
function call(string $function, array $arguments): array
{
    return page('automation_graph_rules.php', [], '', [], [], [
        'call' => '\\' . $function,
        'arguments' => $arguments,
        'extract' => ['lib/api_automation.php' => ['automation_get_pid', 'automation_function_with_pid', 'automation_quote_field_identifier', 'build_rule_item_filter', 'build_matching_objects_filter', 'get_matching_hosts']],
    ]);
}

/**
 * @param list<string> $functions
 * @param array<string, string> $post
 * @param array<string, string> $get
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function page(string $script, array $functions, string $entry, array $post, array $get, array $extra = []): array
{
    $scenario = $extra + [
        'entry' => $entry,
        'functions' => $functions,
        'post' => $post,
        'get' => $get,
        'dump' => DUMP,
        'forms' => false,
    ];
    $file = test()->directory . '/scenario.json';
    file_put_contents($file, json_encode($scenario, JSON_THROW_ON_ERROR));
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/automation-rule-writer-native.php', $script, $file],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['KADUPUL_TEST_SCHEMA' => test()->schema]),
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    expect($error)->toBe('');

    $run = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    // None of these functions fires a plugin hook, so a Symfony editor has none to keep.
    expect($run['hooks'])->toBe([]);
    $run['tables'] = strings($run['tables']);

    return $run;
}
