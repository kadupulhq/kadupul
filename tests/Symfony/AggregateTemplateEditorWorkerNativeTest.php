<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged bin/legacy-aggregate-template-editor.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql.
 */
final class AggregateTemplateEditorWorkerNativeTest extends TestCase
{
    private const array TABLES = ['aggregate_graph_templates', 'aggregate_graph_templates_item', 'aggregate_graph_templates_graph', 'aggregate_graphs'];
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
                (1, 1, 'on', 20, 'One', 1, '', '', 0, 0, 0, '', 0, 9), (2, 1, '', 21, 'Two', 1, 'keep', '', 0, 0, 0, '', 0, 9), (3, 2, 'on', 23, 'Three', 1, '', '', 0, 0, 0, '', 0, 9), (4, 0, '', 22, 'Free', 1, '', '', 0, 0, 0, '', 0, 9);");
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

    public function testAMalformedCommandIsRefusedBeforeTheDatabaseIsTouched(): void
    {
        $nonce = str_repeat('a', 32);
        foreach (['not json', '[]', '{"actor":1,"action":"select","id":0,"nonce":"x","payload":[]}', '{"actor":1,"action":"find","id":0,"nonce":"' . $nonce . '","payload":[]}',
            '{"actor":1,"action":"select","id":5,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"select","id":0,"nonce":"' . $nonce . '","payload":[],"extra":1}', str_repeat('x', 17000)] as $input) {
            $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', self::$candidate . '/bin/legacy-aggregate-template-editor.php'], self::$candidate, ['KADUPUL_AGGREGATE_TEMPLATE_TEST_SCHEMA' => $this->schema], $input, 120);
            $process->run();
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
    private function worker(int $actor, string $action, array $payload, string $poller = '1'): array
    {
        $nonce = bin2hex(random_bytes(16));
        $process = new Process(
            [PHP_BINARY, '-d', 'auto_prepend_file=', self::$candidate . '/bin/legacy-aggregate-template-editor.php'],
            self::$candidate,
            ['KADUPUL_AGGREGATE_TEMPLATE_TEST_SCHEMA' => $this->schema, 'KADUPUL_AGGREGATE_TEMPLATE_TEST_POLLER' => $poller],
            json_encode(['actor' => $actor, 'action' => $action, 'id' => 0, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR),
            120
        );
        $process->run();
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^KADUPUL_AGGREGATE_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$actor, $action, 0, $nonce], [$answer['actor'], $answer['action'], $answer['request_id'], $answer['nonce']]);

        return [(int) $process->getExitCode(), $answer];
    }
}
