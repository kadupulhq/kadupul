<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adds and removes an item of a data source and of a data template through the
 * unchanged bin/legacy-data-source-editor.php and
 * bin/legacy-data-template-editor.php: a refused change stores nothing. Also
 * the site and device choices and the search of the data source and graph
 * lists, and the defaults of a new graph without a template.
 */
final class DataItemChangeWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const array LISTS = ['bin/legacy-data-source-editor.php' => 'KADUPUL_DATA_SOURCE_RESULT', 'bin/legacy-graph-editor.php' => 'KADUPUL_GRAPH_EDITOR_RESULT'];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('data-item-change', 'bin/legacy-data-source-editor.php');
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 3), (9, 11);
            INSERT INTO data_template (id, hash, name) VALUES (3, '33333333333333333333333333333333', 'Source');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (3, 0, 3, 'Source', 'Source', 0);
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (601, '', 0, 3, 'ds');
            INSERT INTO data_local (id, host_id, data_template_id, snmp_query_id, snmp_index) VALUES (40, 0, 0, 0, ''), (41, 0, 3, 0, '');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (40, 40, 0, 'Plain', 'Plain', 0), (41, 41, 3, 'Templated', 'Templated', 0);
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (640, '', 40, 0, 'first')");
    }

    /** @return iterable<string, array{string, string, int, string}> worker, marker, id, item column */
    public static function itemOwners(): iterable
    {
        yield 'data source' => ['bin/legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', 40, 'local_data_id = 40'];
        // The template is used by data source 41, so it is removed first.
        yield 'data template' => ['bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 3, 'data_template_id = 3 AND local_data_id = 0'];
    }

    #[DataProvider('itemOwners')]
    public function testAnItemIsAddedAndRemovedOnlyAtTheCurrentRevision(string $worker, string $marker, int $id, string $owned): void
    {
        $this->db->exec('DELETE FROM data_template_data WHERE local_data_id = 41; DELETE FROM data_local WHERE id = 41');
        $count = fn(): int => (int) $this->db->query("SELECT COUNT(*) FROM data_template_rrd WHERE $owned")->fetchColumn();
        $run = fn(string $action, array $payload, int $target): array => $this->runWorker($worker, $marker, 9, $action, $payload, $target);
        $remove = $id === 40 ? 'rrd_id' : 'item';

        foreach (['rrd_add', 'rrd_remove'] as $action) {
            [$status, $answer] = $run($action, ['revision' => str_repeat('0', 64), $remove => 601], $id);
            self::assertSame([1, 'conflict'], [$status, $answer['status']], $action . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));
            [$status, $answer] = $run($action, ['revision' => str_repeat('0', 64), $remove => 601], 999);
            self::assertSame([1, 'not_found'], [$status, $answer['status']], $action . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));
        }
        self::assertSame(1, $count());

        $revision = $run('find', [], $id)[1]['result']['revision'];
        [$status, $answer] = $run('rrd_add', ['revision' => $revision], $id);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(2, $count());
        $added = $answer['result']['rrd_id'];

        $revision = $run('find', [], $id)[1]['result']['revision'];
        [$status, $answer] = $run('rrd_remove', ['revision' => $revision, $remove => $added], $id);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(1, $count());
    }

    public function testATemplatedDataSourceAndATemplateInUseKeepTheirItems(): void
    {
        $before = $this->db->query('SELECT * FROM data_template_rrd ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        [, $answer] = $this->runWorker('bin/legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', 9, 'rrd_add', ['revision' => 'stale'], 41);
        self::assertSame(['rejected', 'Templated Data Sources inherit items from their Data Template.'], [$answer['status'], $answer['result']['message']]);

        $revision = $this->runWorker('bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 9, 'find', [], 3)[1]['result']['revision'];
        [, $answer] = $this->runWorker('bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 9, 'rrd_add', ['revision' => $revision], 3);
        self::assertSame(['invalid', 'Data Templates in use cannot add Data Source Items.'], [$answer['status'], $answer['result']['message']]);
        self::assertSame($before, $this->db->query('SELECT * FROM data_template_rrd ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return iterable<string, array{int, list<string>}> the site asked for and the devices offered */
    public static function sites(): iterable
    {
        yield 'every site' => [-1, ['Elsewhere (b.invalid)', 'Nowhere (c.invalid)']];
        yield 'one site' => [7, ['Elsewhere (b.invalid)']];
        yield 'no site' => [0, ['Nowhere (c.invalid)']];
    }

    /** @param list<string> $devices */
    #[DataProvider('sites')]
    public function testBothListsOfferTheSitesAndTheDevicesOfTheChosenSite(int $site, array $devices): void
    {
        $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 5);
            INSERT INTO sites (id, name) VALUES (7, 'Depot'), (8, 'Annex');
            INSERT INTO host (id, description, hostname, site_id) VALUES (12, 'Elsewhere', 'b.invalid', 7), (13, 'Nowhere', 'c.invalid', 0)");

        foreach (self::LISTS as $worker => $marker) {
            [$status, $answer] = $this->runWorker($worker, $marker, 9, 'list', ['site_id' => $site]);

            self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
            // Every site, the install's own among them.
            self::assertSame($this->db->query('SELECT name FROM sites ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN), array_column($answer['result']['sites'], 'name'));
            self::assertSame($devices, array_column($answer['result']['devices'], 'name'));
        }
    }

    /** @return iterable<string, array{string, ?list<int>}> the search and the records found, or null when it is refused */
    public static function searches(): iterable
    {
        yield 'no search' => ['', [51, 50]];
        yield 'character class' => ['eth[0-9]/1', [50]];
        yield 'anchor' => ['^other', [51]];
        yield 'escaped parenthesis' => ['\\(eth', [50]];
        yield 'percent sign' => ['50%', [50]];
        // db_qstr_rlike() drops the bar, so the search is for "PlainOther".
        yield 'alternation' => ['Plain|Other', []];
        yield 'nested repeats' => ['(((a+)+)+)+$', []];
        yield 'unterminated class' => ['[unterminated', null];
        yield 'nothing to repeat' => ['?', null];
        yield 'empty class once the bar is dropped' => ['[|]', null];
        yield 'range of characters' => ['[é-ü]', []];
        yield 'range of bytes that is none of characters' => ['[ü-é]', null];
        yield 'too long' => [str_repeat('(a+)+', 11), null];
        yield 'semicolon' => ['a;b', null];
        // validate_is_regex() ends the expression at a bare apostrophe.
        yield 'apostrophe' => ["it's", null];
    }

    /** @param ?list<int> $found */
    #[DataProvider('searches')]
    public function testBothListsSearchByAUsableExpressionOnly(string $search, ?array $found): void
    {
        $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 5);
            DELETE FROM data_template_data WHERE local_data_id > 0;
            DELETE FROM data_local;
            INSERT INTO data_local (id, host_id, data_template_id, snmp_query_id, snmp_index) VALUES (50, 0, 0, 0, ''), (51, 0, 0, 0, '');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (50, 50, 0, 'Plain', 'Plain (eth0/1) 50%', 0), (51, 51, 0, 'Other', 'Other', 0);
            INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (50, 0, 0, 0, ''), (51, 0, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache) VALUES (50, 50, 0, 'Plain', 'Plain (eth0/1) 50%'), (51, 51, 0, 'Other', 'Other')");

        foreach (self::LISTS as $worker => $marker) {
            [$status, $answer] = $this->runWorker($worker, $marker, 9, 'list', ['rfilter' => $search]);
            $said = $worker . ' ' . json_encode($answer, JSON_THROW_ON_ERROR);

            if ($found === null) {
                self::assertSame([1, 'rejected', 'Invalid list filters.'], [$status, $answer['status'], $answer['result']['message'] ?? null], $said);
            } else {
                self::assertSame([0, 'ok', $found], [$status, $answer['status'], array_map(intval(...), array_column($answer['result']['records'] ?? [], 'id'))], $said);
            }
        }
    }

    public function testANewUntemplatedGraphStartsFromTheFormsDefaults(): void
    {
        $this->db->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 5)');
        $run = fn(string $action, array $payload): array => $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, $action, $payload)[1];

        $found = $run('find', ['host_id' => 0, 'untemplated' => true]);
        $values = $found['result']['graph_values'];
        self::assertSame(
            ['title', 'vertical_label', 'image_format_id', 'height', 'width', 'slope_mode', 'auto_scale', 'auto_scale_opts', 'auto_scale_log', 'scale_log_units',
                'auto_scale_rigid', 'auto_padding', 'base_value', 'unit_value', 'unit_exponent_value', 'upper_limit', 'lower_limit', 'alt_y_grid', 'right_axis', 'right_axis_label',
                'right_axis_format', 'right_axis_formatter', 'left_axis_formatter', 'no_gridfit', 'unit_length', 'tab_width', 'dynamic_labels', 'force_rules_legend', 'legend_position', 'legend_direction'],
            array_keys($values),
        );
        self::assertSame(array_keys($values), array_keys($found['result']['editable_graph_fields']));
        self::assertSame(
            ['image_format_id' => '1', 'height' => '120', 'width' => '500', 'slope_mode' => 'on', 'auto_scale' => 'on', 'auto_scale_opts' => '2', 'auto_padding' => 'on', 'base_value' => '1000', 'upper_limit' => '100', 'lower_limit' => '0', 'tab_width' => '30'],
            array_filter($values, static fn(string $value): bool => $value !== ''),
        );

        // A checkbox left unticked is not posted, so the save stores none as ticked.
        $saved = $run('save', ['revision' => '', 'settings' => ['host_id' => 0, 'untemplated' => true, 'graph_fields' => ['title' => 'Plain graph']]]);
        self::assertSame('ok', $saved['status'], json_encode($saved, JSON_THROW_ON_ERROR));
        $row = $this->db->query('SELECT title, height, width, slope_mode, auto_scale, auto_padding, auto_scale_opts, base_value, upper_limit, tab_width FROM graph_templates_graph WHERE local_graph_id = ' . (int) $saved['result']['id'])->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['Plain graph', '120', '500', '', '', '', '2', '1000', '100', '30'], array_map(strval(...), array_values($row)));
    }

    /** @return iterable<string, array{string, list<string>}> graph item type, consolidation functions */
    public static function legends(): iterable
    {
        yield 'three items' => ['LEGEND', ['4', '1', '3']];
        yield 'with a minimum' => ['LEGEND_CAMM', ['4', '1', '2', '3']];
    }

    /** @param list<string> $functions */
    #[DataProvider('legends')]
    public function testALegendNamesEveryItemItAdds(string $type, array $functions): void
    {
        $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 5);
            INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (70, 0, 0);
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache) VALUES (70, 70, 0, 'Plain', 'Plain')");
        $run = fn(string $action, array $payload): array => $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, $action, $payload, 70)[1];
        $found = $run('find', []);
        self::assertSame('ok', $found['status'], json_encode($found, JSON_THROW_ON_ERROR));

        $saved = $run('save_item', ['item_id' => 0, 'item' => ['graph_type_id' => ['LEGEND' => 10, 'LEGEND_CAMM' => 15][$type]], 'revision' => $found['result']['revision']]);
        self::assertSame('ok', $saved['status'], json_encode($saved, JSON_THROW_ON_ERROR));

        $rows = $this->db->query('SELECT id, consolidation_function_id FROM graph_templates_item WHERE local_graph_id = 70 ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame($functions, array_map(strval(...), array_values($rows)));
        self::assertSame(array_keys($rows), $saved['result']['item_ids']);
    }
}
