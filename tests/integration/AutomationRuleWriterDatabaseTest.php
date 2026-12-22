<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// Keep the database matrix's PHPUnit ahead of application dev dependencies.
$applicationLoader->unregister();
$applicationLoader->register(false);

use PHPUnit\Framework\TestCase;

/**
 * Historical database oracle for what the retired PHP pages wrote for a
 * rule's criteria: the page's own functions, run against tables made from
 * cacti.sql. The rule settings forms and bulk actions already moved to Symfony;
 * these are the item saves, moves, removals and the single-rule removal that
 * remain (Device Selection writes of graph rules moved to Symfony too and are only
 * checked to be refused), plus the realm that guards both pages. The Symfony item editors run
 * the same scenarios and assert the same rows, apart from the differences listed
 * in docs/migrations/automation-rules-batch.md.
 */
final class AutomationRuleWriterDatabaseTest extends TestCase
{
    private const GRAPH_ACTION = 2;
    private const TREE_ACTION = 4;
    private const TABLES = ['automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rules', 'automation_tree_rule_items', 'host', 'host_template', 'host_snmp_cache', 'graph_local', 'graph_templates', 'graph_templates_graph', 'data_local', 'settings'];
    private const DUMP = [
        'automation_graph_rules' => 'id',
        'automation_graph_rule_items' => 'id',
        'automation_match_rule_items' => 'id',
        'automation_tree_rules' => 'id',
        'automation_tree_rule_items' => 'id',
    ];
    private const GRAPH_FUNCTIONS = ['save', 'automation_graph_rules_item_movedown', 'automation_graph_rules_item_moveup', 'automation_graph_rules_item_remove', 'automation_graph_rules_remove', 'graph_rule_settings_expired', 'graph_rule_device_criteria_moved', 'graph_rule_device_item_moved'];
    private const TREE_FUNCTIONS = ['automation_tree_rules_form_save', 'automation_tree_rules_item_movedown', 'automation_tree_rules_item_moveup', 'automation_tree_rules_item_remove', 'automation_tree_rules_remove', 'tree_rule_settings_expired'];
    private string $schema;
    private PDO $admin;
    private string $directory;

    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
        $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'autorules_' . bin2hex(random_bytes(6));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->admin->exec('USE `' . $this->schema . '`');
        $this->admin->exec("SET SESSION sql_mode = ''");
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match), $table);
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
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            array_map('unlink', glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    public function testDeviceSelectionWritesOfAGraphRuleAreRefusedBecauseSymfonyOwnsThem(): void
    {
        $before = $this->snapshot();
        $forms = [
            ['id' => '1', 'item_id' => '0', 'sequence' => '3', 'operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'save_component_automation_match_item' => '1'],
            ['id' => '1', 'item_id' => '1', 'sequence' => '1', 'operation' => '4', 'save_component_automation_match_item' => '1'],
        ];
        foreach ($forms as $post) {
            $run = $this->graph('save', $post);
            self::assertSame($before, $run['tables']);
            self::assertSame(['Cache-Control: private, no-store'], $run['redirects']);
            self::assertSame('This Graph Rule form has expired. Open the rule again and use its current form.', $run['output']);
            self::assertSame([], $run['logs']);
        }
        foreach (['1', ' 1'] as $type) {
            $run = $this->graph('graph_rule_device_criteria_moved', [], ['id' => '1', 'item_id' => '1', 'rule_type' => $type]);
            self::assertSame($before, $run['tables']);
            self::assertSame('This Graph Rule form has expired. Open the rule again and use its current form.', $run['output']);
        }
        // Graph Creation (rule type 2) and every other type still reach the legacy functions.
        $run = $this->graph('graph_rule_device_criteria_moved', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
        self::assertSame('', $run['output']);
        // The match rows are not reachable through the move and removal functions either.
        foreach (['automation_graph_rules_item_movedown', 'automation_graph_rules_item_remove'] as $function) {
            self::assertSame($before, $this->graph($function, [], ['id' => '1', 'item_id' => '1', 'rule_type' => '1'])['tables']);
        }
    }

    public function testTheDispatchCallsTheDeviceSelectionGuardBeforeAnyWrite(): void
    {
        // The switch is top-level code of the page, which the fixture cannot run (it includes auth.php),
        // so this reads its source: each Device Selection-capable action calls the guard first.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/Fixtures/automation-rule-writers/graph.php.txt');
        foreach (['item_movedown' => 'automation_graph_rules_item_movedown', 'item_moveup' => 'automation_graph_rules_item_moveup', 'item_remove' => 'automation_graph_rules_item_remove'] as $action => $writer) {
            self::assertSame(1, preg_match("/case '" . $action . "':\\s+graph_rule_device_criteria_moved\\(\\);\\s+" . $writer . '\\(\\);/', $source), $action);
        }
        self::assertSame(1, preg_match("/case 'item_edit':\\s+graph_rule_device_item_moved\\(\\);\\s+top_header\\(\\);/", $source));
    }

    public function testAnOldDeviceSelectionItemLinkOpensTheSymfonyEditor(): void
    {
        $edit = $this->graph('graph_rule_device_item_moved', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '1']);
        $new = $this->graph('graph_rule_device_item_moved', [], ['id' => '1', 'rule_type' => '1']);
        $list = $this->graph('graph_rule_device_item_moved', [], ['rule_type' => '1']);
        $other = $this->graph('graph_rule_device_item_moved', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '2']);

        self::assertSame(['Location: app.php/automation/graph-rules/1/criteria/device/2/edit'], $edit['redirects']);
        self::assertSame(['Location: app.php/automation/graph-rules/1/criteria/device/new'], $new['redirects']);
        self::assertSame(['Location: app.php/automation/graph-rules'], $list['redirects']);
        self::assertSame([], $other['redirects']);
    }

    public function testBothPagesAreGuardedByTheAutomationRealm(): void
    {
        $realms = $this->declaredRealms();

        self::assertSame(23, $realms['automation_graph_rules.php']);
        self::assertSame(23, $realms['automation_tree_rules.php']);
    }

    public function testASavedGraphCreationItemIsInsertedAndTheEditorReopens(): void
    {
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '1', 'field' => 'ifName', 'operator' => '7', 'pattern' => 'eth', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame(['5', '1', '4', '1', 'ifName', '7', 'eth'], array_values($this->row($run, 'automation_graph_rule_items', 5)));
        self::assertSame(['Location: automation_graph_rules.php?header=false&action=edit&id=1&rule_type=2'], $run['redirects']);
        self::assertSame(['Save Successful.'], $this->messages($run));
    }

    public function testASavedGraphCreationItemReplacesTheStoredRowAndKeepsItsRule(): void
    {
        $run = $this->graph('save', ['id' => '1', 'item_id' => '2', 'sequence' => '9', 'operation' => '2', 'field' => 'ifAlias', 'operator' => '1', 'pattern' => 'uplink', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame(['2', '1', '9', '2', 'ifAlias', '1', 'uplink'], array_values($this->row($run, 'automation_graph_rule_items', 2)));
        self::assertCount(4, $run['tables']['automation_graph_rule_items']);
    }

    public function testAGraphCreationItemFieldNotInTheDataQueryIsSavedWhenItIsAPlainName(): void
    {
        // The legacy guard only rejects a name that quoting would change; a plain unknown name is stored.
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => 'noSuchField', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame('noSuchField', $this->row($run, 'automation_graph_rule_items', 5)['field']);
    }

    public function testAGraphCreationItemFieldNeedingQuotesAndNoColumnIsRefusedWithoutAWrite(): void
    {
        $before = $this->snapshot();
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => "x' OR '1", 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: automation_graph_rules.php?header=false&action=edit&id=1'], $run['redirects']);
        self::assertCount(1, $run['logs']);
        self::assertStringContainsString('SQL Injection in Graph Automation', $run['logs'][0]);
    }

    public function testAGraphCreationItemFieldNeedingQuotesIsAcceptedWhenTheSnmpCacheHasIt(): void
    {
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => "if'Name", 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame("if'Name", $this->row($run, 'automation_graph_rule_items', 5)['field']);
    }

    public function testAnItemWithABadSequenceOrOperatorWritesNothingAndReopensTheEditor(): void
    {
        $before = $this->snapshot();
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => 'first', 'operation' => '0', 'field' => 'ifName', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: automation_graph_rules.php?header=false&action=item_edit&id=1&item_id=0&rule_type=2'], $run['redirects']);
        self::assertArrayHasKey('sequence', $run['errors']);
    }

    public function testAnItemWithABadOperatorOrSortTypeWritesNothing(): void
    {
        $before = $this->snapshot();
        $operator = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'operation' => '0', 'field' => 'ifName', 'operator' => 'contains', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);
        $sort = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => 'alpha', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame($before, $operator['tables']);
        self::assertArrayHasKey('operator', $operator['errors']);
        self::assertSame($before, $sort['tables']);
        self::assertArrayHasKey('sort_type', $sort['errors']);
    }

    public function testASaveWithoutAnItemMarkerRaisesTheGenericErrorAndWritesNothing(): void
    {
        $before = $this->snapshot();
        $run = $this->graph('save', ['id' => '1', 'item_id' => '0', 'sequence' => '4']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: automation_graph_rules.php?header=false'], $run['redirects']);
        self::assertSame(['Save Failed.'], $this->messages($run));
    }

    public function testAnOldRuleSettingsFormAnswers409AndWritesNothing(): void
    {
        $before = $this->snapshot();
        $run = $this->graph('save', ['id' => '1', 'name' => 'Ignored', 'save_component_automation_graph_rule' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Cache-Control: private, no-store'], $run['redirects']);
        self::assertSame('This Graph Rule form has expired. Open the rule again and use its current form.', $run['output']);
    }

    public function testMovingAGraphCreationItemSwapsSequencesWithItsNeighbourInTheSameRule(): void
    {
        $down = $this->graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
        self::assertSame([1 => 2, 2 => 1, 3 => 3, 4 => 1], $this->sequences($down, 'automation_graph_rule_items'));

        // Both moves run on one database: after item 1 moved down, item 3's lower neighbour is item 1.
        $up = $this->graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);
        self::assertSame([1 => 3, 2 => 1, 3 => 2, 4 => 1], $this->sequences($up, 'automation_graph_rule_items'));
    }

    public function testMovingTheEdgeItemsChangesNothing(): void
    {
        $before = $this->sequences($this->graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '9', 'rule_type' => '2']), 'automation_graph_rule_items');
        $first = $this->graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '2']);
        $last = $this->graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);

        self::assertSame($before, $this->sequences($first, 'automation_graph_rule_items'));
        self::assertSame($before, $this->sequences($last, 'automation_graph_rule_items'));
    }

    public function testMovingWithAnUnknownRuleTypeChangesNothing(): void
    {
        $before = $this->snapshot();
        $run = $this->graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '9']);

        self::assertSame($before, $run['tables']);
    }

    public function testRemovingAnItemDeletesOnlyThatRowOfTheNamedKind(): void
    {
        $action = $this->graph('automation_graph_rules_item_remove', [], ['id' => '1', 'item_id' => '2', 'rule_type' => '2']);
        self::assertSame([1, 3, 4], $this->ids($action, 'automation_graph_rule_items'));
        self::assertCount(5, $action['tables']['automation_match_rule_items']);
    }

    public function testRemovingAnItemDoesNotCheckThatItBelongsToTheRuleInTheRequest(): void
    {
        // Legacy deletes by item ID alone, so a request naming rule 2 removes an item of rule 1.
        $run = $this->graph('automation_graph_rules_item_remove', [], ['id' => '2', 'item_id' => '1', 'rule_type' => '2']);

        self::assertSame([2, 3, 4], $this->ids($run, 'automation_graph_rule_items'));
    }

    public function testTheRuleAndKindInTheRequestDoNotScopeAMoveRemovalOrSave(): void
    {
        // Item 4 belongs to rule 2. Naming rule 1 swaps its sequence with rule 1's item 2.
        $move = $this->graph('automation_graph_rules_item_movedown', [], ['id' => '1', 'item_id' => '4', 'rule_type' => '2']);
        self::assertSame([1 => 1, 2 => 1, 3 => 3, 4 => 2], $this->sequences($move, 'automation_graph_rule_items'));

        // A save naming another rule's item ID moves that row into the requested rule.
        $save = $this->graph('save', ['id' => '1', 'item_id' => '4', 'sequence' => '7', 'operation' => '0', 'field' => 'ifName', 'operator' => '7', 'pattern' => '', 'save_component_automation_graph_rule_item' => '1']);
        self::assertSame('1', $this->row($save, 'automation_graph_rule_items', 4)['rule_id']);
    }

    public function testMovingAnItemThatSharesItsSequenceChangesNothing(): void
    {
        $this->admin->exec('UPDATE automation_graph_rule_items SET sequence = 2 WHERE id = 3');
        $before = $this->sequences($this->graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '9', 'rule_type' => '2']), 'automation_graph_rule_items');
        $run = $this->graph('automation_graph_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '2']);

        // The neighbour is the nearest strictly lower sequence: item 3 skips item 2, which shares its 2, and trades with item 1.
        self::assertSame([1 => 2, 2 => 2, 3 => 1, 4 => 1], $this->sequences($run, 'automation_graph_rule_items'));
        self::assertSame([1 => 1, 2 => 2, 3 => 2, 4 => 1], $before);
    }

    public function testRemovingARuleDeletesItsCriteriaOfBothKindsAndLeavesTreeRuleCriteria(): void
    {
        $run = $this->graph('automation_graph_rules_remove', [], ['id' => '1']);

        self::assertSame([2], $this->ids($run, 'automation_graph_rules'));
        self::assertSame([4], $this->ids($run, 'automation_graph_rule_items'));
        // Rule 1's type 3 criteria belong to Tree Rule 1 and stay.
        self::assertSame([3, 4, 5], $this->ids($run, 'automation_match_rule_items'));
    }

    public function testRemovingARuleAsksForConfirmationWhenDeletionVerificationIsOn(): void
    {
        $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
        $run = $this->graph('automation_graph_rules_remove', [], ['id' => '1']);

        self::assertSame($this->snapshot(), $run['tables']);
        self::assertSame(['top_header', 'form_confirm', 'bottom_footer'], array_column($run['calls'], 0));
        self::assertSame(["Are you sure you want to delete the Rule 'Traffic'?", 'automation_graph_rules.php', 'automation_graph_rules.php?action=remove&id=1'], $run['calls'][1][1]);
    }

    public function testRemovalWithConfirmationDeletesWhenVerificationIsOn(): void
    {
        $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
        $graph = $this->graph('automation_graph_rules_remove', [], ['id' => '1', 'confirm' => '1']);
        $tree = $this->tree('automation_tree_rules_remove', [], ['id' => '1', 'confirm' => '1']);

        self::assertSame([2], $this->ids($graph, 'automation_graph_rules'));
        self::assertSame([2], $this->ids($tree, 'automation_tree_rules'));
        self::assertSame([], $graph['calls']);
    }

    public function testTheTreeRuleConfirmationNamesTheRuleInCapitals(): void
    {
        $this->admin->exec("UPDATE settings SET value = 'on' WHERE name = 'deletion_verification'");
        $run = $this->tree('automation_tree_rules_remove', [], ['id' => '1']);

        self::assertSame("Are you sure you want to DELETE the Rule 'New Device'?", $run['calls'][1][1][0]);
        self::assertSame(['automation_tree_rules.php', 'automation_tree_rules.php?action=remove&id=1'], array_slice($run['calls'][1][1], 1));
        self::assertCount(2, $run['tables']['automation_tree_rules']);
    }

    public function testASavedTreeCreationItemIsInsertedWithItsPropagateFlag(): void
    {
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => '2', 'propagate_changes' => 'on', 'search_pattern' => '^(.*)$', 'replace_pattern' => '${1}', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame(['5', '1', '4', 'h.hostname', '2', 'on', '^(.*)$', '${1}'], array_values($this->row($run, 'automation_tree_rule_items', 5)));
        self::assertSame(['Location: automation_tree_rules.php?header=false&action=edit&id=1&rule_type=4'], $run['redirects']);
    }

    public function testATreeCreationItemWithoutThePropagateBoxStoresItEmpty(): void
    {
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '2', 'sequence' => '2', 'field' => 'h.hostname', 'sort_type' => '1', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame('', $this->row($run, 'automation_tree_rule_items', 2)['propagate_changes']);
    }

    public function testAFixedStringTreeItemNeedsNoColumnAndAnEmptyFieldIsAllowed(): void
    {
        $string = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => '0', 'sort_type' => '1', 'search_pattern' => 'Header', 'save_component_automation_tree_rule_item' => '1']);
        $empty = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'sort_type' => '1', 'search_pattern' => 'Header', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame('0', $this->row($string, 'automation_tree_rule_items', 5)['field']);
        self::assertSame('', $this->row($empty, 'automation_tree_rule_items', 6)['field']);
    }

    public function testATreeCreationItemNamingAnUnknownColumnIsRefusedBackToTheEditor(): void
    {
        $before = $this->snapshot();
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.nosuchcolumn', 'sort_type' => '1', 'search_pattern' => 'x', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: automation_tree_rules.php?header=false&action=item_edit&id=1&item_id=0&rule_type=4'], $run['redirects']);
    }

    public function testATreeCreationItemNeedsASearchPattern(): void
    {
        $before = $this->snapshot();
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '4', 'field' => 'h.hostname', 'sort_type' => '1', 'search_pattern' => '', 'save_component_automation_tree_rule_item' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertArrayHasKey('search_pattern', $run['errors']);
    }

    public function testASavedTreeMatchItemIsStoredAsTypeThree(): void
    {
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'item_id' => '0', 'sequence' => '3', 'operation' => '2', 'field' => 'ht.name', 'operator' => '1', 'pattern' => 'Switch', 'save_component_automation_match_item' => '1']);

        self::assertSame(['6', '1', '3', '3', '2', 'ht.name', '1', 'Switch'], array_values($this->row($run, 'automation_match_rule_items', 6)));
        self::assertSame(['Location: automation_tree_rules.php?header=false&action=edit&id=1&rule_type=3'], $run['redirects']);
    }

    public function testATreeMatchItemOnAGraphTitleIsRefusedEvenForAGraphLeafRuleThatOffersIt(): void
    {
        $before = $this->snapshot();
        // Rule 2 has leaf type Graph, so its form offers gtg.title; the save strips gtg. only on the graph rule page.
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '2', 'item_id' => '0', 'sequence' => '1', 'operation' => '0', 'field' => 'gtg.title', 'operator' => '1', 'pattern' => 'x', 'save_component_automation_match_item' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: automation_tree_rules.php?header=false&action=item_edit&id=2&item_id=0&rule_type=3'], $run['redirects']);
        self::assertStringContainsString('Tree automation', implode("\n", $run['logs']));
    }

    public function testAnOldTreeRuleSettingsFormAnswers409AndWritesNothing(): void
    {
        $before = $this->snapshot();
        $run = $this->tree('automation_tree_rules_form_save', ['id' => '1', 'name' => 'x', 'save_component_automation_tree_rule' => '1']);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Cache-Control: private, no-store'], $run['redirects']);
        self::assertSame('This Tree Rule form has expired. Open the rule again and use its current form.', $run['output']);
    }

    public function testMovingATreeCreationItemSwapsSequencesInsideItsRule(): void
    {
        $down = $this->tree('automation_tree_rules_item_movedown', [], ['id' => '1', 'item_id' => '1', 'rule_type' => '4']);
        self::assertSame([1 => 2, 2 => 1, 3 => 3, 4 => 1], $this->sequences($down, 'automation_tree_rule_items'));

        $up = $this->tree('automation_tree_rules_item_moveup', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '4']);
        self::assertSame([1 => 3, 2 => 1, 3 => 2, 4 => 1], $this->sequences($up, 'automation_tree_rule_items'));
    }

    public function testMovingATreeMatchItemStaysInsideItsRuleAndType(): void
    {
        $run = $this->tree('automation_tree_rules_item_moveup', [], ['id' => '1', 'item_id' => '4', 'rule_type' => '3']);

        self::assertSame([1 => 1, 2 => 2, 3 => 2, 4 => 1, 5 => 1], $this->sequences($run, 'automation_match_rule_items'));
    }

    public function testRemovingATreeItemDeletesOnlyThatRow(): void
    {
        $action = $this->tree('automation_tree_rules_item_remove', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '4']);
        self::assertSame([1, 2, 4], $this->ids($action, 'automation_tree_rule_items'));

        $match = $this->tree('automation_tree_rules_item_remove', [], ['id' => '1', 'item_id' => '3', 'rule_type' => '3']);
        self::assertSame([1, 2, 4, 5], $this->ids($match, 'automation_match_rule_items'));
    }

    public function testRemovingATreeRuleDeletesItsCriteriaAndLeavesGraphRuleCriteria(): void
    {
        $run = $this->tree('automation_tree_rules_remove', [], ['id' => '1']);

        self::assertSame([2], $this->ids($run, 'automation_tree_rules'));
        self::assertSame([4], $this->ids($run, 'automation_tree_rule_items'));
        self::assertSame([1, 2, 5], $this->ids($run, 'automation_match_rule_items'));
    }

    public function testTheDeviceMatchPreviewAppliesTheStoredCriteriaWithoutWriting(): void
    {
        $this->admin->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'a', 'Linux'), (2, 'b', 'Switch')");
        $this->admin->exec("INSERT INTO host (id, description, hostname, host_template_id, snmp_version, deleted) VALUES (10, 'core', 'core1', 1, 2, ''), (11, 'edge', 'edge1', 2, 2, ''), (12, 'old', 'old1', 1, 1, ''), (13, 'gone', 'gone1', 1, 2, 'on')");
        $before = $this->snapshot();

        // Graph Rule 2's only Device Selection Criterion is: template name contains Linux.
        $rule2 = $this->call('get_matching_hosts', [['id' => 2], 1]);
        $tree = $this->call('get_matching_hosts', [['id' => 1], 3]);
        $none = $this->call('get_matching_hosts', [['id' => 99], 1]);

        self::assertSame([10, 12], array_column($rule2['result'], 'host_id'));
        // Tree rule 1: ht.name contains Linux AND h.hostname contains core.
        self::assertSame([10], array_column($tree['result'], 'host_id'));
        // A rule without criteria matches nothing rather than every device.
        self::assertSame([], $none['result']);
        self::assertSame($before, $rule2['tables']);
    }

    public function testNativePreviewSharesPollerMatchesAndAppliesOnlyItsOwnTreeHeader(): void
    {
        $this->admin->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'a', 'Linux'), (2, 'b', 'Switch')");
        $this->admin->exec("INSERT INTO host (id, description, hostname, host_template_id, deleted) VALUES (10, 'core <one>', 'core1', 1, ''), (11, 'edge', 'edge1', 2, '')");
        $before = $this->snapshot();
        $preview = fn(string $family, int $id, string $panel, array $options) => $this->page('automation_graph_rules.php', [], '', [], [], ['preview' => [$family, $id, $panel, $options + ['rows' => 10]]])['result'];
        $page = $preview('graph', 2, 'devices', []);
        self::assertSame(1, $page['total']);
        self::assertSame(['core <one>', 'core1', 'Linux', 'Unknown', '10', '0', '0'], $page['rows'][0]);
        self::assertSame(0, $preview('graph', 2, 'devices', ['filter' => 'edge'])['total']);
        self::assertSame(['device' => 10, 'graph' => 0], $page['links'][0]);
        self::assertSame('Linux', $preview('tree', 1, 'trees', ['item' => 1])['rows'][0][5]);
        self::assertNull($preview('tree', 1, 'trees', ['item' => 4]));
        self::assertNull($preview('tree', 1, 'trees', ['item' => 3]));
        self::assertSame($before, $this->snapshot());
    }

    public function testQueryPreviewUsesOnlyTheMatchingCachedObjectsAndReportsExistence(): void
    {
        $this->createPreviewTables(['snmp_query', 'snmp_query_graph', 'graph_templates_item', 'data_template_rrd', 'data_template_data', 'data_input_data', 'data_input_fields']);
        $this->admin->exec("INSERT INTO host_template (id, name) VALUES (1, 'Linux')");
        $this->admin->exec("INSERT INTO host (id, hostname, host_template_id) VALUES (10, 'core1', 1)");
        $this->admin->exec("INSERT INTO snmp_query (id, xml_path) VALUES (3, '<path_cacti>/resource/snmp_queries/interface.xml')");
        $this->admin->exec("INSERT INTO snmp_query_graph (id, snmp_query_id) VALUES (17, 3)");
        $this->admin->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid)
            VALUES (10,3,'ifOperStatus','Up','1',''), (10,3,'ifDescr','eth1','1',''), (10,3,'ifOperStatus','Down','2','')");
        $page = $this->page('automation_graph_rules.php', [], '', [], [], ['preview' => ['graph', 2, 'graphs', ['rows' => 10]]])['result'];
        self::assertSame(1, $page['total']);
        self::assertSame(['core1', 'Unknown', 'No'], array_slice($page['rows'][0], 0, 3));
        self::assertContains('eth1', $page['rows'][0]);
    }

    public function testGraphLeafObjectPreviewLinksTheMatchingDeviceAndGraph(): void
    {
        $this->createPreviewTables(['user_auth', 'user_auth_perms', 'user_auth_group', 'user_auth_group_perms', 'user_auth_group_members', 'settings_user']);
        $this->admin->exec("INSERT INTO user_auth (id, username) VALUES (1, 'test')");
        $this->admin->exec("INSERT INTO host (id, description, hostname) VALUES (10, 'core', 'core1')");
        $this->admin->exec("INSERT INTO graph_local (id, host_id) VALUES (11, 10)");
        $this->admin->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (12, 11, 'Traffic')");
        $this->admin->exec("INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (2, 3, 1, 0, 'gtg.title_cache', 1, 'Traffic')");
        $page = $this->page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 2, 'objects', ['rows' => 10]]])['result'];
        self::assertSame(1, $page['total']);
        self::assertSame(['device' => 10, 'graph' => 11], $page['links'][0]);
        self::assertContains('Traffic', $page['rows'][0]);
    }

    public function testAStoredCredentialFieldCannotBecomeATreeHeading(): void
    {
        $this->admin->exec("UPDATE automation_tree_rule_items SET field='h.snmp_community' WHERE id=1");
        $page = $this->page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 1, 'trees', ['item' => 1, 'rows' => 10]]])['result'];
        self::assertNull($page);
    }

    /** @param list<string> $tables */
    private function createPreviewTables(array $tables): void
    {
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach ($tables as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match), $table);
            $this->admin->exec($match[0]);
        }
    }

    public function testGraphLeafHeaderCanPreviewAStoredGraphLocalColumn(): void
    {
        $this->admin->exec("INSERT INTO host (id, description, hostname, deleted) VALUES (10, 'core', 'core1', '')");
        $this->admin->exec("INSERT INTO graph_local (id, host_id, snmp_index) VALUES (11, 10, 'et42')");
        $this->admin->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (12, 11, 'Traffic')");
        $this->admin->exec("INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (2, 3, 1, 0, 'gtg.title_cache', 1, 'Traffic')");
        $this->admin->exec("UPDATE automation_tree_rule_items SET field='gl.snmp_index', search_pattern='^et(.*)$', replace_pattern='\${1}' WHERE id=4");
        $page = $this->page('automation_tree_rules.php', [], '', [], [], ['preview' => ['tree', 2, 'trees', ['item' => 4, 'rows' => 10]]])['result'];
        self::assertSame(1, $page['total']);
        self::assertSame(['et42', '42'], array_slice($page['rows'][0], -2));
        self::assertSame(['device' => 10, 'graph' => 0], $page['links'][0]);
    }

    /** @return array<string, int> script => realm */
    private function declaredRealms(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
        $realms = [];
        foreach (['automation_graph_rules.php', 'automation_tree_rules.php'] as $script) {
            self::assertSame(1, preg_match("/^    '" . preg_quote($script, '/') . "' => (\\d+),/m", $source, $match), $script);
            $realms[$script] = (int) $match[1];
        }

        return $realms;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $tables = [];
        foreach (self::DUMP as $table => $order) {
            $tables[$table] = $this->admin->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);
        }

        return self::strings($tables);
    }

    /** Rows read here and rows the child process reported differ only in scalar types. */
    private static function strings(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::strings(...), $value) : (string) $value;
    }

    /**
     * @param array{tables: array<string, list<array<string, mixed>>>} $run
     * @return array<string, mixed>
     */
    private function row(array $run, string $table, int $id): array
    {
        foreach ($run['tables'][$table] as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        self::fail($table . ' has no row ' . $id);
    }

    /** @return list<int> */
    private function ids(array $run, string $table): array
    {
        return array_map(static fn(array $row): int => (int) $row['id'], $run['tables'][$table]);
    }

    /** @return array<int, int> */
    private function sequences(array $run, string $table): array
    {
        $sequences = [];
        foreach ($run['tables'][$table] as $row) {
            $sequences[(int) $row['id']] = (int) $row['sequence'];
        }

        return $sequences;
    }

    /** @return list<string> */
    private function messages(array $run): array
    {
        return array_values(array_map(static fn(array $message): string => $message['message'], $run['messages']));
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $get
     * @return array<string, mixed>
     */
    private function graph(string $entry, array $post, array $get = []): array
    {
        return $this->page('automation_graph_rules.php', self::GRAPH_FUNCTIONS, $entry, $post, $get);
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $get
     * @return array<string, mixed>
     */
    private function tree(string $entry, array $post, array $get = []): array
    {
        return $this->page('automation_tree_rules.php', self::TREE_FUNCTIONS, $entry, $post, $get);
    }

    /**
     * A function of lib/api_automation.php, called as the previews and the poller call it.
     *
     * @param list<mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(string $function, array $arguments): array
    {
        return $this->page('automation_graph_rules.php', [], '', [], [], [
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
    private function page(string $script, array $functions, string $entry, array $post, array $get, array $extra = []): array
    {
        $scenario = $extra + [
            'entry' => $entry,
            'functions' => $functions,
            'post' => $post,
            'get' => $get,
            'dump' => self::DUMP,
            'forms' => false,
        ];
        $file = $this->directory . '/scenario.json';
        file_put_contents($file, json_encode($scenario, JSON_THROW_ON_ERROR));
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/automation-rule-writer-native.php', $script, $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['KADUPUL_TEST_SCHEMA' => $this->schema]),
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame('', $error);

        $run = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        // None of these functions fires a plugin hook, so a Symfony editor has none to keep.
        self::assertSame([], $run['hooks']);
        $run['tables'] = self::strings($run['tables']);

        return $run;
    }
}
