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
 * Characterizes what host_templates.php writes today: its save, its item add
 * and remove actions and its bulk actions, run as the page's own functions
 * against tables made from cacti.sql. The Symfony editor must reproduce every
 * assertion here before the page becomes a forwarding shim. A bulk sync is
 * checked at the boundary: the page hands each template to
 * api_device_template_sync_template() and nothing else.
 */
final class HostTemplateWriterDatabaseTest extends TestCase
{
    private const TABLES = ['host_template', 'host_template_graph', 'host_template_snmp_query', 'host'];
    private const DUMP = [
        'host_template' => 'id',
        'host_template_graph' => 'host_template_id, graph_template_id',
        'host_template_snmp_query' => 'host_template_id, snmp_query_id',
    ];
    private string $schema;
    private PDO $admin;
    private string $directory;

    /**
     * The worker connects to the task-owned schema, which only the disposable
     * server's administrator identity can reach when the job's ordinary
     * application account has no grant on a randomly named database.
     *
     * @return array<string, string>
     */
    private function workerIdentity(): array
    {
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';

        return [
            'KADUPUL_TEST_MYSQL_USER' => (string) (getenv($prefix . 'USER') ?: 'root'),
            'KADUPUL_TEST_MYSQL_PASSWORD' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        ];
    }

    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
        $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'tplwriter_' . bin2hex(random_bytes(6));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->admin->exec('USE `' . $this->schema . '`');
        $this->admin->exec("SET SESSION sql_mode = ''");
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match), $table);
            $this->admin->exec($match[0]);
        }
        foreach ([
            "INSERT INTO host_template (id, hash, name, class) VALUES (1, '11111111111111111111111111111111', 'Alpha', 'router'), (2, '22222222222222222222222222222222', 'Beta', ''), (3, '33333333333333333333333333333333', 'Gamma', '')",
            'INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1, 10), (1, 11), (2, 10)',
            'INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (1, 20), (2, 21)',
            "INSERT INTO host (id, description, hostname, host_template_id, deleted) VALUES (100, 'live on 1', 'a', 1, ''), (101, 'live on 2', 'b', 2, ''), (102, 'removed on 1', 'c', 1, 'on')",
        ] as $sql) {
            $this->admin->exec($sql);
        }
        $this->directory = sys_get_temp_dir() . '/tplwriter-' . bin2hex(random_bytes(6));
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

    public function testSavingANewTemplateCreatesItWithAFreshHashAndOpensItsEditor(): void
    {
        $run = $this->page('form_save', ['id' => '0', 'name' => 'Edge', 'class' => 'switch', 'save_component_template' => '1']);

        self::assertCount(4, $run['tables']['host_template']);
        $new = $run['tables']['host_template'][3];
        self::assertSame(['Edge', 'switch'], [$new['name'], $new['class']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $new['hash']);
        self::assertSame(['Location: host_templates.php?header=false&action=edit&id=' . $new['id']], $run['redirects']);
        self::assertSame([], $run['hooks']);
    }

    public function testSavingAnExistingTemplateKeepsItsIdentityAndHash(): void
    {
        $run = $this->page('form_save', ['id' => '1', 'name' => 'Alpha renamed', 'class' => 'switch', 'save_component_template' => '1']);

        self::assertSame([1, '11111111111111111111111111111111', 'Alpha renamed', 'switch'], array_values($run['tables']['host_template'][0]));
        self::assertCount(3, $run['tables']['host_template']);
        self::assertSame(['Location: host_templates.php?header=false&action=edit&id=1'], $run['redirects']);
    }

    public function testAnEmptyNameWritesNothingAndReturnsToTheSameEditor(): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_save', ['id' => '2', 'name' => '', 'class' => 'router', 'save_component_template' => '1']);

        self::assertSame($before['host_template'], $run['tables']['host_template']);
        self::assertSame(['name' => 'name'], $run['errors']);
        self::assertSame(['Location: host_templates.php?header=false&action=edit&id=2'], $run['redirects']);
    }

    public function testASaveWithoutTheComponentMarkerDoesNothing(): void
    {
        $run = $this->page('form_save', ['id' => '1', 'name' => 'Ignored', 'class' => '']);

        self::assertSame('Alpha', $run['tables']['host_template'][0]['name']);
        self::assertSame([], $run['redirects']);
    }

    public function testAddingAGraphTemplateReplacesAnExistingLink(): void
    {
        $post = ['host_template_id' => '2', 'graph_template_id' => '12'];
        $run = $this->page('template_item_add_gt', $post);
        self::assertSame([[2, 10], [2, 12]], $this->pairs($run['tables']['host_template_graph'], 2, 'graph_template_id'));
        // The same link twice is one row (REPLACE INTO).
        $again = $this->page('template_item_add_gt', ['host_template_id' => '2', 'graph_template_id' => '10']);
        self::assertSame([[2, 10], [2, 12]], $this->pairs($again['tables']['host_template_graph'], 2, 'graph_template_id'));
    }

    public function testAddingADataQueryLinksItOnce(): void
    {
        $run = $this->page('template_item_add_dq', ['host_template_id' => '2', 'snmp_query_id' => '22']);

        self::assertSame([[2, 21], [2, 22]], $this->pairs($run['tables']['host_template_snmp_query'], 2, 'snmp_query_id'));
    }

    public function testRemovingAGraphTemplateOrDataQueryUnlinksOnlyThatPair(): void
    {
        $gt = $this->page('template_item_remove_gt', ['id' => '10', 'host_template_id' => '1']);
        self::assertSame([[1, 11], [2, 10]], array_map(static fn(array $row): array => [(int) $row['host_template_id'], (int) $row['graph_template_id']], $gt['tables']['host_template_graph']));

        $dq = $this->page('template_item_remove_dq', ['id' => '20', 'host_template_id' => '1']);
        self::assertSame([[2, 21]], array_map(static fn(array $row): array => [(int) $row['host_template_id'], (int) $row['snmp_query_id']], $dq['tables']['host_template_snmp_query']));
    }

    public function testBulkDeleteRemovesTheTemplatesAndTheirLinksAndDetachesLiveDevices(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '1', 'selected_items' => serialize([1, 3])]);

        self::assertSame([2], array_map(static fn(array $row): int => (int) $row['id'], $run['tables']['host_template']));
        self::assertSame([[2, 10]], array_map(static fn(array $row): array => [(int) $row['host_template_id'], (int) $row['graph_template_id']], $run['tables']['host_template_graph']));
        self::assertSame([[2, 21]], array_map(static fn(array $row): array => [(int) $row['host_template_id'], (int) $row['snmp_query_id']], $run['tables']['host_template_snmp_query']));
        // A live device is detached; a device already marked deleted keeps its stale reference.
        self::assertSame(['100' => '0', '101' => '2', '102' => '1'], $this->deviceTemplates());
        self::assertSame(['Location: host_templates.php?header=false'], $run['redirects']);
    }

    public function testBulkDuplicateCopiesTheLinksUnderANewIdentityAndTitle(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '2', 'selected_items' => serialize([1]), 'title_format' => '<template_title> (copy)'], extract: true);

        self::assertCount(4, $run['tables']['host_template']);
        $copy = $run['tables']['host_template'][3];
        self::assertSame(['Alpha (copy)', 'router'], [$copy['name'], $copy['class']]);
        self::assertNotSame('11111111111111111111111111111111', $copy['hash']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $copy['hash']);
        self::assertSame([[1, 10], [1, 11], [2, 10], [(int) $copy['id'], 10], [(int) $copy['id'], 11]], $this->pairs($run['tables']['host_template_graph']));
        self::assertSame([[1, 20], [2, 21], [(int) $copy['id'], 20]], $this->pairs($run['tables']['host_template_snmp_query']));
    }

    public function testDuplicatingAMissingTemplateAddsNothing(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '2', 'selected_items' => serialize([99]), 'title_format' => '<template_title> (copy)'], extract: true);

        self::assertCount(3, $run['tables']['host_template']);
        self::assertSame(['Location: host_templates.php?header=false'], $run['redirects']);
    }

    public function testBulkSyncHandsEachTemplateToTheDeviceSyncAndWritesNothingItself(): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_actions', ['drp_action' => '3', 'selected_items' => serialize([2, 1])], extract: true);

        self::assertSame([['api_device_template_sync_template', [2]], ['api_device_template_sync_template', [1]]], $run['calls']);
        self::assertSame($before, $run['tables']);
    }

    public function testAnUnreadableSelectionAppliesNoAction(): void
    {
        foreach (['not serialized', serialize([[1]]), serialize(['x'])] as $selection) {
            $run = $this->page('form_actions', ['drp_action' => '1', 'selected_items' => $selection]);

            self::assertCount(3, $run['tables']['host_template'], $selection);
            self::assertSame(['Location: host_templates.php?header=false'], $run['redirects']);
        }
    }

    /** @return array<string, list<array<string, string>>> */
    private function snapshot(): array
    {
        $tables = [];
        foreach (self::DUMP as $table => $order) {
            $tables[$table] = $this->admin->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);
        }

        return $tables;
    }

    /** @return array<string, string> */
    private function deviceTemplates(): array
    {
        $rows = $this->admin->query('SELECT id, host_template_id FROM host ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map('strval', $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{int, int}>
     */
    private function pairs(array $rows, ?int $only = null, string $second = ''): array
    {
        $keys = array_keys($rows[0] ?? ['a' => 0, 'b' => 0]);
        $pairs = array_map(static fn(array $row): array => [(int) $row[$keys[0]], (int) $row[$keys[1]]], $rows);
        if ($only !== null) {
            $pairs = array_values(array_filter($pairs, static fn(array $pair): bool => $pair[0] === $only));
        }
        sort($pairs);

        return $pairs;
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $get
     * @return array{redirects: list<string>, hooks: list<array<int, mixed>>, calls: list<array<int, mixed>>, messages: array<int, mixed>, errors: array<string, string>, tables: array<string, list<array<string, string>>>}
     */
    private function page(string $entry, array $post, array $get = [], bool $extract = false): array
    {
        $functions = ['form_save', 'form_actions', 'template_item_add_dq', 'template_item_add_gt', 'template_item_remove_gt', 'template_item_remove_dq'];
        $scenario = [
            'entry' => $entry,
            'functions' => $functions,
            'post' => $post,
            'get' => $get,
            'dump' => self::DUMP,
            'forms' => $extract,
            'extract' => $extract ? ['lib/api_device.php' => ['api_duplicate_device_template']] : [],
            'stub' => $extract ? ['api_device_template_sync_template'] : [],
        ];
        $file = $this->directory . '/scenario.json';
        file_put_contents($file, json_encode($scenario, JSON_THROW_ON_ERROR));
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/template-writer-native.php', 'host_templates.php', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), $this->workerIdentity(), ['KADUPUL_TEST_SCHEMA' => $this->schema]),
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame('', $error);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
