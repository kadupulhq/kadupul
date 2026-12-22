<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the unchanged bin/legacy-aggregate-template-editor.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql.
 */
final class AggregateTemplateEditorWorkerNativeTest extends TestCase
{
    use UnremovableWorkerBuffer;

    private const array TABLES = ['aggregate_graph_templates', 'aggregate_graph_templates_item', 'aggregate_graph_templates_graph', 'aggregate_graphs', 'aggregate_graphs_items', 'graph_templates_item'];
    private static ?\PDO $administrator = null;
    private static string $candidate = '';
    private static string $directory = '';
    private static string $dsn = '';
    private ?\PDO $db = null;
    private string $schema = '';

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            return;
        }
        self::$dsn = $dsn;
        self::$administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $root = dirname(__DIR__, 2);
        self::$directory = sys_get_temp_dir() . '/aggregate-template-native-' . bin2hex(random_bytes(8));
        self::$candidate = self::$directory . '/source';
        $filesystem = new Filesystem();
        $tracked = new Process(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root);
        self::assertSame(0, $tracked->run(), $tracked->getErrorOutput());
        foreach (explode("\0", trim($tracked->getOutput(), "\0")) as $path) {
            if (is_file($root . '/' . $path) && !is_link($root . '/' . $path)) {
                $filesystem->copy($root . '/' . $path, self::$candidate . '/' . $path, true);
            }
        }
        // The worker resolves include/ and lib/ through __DIR__, so they are
        // copies; the vendored classes are the same source either way.
        $filesystem->symlink($root . '/include/vendor', self::$candidate . '/include/vendor');
        $filesystem->mkdir([self::$candidate . '/log', self::$candidate . '/cache', self::$candidate . '/rra'], 0700);
        $filesystem->copy(self::$candidate . '/tests/Fixtures/aggregate-template-runtime-config.php', self::$candidate . '/include/config.php', true);
        self::assertSame(hash_file('sha256', $root . '/bin/legacy-aggregate-template-editor.php'), hash_file('sha256', self::$candidate . '/bin/legacy-aggregate-template-editor.php'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$directory !== '') {
            (new Filesystem())->remove(self::$directory);
        }
        self::$administrator = null;
    }

    protected function setUp(): void
    {
        if (self::$administrator === null) {
            self::markTestSkipped('Native MySQL/MariaDB DSN is required.');
        }
        $this->schema = 'kadupul_aggregate_template_' . bin2hex(random_bytes(8));
        self::$administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->db = new \PDO(
            rtrim((string) preg_replace('/dbname=[^;]*/', '', self::$dsn), ';') . ';dbname=' . $this->schema,
            getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root',
            getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true, \PDO::ATTR_STRINGIFY_FETCHES => true]
        );
        // Legacy install DDL contains historical zero timestamp defaults.
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach (self::statements((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql')) as $statement) {
            $this->db->exec($statement);
        }
        // Templates 1 and 2 have aggregate graphs, 3 has none; graph 22 follows no template. Template 1's graph 21 opted out of propagation.
        $this->db->exec("INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (10, 'queries', '', 0, 'Queries', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (10, 8), (10, 13);
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (11, 'page_only', '', 0, 'Page only', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (11, 5);
            INSERT INTO graph_templates (id, hash, name) VALUES (1, '11111111111111111111111111111111', 'Traffic');
            INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
                (1, 'Alpha <b>', 1, '', '', 0, 0, 0, '', 0, 9), (2, 'Beta', 1, 'pfx', 'on', 1, 2, 1, 'Total', 1, 9), (3, 'Gamma', 1, '', '', 0, 0, 0, '', 0, 9), (4, 'Delta', 1, '', '', 0, 0, 0, '', 0, 9);
            INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template, item_skip, item_total) VALUES (1, 5, 1, 0, '', ''), (1, 9, 2, 0, 'on', ''), (2, 5, 1, 0, '', ''), (3, 5, 1, 0, '', ''), (4, 5, 1, 0, '', '');
            INSERT INTO aggregate_graph_templates_graph (aggregate_template_id, height, width) VALUES (1, 120, 500), (2, 120, 500), (3, 120, 500), (4, 120, 500);
            INSERT INTO aggregate_graphs (id, aggregate_template_id, template_propogation, local_graph_id, title_format, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
                (1, 1, 'on', 20, 'One', 1, '', '', 0, 0, 0, '', 0, 9), (2, 1, '', 21, 'Two', 1, 'keep', '', 0, 0, 0, '', 0, 9), (3, 2, 'on', 23, 'Three', 1, '', '', 0, 0, 0, '', 0, 9), (4, 0, '', 22, 'Free', 1, '', '', 0, 0, 0, '', 0, 9);
            INSERT INTO graph_templates_graph (id, local_graph_id, local_graph_template_graph_id, graph_template_id, title, title_cache, height, width, vertical_label) VALUES (1, 0, 0, 1, 'Traffic', 'Traffic', 150, 600, 'bits'), (10, 10, 1, 1, 'One', 'One', 150, 600, ''),
                (11, 11, 1, 1, 'Two', 'Two', 150, 600, ''), (20, 20, 1, 1, 'Agg 20', 'Agg 20', 150, 600, ''), (21, 21, 1, 1, 'Agg 21', 'Agg 21', 150, 600, '');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (10, 1, 0, 0, ''), (11, 1, 0, 0, ''), (20, 1, 0, 0, ''), (21, 1, 0, 0, ''), (23, 1, 0, 0, '');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 1, 'FF', 4, 1, 'In', 1), (9, '', 0, 1, 0, 0, 2, 'FF', 4, 1, 'Out', 2),
                (11, '', 10, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (12, '', 10, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2),
                (21, '', 11, 1, 5, 201, 1, 'FF', 4, 1, 'In', 1), (22, '', 11, 1, 9, 202, 2, 'FF', 4, 1, 'Out', 2);
            INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_source_name) VALUES (101, '', 5, 1, 'traffic_in'), (102, '', 5, 2, 'traffic_out'), (201, '', 6, 1, 'traffic_in'), (202, '', 6, 2, 'traffic_out');
            INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 10, 1), (1, 11, 2), (2, 10, 1);");
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            self::$administrator?->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->db = null;
    }

    public function testSelectReportsTheAggregateGraphsThatUseEachTemplate(): void
    {
        [$status, $answer] = $this->worker(9, 'select', ['ids' => [1, 3, 2]]);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $templates = $answer['result']['templates'];
        // Every aggregate_graphs row that names the template counts, including the one that opted out of propagation.
        self::assertSame([[1, 'Alpha <b>', 2], [2, 'Beta', 1], [3, 'Gamma', 0]], array_map(static fn(array $row): array => [$row['id'], $row['name'], $row['graphs']], $templates));
        self::assertSame(AggregateTemplateSelection::revision($this->row(2), 1), $templates[1]['revision']);
        foreach ([[], [1, 1], [0], [1.5]] as $ids) {
            [$status, $answer] = $this->worker(9, 'select', ['ids' => $ids]);
            self::assertSame([1, 'invalid'], [$status, $answer['status']], json_encode($ids));
        }
        self::assertSame([1, 'not_found'], [$this->worker(9, 'select', ['ids' => [1, 99]])[0], $this->worker(9, 'select', ['ids' => [1, 99]])[1]['status']]);
        // Neither the wrong page realm nor the page realm without the console realm is a grant.
        self::assertSame('denied', $this->worker(10, 'select', ['ids' => [1]])[1]['status']);
        self::assertSame('denied', $this->worker(11, 'select', ['ids' => [1]])[1]['status']);
    }

    public function testDeleteRemovesTemplatesWithTheirItemsAndParametersAndDetachesTheirGraphs(): void
    {
        $graphs = $this->graphs();
        $members = $this->memberRows();
        [$status, $answer] = $this->worker(9, 'delete', $this->bulk([1, 3]));
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([2, 4], array_map('intval', $this->db->query('SELECT id FROM aggregate_graph_templates ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame(['2', '4'], $this->db->query('SELECT DISTINCT aggregate_template_id FROM aggregate_graph_templates_item ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['2', '4'], $this->db->query('SELECT aggregate_template_id FROM aggregate_graph_templates_graph ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
        // The graphs are kept; the ones that used a deleted template no longer follow any, and the others are untouched.
        $after = $this->graphs();
        self::assertSame(['0', ''], [$after[1]['aggregate_template_id'], $after[1]['template_propogation']]);
        self::assertSame(['0', ''], [$after[2]['aggregate_template_id'], $after[2]['template_propogation']]);
        self::assertSame($graphs[3], $after[3]);
        self::assertSame($graphs[4], $after[4]);
        // The member graphs and their graph template items are not the template's and stay as they were.
        self::assertSame($members, $this->memberRows());
        // Only those two columns changed on the detached graphs.
        self::assertSame(array_diff_key($graphs[1], ['aggregate_template_id' => 1, 'template_propogation' => 1]), array_diff_key($after[1], ['aggregate_template_id' => 1, 'template_propogation' => 1]));
        self::assertSame(array_diff_key($graphs[2], ['aggregate_template_id' => 1, 'template_propogation' => 1]), array_diff_key($after[2], ['aggregate_template_id' => 1, 'template_propogation' => 1]));
    }

    public function testDeleteRefusesAStaleSelectionAndWritesNothing(): void
    {
        $stale = $this->bulk([1, 2]);
        $stale['revisions'][2] = str_repeat('a', 64);
        // A graph created from the template after the confirmation changes what the page showed.
        $counted = $this->bulk([3]);
        $this->db->exec("INSERT INTO aggregate_graphs (id, aggregate_template_id, template_propogation, local_graph_id, title_format, graph_template_id, user_id) VALUES (9, 3, 'on', 29, 'Late', 1, 9)");
        $before = $this->state();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $stale)));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $counted)));
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'delete', ['revisions' => [99 => str_repeat('a', 64)]])));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(10, 'delete', $this->bulk([1]))));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(11, 'delete', $this->bulk([1]))));
        self::assertSame($before, $this->state());
        // A rename after the confirmation is a change too.
        $renamed = $this->bulk([4]);
        $this->db->exec("UPDATE aggregate_graph_templates SET name = 'Renamed' WHERE id = 4");
        $before = $this->state();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $renamed)));
        self::assertSame($before, $this->state());
    }

    public function testFindOffersANewTemplateInTwoSteps(): void
    {
        [$status, $answer] = $this->worker(9, 'find', ['graph_template_id' => 0], '1', 0);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        // The first step has only the graph templates to choose from.
        self::assertSame([null, null, '', [['id' => 1, 'name' => 'Traffic']]], [$answer['result']['template'], $answer['result']['graph_template'], $answer['result']['revision'], $answer['result']['graph_templates']]);
        self::assertArrayNotHasKey('fields', $answer['result']);

        [, $answer] = $this->worker(9, 'find', ['graph_template_id' => 1], '1', 0);
        $result = $answer['result'];
        self::assertSame(['id' => 1, 'name' => 'Traffic'], $result['graph_template']);
        self::assertNull($result['template']);
        self::assertSame(['|host_description|', 0], [$result['helpers'], $result['graphs']]);
        // The form fields are the legacy graph configuration definitions, none overridden for a new template.
        $fields = array_column($result['fields'], null, 'name');
        self::assertCount(29, $fields);
        self::assertArrayNotHasKey('title', $fields);
        self::assertSame(['textbox', 'Height (--height)', '150', false], [$fields['height']['method'], $fields['height']['label'], $fields['height']['value'], $fields['height']['override']]);
        self::assertSame(['checkbox', true, true], [$fields['slope_mode']['method'], $fields['slope_mode']['default'] === 'on', $fields['slope_mode']['value']]);
        self::assertSame('bits', $fields['vertical_label']['value']);
        self::assertSame(['drop_array', 'radio'], [$fields['image_format_id']['method'], $fields['auto_scale_opts']['method']]);
        self::assertNotEmpty($fields['image_format_id']['options']);
        self::assertNotSame('', $fields['height']['description']);
        self::assertStringNotContainsString('<br>', $fields['auto_scale_opts']['description']);
        // A new template totals every item and skips none, as the old form's script preset them.
        self::assertSame([[5, 'In', 'AREA', false, false, true], [9, 'Out', 'AREA', false, false, true]], array_map(static fn(array $item): array => [$item['id'], $item['title'], 'AREA', $item['skip'], $item['forced'], $item['total']], $result['items']));
        self::assertSame('1', array_column($result['choices']['total'], 'value')[0]);
        self::assertSame([8, 1, 1, 1], array_values($result['defaults']));
        // A graph template that does not exist, and a malformed one, are refused.
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'find', ['graph_template_id' => 99], '1', 0)));
        foreach (['x', -1, 1.5, 4294967296] as $bad) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'find', ['graph_template_id' => $bad], '1', 0)), json_encode($bad));
        }
    }

    public function testFindGivesThePageEveryFieldWithTheRangeOfItsColumnAndNothingTheCatalogLacks(): void
    {
        [, $answer] = $this->worker(9, 'find', ['graph_template_id' => 1], '1', 0);
        // What the page parses is exactly what the worker answered, for all 29 definitions.
        $state = AggregateTemplateEditorState::fromArray($answer['result']);
        self::assertCount(29, $state->fields);
        $ranges = [];
        foreach ($state->fields as $field) {
            $field->range === null || $ranges[$field->name] = $field->range;
        }
        // Only the free-text fields stored in an integer column have a range: mediumint(8) signed. A varchar column, a list and a checkbox have none.
        self::assertSame(['height' => [-8388608, 8388607], 'width' => [-8388608, 8388607], 'base_value' => [-8388608, 8388607]], $ranges);
        // Every text the page translates is in the English catalog, so no installation shows an untranslated key by mistake.
        $catalog = Yaml::parseFile(dirname(__DIR__, 2) . '/config/translations/aggregate_template.en.yaml');
        $texts = [];
        foreach ($state->fields as $field) {
            // A list drawn from the database holds installation data, which is shown as it is.
            $texts = [...$texts, $field->label, $field->description, ...($field->method === 'drop_sql' ? [] : array_column($field->options ?? [], 'label'))];
            $field->none === null || $texts[] = $field->none;
        }
        foreach ($state->choices as $choices) {
            $texts = [...$texts, ...array_column($choices, 'label')];
        }
        $missing = array_values(array_filter(array_unique($texts), static fn(string $text): bool => $text !== '' && !array_key_exists($text, $catalog)));
        self::assertSame([], $missing);
    }

    public function testWhatThePageBuildsFromARealFindIsWhatTheWorkerSaves(): void
    {
        [, $answer] = $this->worker(9, 'find', [], '1', 1);
        $state = AggregateTemplateEditorState::fromArray($answer['result']);
        // The form as the editor shows it, with one item totaled (the old page would not save without) and one override.
        $data = $state->formData();
        $data['items'][5]['total'] = true;
        $data['parameters']['height'] = ['override' => true, 'value' => '240'];
        $edit = $state->edit($data);
        $saved = $this->worker(9, 'save', ['settings' => $edit->toArray(), 'revision' => $state->revision], '1', 1);
        self::assertSame([0, 'ok'], [$saved[0], $saved[1]['status']], json_encode($saved[1], JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 1, 'changed' => true, 'graphs' => 2], $saved[1]['result']);
        self::assertSame(['on', '240', 'on'], array_values($this->db->query("SELECT t_height, height, (SELECT item_total FROM aggregate_graph_templates_item WHERE aggregate_template_id = 1 AND graph_templates_item_id = 5) FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 1")->fetch(\PDO::FETCH_ASSOC)));
        // Opened again, the editor shows what it saved, and saving that unchanged writes nothing.
        [, $again] = $this->worker(9, 'find', [], '1', 1);
        $reopened = AggregateTemplateEditorState::fromArray($again['result']);
        $unchanged = $this->worker(9, 'save', ['settings' => $reopened->edit($reopened->formData())->toArray(), 'revision' => $reopened->revision], '1', 1);
        self::assertSame([0, false], [$unchanged[0], $unchanged[1]['result']['changed']]);
    }

    public function testASaveRefusesANumberItsColumnCannotHoldBeforeAnyWrite(): void
    {
        $revision = $this->revision(1);
        $before = $this->state();
        foreach (['8388608', '-8388609', '99999999999999999999', '000000000000000000000000000009999999'] as $value) {
            foreach (['height', 'width', 'base_value'] as $field) {
                $answer = $this->worker(9, 'save', $this->save(['parameters' => [$field => ['override' => true, 'value' => $value]]], $revision), '1', 1);
                self::assertSame([1, 'invalid', $field, ['%min%' => '-8388608', '%max%' => '8388607']], [$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['parameters']], $field . ' ' . $value);
            }
        }
        self::assertSame($before, $this->state());
        // The bounds themselves are stored, and a value with leading zeros counts as the number it names.
        $answer = $this->worker(9, 'save', $this->save(['parameters' => ['height' => ['override' => true, 'value' => '8388607'], 'width' => ['override' => true, 'value' => '0000000000000000000000050']]], $revision), '1', 1);
        self::assertSame([0, 'ok'], [$answer[0], $answer[1]['status']]);
        self::assertSame(['8388607', '50'], array_values($this->db->query('SELECT height, width FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 1')->fetch(\PDO::FETCH_ASSOC)));
    }

    public function testFindReportsAnExistingTemplateWithItsOverridesAndItems(): void
    {
        $this->db->exec("UPDATE aggregate_graph_templates_graph SET t_height = 'on', height = 99, t_vertical_label = 'on', vertical_label = 'a&amp;b' WHERE aggregate_template_id = 1");
        [$status, $answer] = $this->worker(9, 'find', [], '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $result = $answer['result'];
        self::assertSame(['id' => 1, 'name' => 'Alpha <b>', 'graph_template_id' => 1, 'gprint_prefix' => '', 'gprint_format' => false, 'graph_type' => 0, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0], $result['template']);
        self::assertSame($this->revision(1), $result['revision']);
        // Every aggregate graph that names the template counts.
        self::assertSame(2, $result['graphs']);
        $fields = array_column($result['fields'], null, 'name');
        // An override shows the template's own value, entities as the old form displayed them; the rest show the graph template's.
        self::assertSame([['99', true], ['a&b', true], ['600', false]], [[$fields['height']['value'], $fields['height']['override']], [$fields['vertical_label']['value'], $fields['vertical_label']['override']], [$fields['width']['value'], $fields['width']['override']]]);
        // The saved item rows decide Skip and Total; item 9 is skipped.
        self::assertSame([[5, false, false], [9, true, false]], array_map(static fn(array $item): array => [$item['id'], $item['skip'], $item['total']], $result['items']));
        self::assertNotEmpty($result['color_templates'] ?? ['none']);
        // The page and console realms are both rechecked, and a missing template is a 404.
        self::assertSame('not_found', $this->worker(9, 'find', [], '1', 99)[1]['status']);
        self::assertSame('denied', $this->worker(10, 'find', [], '1', 1)[1]['status']);
        self::assertSame('denied', $this->worker(11, 'find', [], '1', 1)[1]['status']);
    }

    public function testASaveWritesTheTemplateAndPushesItOutToEveryAggregateGraphOfTheTemplate(): void
    {
        $revision = $this->revision(1);
        $members = $this->memberRows();
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Alpha 2', 'gprint_prefix' => 'pfx', 'graph_type' => 8, 'total' => 2, 'total_prefix' => 'Total', 'order_type' => 3,
            'parameters' => ['height' => ['override' => true, 'value' => '240'], 'slope_mode' => ['override' => true, 'value' => true], 'auto_scale' => ['override' => true, 'value' => false],
                'image_format_id' => ['override' => true, 'value' => '1'], 'right_axis_format' => ['override' => true, 'value' => '']]], $revision), '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 1, 'changed' => true, 'graphs' => 2], $answer['result']);
        self::assertSame(['Alpha 2', 'pfx', '8', '2', 'Total', '3', '9'], array_values($this->db->query('SELECT name, gprint_prefix, graph_type, total, total_prefix, order_type, user_id FROM aggregate_graph_templates WHERE id = 1')->fetch(\PDO::FETCH_ASSOC)));
        $parameters = $this->db->query('SELECT t_height, height, t_slope_mode, slope_mode, t_auto_scale, auto_scale, t_image_format_id, image_format_id, t_width, width FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['on', '240', 'on', 'on', 'on', '', 'on', '1', '', '0'], array_values($parameters));
        // The push-out wrote the graphs of the template, including the one that had stopped following it.
        foreach ([1, 2] as $graph) {
            self::assertSame(['1', 'on', 'pfx', '8', '2', 'Total', '3'], array_values($this->db->query('SELECT aggregate_template_id, template_propogation, gprint_prefix, graph_type, total, total_prefix, order_type FROM aggregate_graphs WHERE id = ' . $graph)->fetch(\PDO::FETCH_ASSOC)), 'graph ' . $graph);
        }
        // The push-out rewrites each graph's title format to the template's, which is empty (the legacy page did the same).
        self::assertSame(['', ''], [$this->graphs()[1]['title_format'], $this->graphs()[2]['title_format']]);
        self::assertSame('Three', $this->graphs()[3]['title_format']);
        // Only the aggregate graphs' own items are rebuilt; the member graphs' items are left alone.
        self::assertSame($members, $this->memberRows());
        // Graphs of other templates are not touched; item 9 stays skipped and the member graphs keep their own items.
        self::assertSame(['', 'pfx'], [$this->graphs()[3]['gprint_prefix'], $this->graphs()[1]['gprint_prefix']]);
        self::assertSame([['5', '', ''], ['9', 'on', '']], array_map(static fn(array $row): array => [$row['graph_templates_item_id'], $row['item_skip'], $row['item_total']], $this->db->query('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = 1 ORDER BY graph_templates_item_id')->fetchAll(\PDO::FETCH_ASSOC)));
        // Graph 21 opted out of propagation and has the one member graph 10; the push-out rebuilds it from that member alone.
        self::assertSame(['101'], $this->db->query('SELECT task_item_id FROM graph_templates_item WHERE local_graph_id = 21 AND task_item_id > 0 ORDER BY sequence')->fetchAll(\PDO::FETCH_COLUMN));
        // Another template's graph parameters are not the saved template's.
        self::assertSame(['500', '500', '500'], $this->db->query('SELECT width FROM aggregate_graph_templates_graph WHERE aggregate_template_id > 1 ORDER BY aggregate_template_id')->fetchAll(\PDO::FETCH_COLUMN));
        // Item 9 is skipped, so each member graph contributes only its first item to the regenerated graph, ahead of the legend totals.
        self::assertSame(['101', '201'], $this->db->query('SELECT task_item_id FROM graph_templates_item WHERE local_graph_id = 20 AND task_item_id > 0 ORDER BY sequence')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testASaveThatChangesNothingWritesNothingAndSkipsThePushOut(): void
    {
        $this->worker(9, 'save', $this->save([], $this->revision(1)), '1', 1);
        // A value only the push-out writes survives a save that changes nothing.
        $this->db->exec("UPDATE aggregate_graphs SET gprint_prefix = 'dirty' WHERE id = 1");
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'save', $this->save([], $this->revision(1)), '1', 1);
        self::assertSame([0, ['id' => 1, 'changed' => false, 'graphs' => 0]], [$status, $answer['result']]);
        self::assertSame($before, $this->state());
    }

    public function testUntickingAnItemAloneIsSavedAndPushedOut(): void
    {
        // The old page compared only the fields the form posted, so unticking Skip on its own was lost.
        $this->db->exec("UPDATE aggregate_graphs SET gprint_prefix = 'dirty' WHERE id = 1");
        $this->worker(9, 'save', $this->save([], $this->revision(1)), '1', 1);
        $items = [5 => ['color_template' => 0, 'skip' => false, 'total' => false], 9 => ['color_template' => 3, 'skip' => false, 'total' => true]];
        [$status, $answer] = $this->worker(9, 'save', $this->save(['items' => $items], $this->revision(1)), '1', 1);
        self::assertSame([0, ['id' => 1, 'changed' => true, 'graphs' => 2]], [$status, $answer['result']]);
        self::assertSame([['5', '0', '', ''], ['9', '3', '', 'on']], array_map(static fn(array $row): array => [$row['graph_templates_item_id'], $row['color_template'], $row['item_skip'], $row['item_total']], $this->db->query('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = 1 ORDER BY graph_templates_item_id')->fetchAll(\PDO::FETCH_ASSOC)));
        self::assertSame('', $this->graphs()[1]['gprint_prefix']);
    }

    public function testATemplateNoAggregateGraphUsesIsSavedAndHasNothingToRegenerate(): void
    {
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Gamma 2'], $this->revision(3)), '1', 3);
        // The old page reported this as a failed regeneration after it had saved.
        self::assertSame([0, 'ok', ['id' => 3, 'changed' => true, 'graphs' => 0]], [$status, $answer['status'], $answer['result']]);
        self::assertSame('Gamma 2', $this->db->query('SELECT name FROM aggregate_graph_templates WHERE id = 3')->fetchColumn());
    }

    public function testANewTemplateIsSavedWithItsParametersAndItems(): void
    {
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Delta 2', 'total' => 1, 'total_type' => 1, 'order_type' => 1, 'items' => [5 => ['color_template' => 0, 'skip' => true, 'total' => false], 9 => ['color_template' => 7, 'skip' => false, 'total' => true]]], null), '1', 0);
        self::assertSame([0, ['id' => 5, 'changed' => true, 'graphs' => 0]], [$status, $answer['result']]);
        self::assertSame(['Delta 2', '1', '9'], array_values($this->db->query('SELECT name, graph_template_id, user_id FROM aggregate_graph_templates WHERE id = 5')->fetch(\PDO::FETCH_ASSOC)));
        self::assertSame('1', $this->db->query('SELECT COUNT(*) FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 5')->fetchColumn());
        self::assertSame([['5', '1', '0', 'on', ''], ['9', '2', '7', '', 'on']], array_map(static fn(array $row): array => [$row['graph_templates_item_id'], $row['sequence'], $row['color_template'], $row['item_skip'], $row['item_total']], $this->db->query('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = 5 ORDER BY graph_templates_item_id')->fetchAll(\PDO::FETCH_ASSOC)));
        // The new template opens in the editor with what was saved.
        [, $found] = $this->worker(9, 'find', [], '1', 5);
        self::assertSame([[5, true, false], [9, false, true]], array_map(static fn(array $item): array => [$item['id'], $item['skip'], $item['total']], $found['result']['items']));
    }

    public function testAFailedPushOutUndoesTheWholeSave(): void
    {
        // Template 2's aggregate graph has no member graphs, so its regeneration fails after the rows were written.
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Beta 2', 'gprint_prefix' => 'pfx', 'gprint_format' => true, 'graph_type' => 1, 'total' => 2, 'total_type' => 1, 'total_prefix' => 'Total', 'order_type' => 1, 'parameters' => ['height' => ['override' => true, 'value' => '240']]], $this->revision(2)), '1', 2);
        self::assertSame([1, 'regeneration_failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testAStaleOrMissingRevisionIsAConflictAndWritesNothing(): void
    {
        $stale = $this->revision(1);
        $this->db->exec("UPDATE aggregate_graph_templates_item SET color_template = 4 WHERE aggregate_template_id = 1 AND graph_templates_item_id = 5");
        $before = $this->state();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], $stale), '1', 1)));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], null), '1', 1)));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], 'x'), '1', 1)));
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'save', $this->save([], $stale), '1', 99)));
        self::assertSame($before, $this->state());
    }

    public function testARefusedFormWritesNothing(): void
    {
        $revision = $this->revision(1);
        $before = $this->state();
        $cases = [
            'name' => [['name' => ' '], 'name'],
            'name too long' => [['name' => str_repeat('n', 65)], 'name'],
            'prefix with a line break' => [['gprint_prefix' => "a\nb"], 'gprint_prefix'],
            'graph type not offered' => [['graph_type' => 77], 'graph_type'],
            'total not offered' => [['total' => 9], 'total'],
            'another graph template' => [['graph_template_id' => 2], 'graph_template_id'],
            'unknown override' => [['parameters' => ['nonsense' => ['override' => true, 'value' => 'x']]], 'nonsense'],
            'text for a checkbox' => [['parameters' => ['slope_mode' => ['override' => true, 'value' => 'on']]], 'slope_mode'],
            'bool for a textbox' => [['parameters' => ['height' => ['override' => true, 'value' => true]]], 'height'],
            'value longer than the column' => [['parameters' => ['unit_exponent_value' => ['override' => true, 'value' => '123456']]], 'unit_exponent_value'],
            'choice not offered' => [['parameters' => ['image_format_id' => ['override' => true, 'value' => '99']]], 'image_format_id'],
            'value outside its grammar' => [['parameters' => ['height' => ['override' => true, 'value' => 'tall']]], 'height'],
            'item color beyond its column' => [['items' => [5 => ['color_template' => 4294967296, 'skip' => false, 'total' => false]]], null],
            'item the graph template lacks' => [['items' => [77 => ['color_template' => 0, 'skip' => false, 'total' => true]]], 'items'],
        ];
        foreach ($cases as $name => [$override, $field]) {
            $answer = $this->worker(9, 'save', $this->save($override, $revision), '1', 1);
            self::assertSame([1, 'invalid', $field], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']], $name);
        }
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'save', $this->save(['graph_template_id' => 99], null), '1', 0)));
        foreach ([['settings' => 'x'], ['settings' => ['name' => 'x']], ['settings' => array_merge($this->save([], null)['settings'], ['items' => 'x']), 'revision' => null], []] as $payload) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'save', $payload, '1', 1)), json_encode($payload));
        }
        self::assertSame($before, $this->state());
    }

    public function testASaveRechecksTheRealmsAndRefusesACollector(): void
    {
        $before = $this->state();
        $save = $this->save(['name' => 'Nope'], $this->revision(1));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(10, 'save', $save, '1', 1)));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(11, 'save', $save, '1', 1)));
        // A secondary collector does not write.
        self::assertSame([1, 'failed'], $this->outcome($this->worker(9, 'save', $save, '2', 1)));
        self::assertSame([1, 'failed'], $this->outcome($this->worker(9, 'find', [], '2', 1)));
        self::assertSame($before, $this->state());
    }

    public function testFindDescribesEveryKindOfGraphItemAndTheDataQueryReplacementValues(): void
    {
        $this->db->exec("INSERT INTO graph_templates (id, hash, name) VALUES (2, '22222222222222222222222222222222', 'Mixed');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, graph_type_id, consolidation_function_id, text_format, value, hard_return, sequence, color_id) VALUES
                (31, '', 0, 2, 1, 1, 'hi', '', '', 1, 0), (32, '', 0, 2, 1, 1, '', '', 'on', 2, 0), (33, '', 0, 2, 2, 1, '', '10', '', 3, 0), (34, '', 0, 2, 2, 1, '', '|sum:x|', '', 4, 0),
                (35, '', 0, 2, 3, 1, '', '5', '', 5, 0), (36, '', 0, 2, 30, 1, 'mark', '', '', 6, 0), (37, '', 0, 2, 40, 1, '', '', '', 7, 0), (38, '', 0, 2, 9, 1, 'In', '', '', 8, 1), (39, '', 0, 2, 4, 1, 'Out', '', '', 9, 2);
            INSERT INTO aggregate_graph_templates (id, name, graph_template_id, user_id) VALUES (5, 'Mixed agg', 2, 9);
            INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES (5);
            INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template, t_graph_type_id, graph_type_id, item_skip, item_total) VALUES
                (5, 38, 8, 2, 'on', 5, '', 'on'), (5, 39, 9, 0, '', 0, '', '');
            INSERT INTO snmp_query (id, hash, xml_path, name) VALUES (1, '33333333333333333333333333333333', '<path_cacti>/resource/snmp_queries/host_disk.xml', 'Disks'), (2, '44444444444444444444444444444444', '<path_cacti>/resource/snmp_queries/missing.xml', 'Gone');
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, graph_template_id, name) VALUES (1, '55555555555555555555555555555555', 1, 2, 'Disk graph'), (2, '66666666666666666666666666666666', 2, 1, 'Gone graph');");
        [$status, $answer] = $this->worker(9, 'find', [], '1', 5);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $items = array_column($answer['result']['items'], null, 'id');
        self::assertSame(
            [['COMMENT: hi', false], ['COMMENT: ', true], ['HRULE: 10', true], ['HRULE: |sum:x|', false], ['VRULE: 5', true], ['(): mark', false], ['TEXTALIGN: ', false]],
            array_map(static fn(int $id): array => [$items[$id]['title'], $items[$id]['forced']], [31, 32, 33, 34, 35, 36, 37])
        );
        // A forced item is skipped and never totalled, as the old form's hidden fields were.
        self::assertSame([true, false], [$items[33]['skip'], $items[33]['total']]);
        // The type the template overrides is shown, with the item's color template and totals as stored.
        self::assertSame(['LINE2', 2, false, true], [$items[38]['type'], $items[38]['color_template'], $items[38]['skip'], $items[38]['total']]);
        self::assertSame(['LINE1', false], [$items[39]['type'], $items[39]['skip']]);
        // Only the query's input fields are replacement values.
        self::assertSame('|host_description|, |query_hrStorageIndex|, |query_hrStorageDescr|, |query_hrStorageAllocationUnits|', $answer['result']['helpers']);
        // A query whose XML is missing offers none.
        [, $answer] = $this->worker(9, 'find', ['graph_template_id' => 1], '1', 0);
        self::assertSame('|host_description|', $answer['result']['helpers']);
    }

    public function testASaveThatIsNotStoredAsPostedIsNotCommitted(): void
    {
        // A trigger that rewrites what is stored makes the read-back differ from the save: first an item, then a graph parameter.
        $this->db->exec("CREATE TRIGGER rewrite_total BEFORE INSERT ON aggregate_graph_templates_item FOR EACH ROW SET NEW.item_total = ''");
        $this->db->exec('CREATE TRIGGER rewrite_height BEFORE UPDATE ON aggregate_graph_templates_graph FOR EACH ROW SET NEW.height = 7');
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Delta 2', 'total' => 1, 'total_type' => 1, 'order_type' => 1, 'items' => [5 => ['color_template' => 0, 'skip' => false, 'total' => true]]], null), '1', 0);
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
        $this->db->exec('DROP TRIGGER rewrite_total');
        [$status, $answer] = $this->worker(9, 'save', $this->save(['parameters' => ['height' => ['override' => true, 'value' => '240']]], $this->revision(3)), '1', 3);
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testMalformedSelectionsAreRefusedBeforeAnyWrite(): void
    {
        $before = $this->state();
        $good = str_repeat('a', 64);
        $cases = [
            'no payload revisions' => [],
            'no revisions' => ['revisions' => []],
            'revisions not an object' => ['revisions' => 'x'],
            'revision not a hash' => ['revisions' => [1 => 'zz']],
            'id out of range' => ['revisions' => [4294967296 => $good]],
            'too many' => ['revisions' => array_fill_keys(range(1, 101), $good)],
        ];
        foreach ($cases as $name => $payload) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'delete', $payload)), $name);
        }
        self::assertSame($before, $this->state());
    }

    public function testAFailureWhileDeletingLeavesEverythingInPlace(): void
    {
        $before = $this->state();
        // The graphs of the second template fail to detach after the template rows and items went.
        $this->db->exec("CREATE TRIGGER fail_detach BEFORE UPDATE ON aggregate_graphs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'delete', $this->bulk([1, 3]));
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testASecondaryCollectorRefusesEveryOperation(): void
    {
        $before = $this->state();
        foreach (['select' => ['ids' => [1]], 'delete' => ['revisions' => [1 => str_repeat('a', 64)]]] as $action => $payload) {
            [$status, $answer] = $this->worker(9, $action, $payload, '2');
            self::assertSame([1, 'failed'], [$status, $answer['status']], $action);
        }
        self::assertSame($before, $this->state());
    }

    public function testOutputThatCannotBeDroppedFailsTheCommand(): void
    {
        [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->worker(9, 'find', [], '1', 1));
        self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']]);
    }

    public function testAMalformedCommandIsRefusedBeforeTheDatabaseIsTouched(): void
    {
        $nonce = str_repeat('a', 32);
        foreach (['not json', '[]', '{"actor":1,"action":"select","id":0,"nonce":"x","payload":[]}', '{"actor":1,"action":"frobnicate","id":0,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"find","id":4294967296,"nonce":"' . $nonce . '","payload":[]}',
            '{"actor":1,"action":"select","id":5,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"select","id":0,"nonce":"' . $nonce . '","payload":[],"extra":1}', str_repeat('x', 70000)] as $input) {
            $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-aggregate-template-editor.php'))->run($input, ['KADUPUL_AGGREGATE_TEMPLATE_TEST_SCHEMA' => $this->schema]);
            self::assertSame(1, $process->getExitCode(), $input);
            self::assertSame(1, preg_match('/^KADUPUL_AGGREGATE_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
            self::assertSame('invalid', json_decode($match[1], true)['status'], $input);
        }
    }

    /**
     * Splits an install script the way the mysql client does, honouring its
     * DELIMITER lines, which the server itself does not understand.
     *
     * @return list<string>
     */
    private static function statements(string $script): array
    {
        $statements = [];
        $delimiter = ';';
        $buffer = '';
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $match) === 1) {
                $delimiter = $match[1];
                continue;
            }
            $buffer .= $line . "\n";
            if (str_ends_with(rtrim($line), $delimiter)) {
                $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /** @return string the revision an editor opened now would carry */
    private function revision(int $id): string
    {
        $row = $this->db->query('SELECT id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id FROM aggregate_graph_templates WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $parameters = $this->db->query('SELECT * FROM aggregate_graph_templates_graph WHERE aggregate_template_id = ' . $id)->fetch(\PDO::FETCH_ASSOC) ?: [];
        $items = $this->db->query('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = ' . $id . ' ORDER BY graph_templates_item_id')->fetchAll(\PDO::FETCH_ASSOC);

        return AggregateTemplateEdit::revision($row, $parameters, $items);
    }

    /**
     * The payload of an editor save: template 1's unchanged settings with the given parts replaced.
     *
     * @param array<string, mixed> $override
     * @return array{settings: array<string, mixed>, revision?: string|null}
     */
    private function save(array $override, ?string $revision): array
    {
        $settings = $override + ['name' => 'Alpha <b>', 'graph_template_id' => 1, 'gprint_prefix' => '', 'gprint_format' => false, 'graph_type' => 0, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0,
            'parameters' => [], 'items' => [5 => ['color_template' => 0, 'skip' => false, 'total' => false], 9 => ['color_template' => 0, 'skip' => true, 'total' => false]]];

        return $revision === null ? ['settings' => $settings] : ['settings' => $settings, 'revision' => $revision];
    }

    /** @return array<string, string> a stored template row, as the worker reads it */
    private function row(int $id): array
    {
        return $this->db->query('SELECT id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id FROM aggregate_graph_templates WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, string>> every aggregate graph row, keyed by id */
    private function graphs(): array
    {
        $rows = [];
        foreach ($this->db->query('SELECT * FROM aggregate_graphs ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }

    /** @return array{list<array<string, string>>, list<array<string, string>>} the member graphs' items and their list */
    private function memberRows(): array
    {
        return [
            $this->db->query('SELECT * FROM graph_templates_item WHERE local_graph_id IN (10, 11) ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
            $this->db->query('SELECT * FROM aggregate_graphs_items ORDER BY 1, 2, 3')->fetchAll(\PDO::FETCH_ASSOC),
        ];
    }

    /** @return array<string, list<array<string, string>>> */
    private function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table) {
            $state[$table] = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY 1, 2')->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }

    /**
     * @param list<int> $ids
     * @return array{revisions: array<int, string>} the revisions a confirmation page would carry now
     */
    private function bulk(array $ids): array
    {
        $revisions = [];
        foreach ($ids as $id) {
            $graphs = (int) $this->db->query('SELECT COUNT(*) FROM aggregate_graphs WHERE aggregate_template_id = ' . $id)->fetchColumn();
            $revisions[$id] = AggregateTemplateSelection::revision($this->row($id), $graphs);
        }

        return ['revisions' => $revisions];
    }

    /**
     * @param array{0: int, 1: array<string, mixed>} $answer
     * @return array{int, string}
     */
    private function outcome(array $answer): array
    {
        return [$answer[0], $answer[1]['status']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(int $actor, string $action, array $payload, string $poller = '1', int $id = 0): array
    {
        $nonce = bin2hex(random_bytes(16));
        $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-aggregate-template-editor.php'))->run(
            json_encode(['actor' => $actor, 'action' => $action, 'id' => $id, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR),
            ['KADUPUL_AGGREGATE_TEMPLATE_TEST_SCHEMA' => $this->schema, 'KADUPUL_AGGREGATE_TEMPLATE_TEST_POLLER' => $poller]
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^KADUPUL_AGGREGATE_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$actor, $action, $id, $nonce], [$answer['actor'], $answer['action'], $answer['request_id'], $answer['nonce']]);

        return [(int) $process->getExitCode(), $answer];
    }
}
