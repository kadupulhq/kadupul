<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportPluginDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalReportPluginDetails;

const TABLES = ['reports', 'reports_items', 'plugin_config', 'plugin_hooks', 'plugin_realms', 'plugin_db_changes'];

beforeEach(function (): void {
    $this->admin = null;
    $this->schema = '';
    $this->queries = 0;
    $this->beforeQuery = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for native management contracts.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'management_test_' . bin2hex(random_bytes(8));
    $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
    $this->admin->exec('USE `' . $this->schema . '`');
    $this->admin->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($schema)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', $schema, $match))->toBe(1, $table);
        $this->admin->exec($match[0]);
    }
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, 6), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $configuration = new \Doctrine\DBAL\Configuration();
    $logger = new class (function (string $sql): void {
        $this->queries++;
        if ($this->beforeQuery !== null) {
            ($this->beforeQuery)($sql);
        }
    }) extends \Psr\Log\AbstractLogger {
        public function __construct(private readonly \Closure $record) {}
        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if ($level === 'debug') {
                ($this->record)((string) ($context['sql'] ?? ''));
            }
        }
    };
    $configuration->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
    $this->database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306), 'dbname' => $this->schema, 'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'], $configuration);
    $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $this->details = new DbalReportPluginDetails($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->admin !== null && $this->schema !== '') {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

function seed(): void
{
    foreach ([4 => 42, 5 => 84] as $id => $owner) {
        test()->database->insert('reports', ['id' => $id, 'user_id' => $owner, 'name' => $id === 4 ? '0' : 'foreign-report', 'from_name' => '', 'from_email' => 'private-canary', 'email' => 'private-canary', 'bcc' => 'private-canary', 'subject' => '<subject>', 'graph_height' => 120, 'graph_width' => 480, 'graph_columns' => 3, 'intrvl' => 11, '`count`' => 2, '`offset`' => 600, 'mailtime' => '18446744073709551614']);
        test()->database->insert('reports_items', ['id' => $id + 3, 'report_id' => $id, 'item_text' => $id === 4 ? '<b>stored text</b>' : 'foreign-item', 'sequence' => 1, 'host_id' => -1, 'site_id' => -1, 'tree_id' => 9, 'branch_id' => 10, 'local_graph_id' => 12, 'graph_name_regexp' => '<expression>']);
        $directory = $id === 4 ? 'example' : 'other';
        test()->database->insert('plugin_config', ['id' => $id, 'name' => '0', 'directory' => $directory, 'webpage' => 'javascript:alert(1)']);
        test()->database->insert('plugin_hooks', ['id' => $id + 3, 'name' => $directory, 'hook' => $id === 4 ? 'config_arrays' : 'foreign-hook', 'file' => 'not-a-real-file.php', '`function`' => 'untrusted_callback']);
        test()->database->insert('plugin_realms', ['id' => $id + 3, 'plugin' => $directory, 'display' => $id === 4 ? 'Stored realm' : 'foreign-realm', 'file' => 'a.php,b.php']);
        test()->database->insert('plugin_db_changes', ['id' => $id + 3, 'plugin' => $directory, '`table`' => $id === 4 ? 'stored_table' : 'foreign-table', '`column`' => 'stored_column', 'method' => 'add']);
    }
}

test('every projection and sort reads the shipped schema with two queries', function (): void {
    seed();
    expect(ReportPluginView::cases())->toHaveCount(10);
    foreach (ReportPluginView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary')
                    ->and(json_encode($page->records))->not->toContain('foreign-');
            }
        }
    }
    expect((string) read(ReportPluginView::MySchedule)->records[0]['mailtime'])->toBe('18446744073709551614')
        ->and((int) read(ReportPluginView::MyItems)->records[0]['device_id'])->toBe(-1)
        ->and(read(ReportPluginView::MyItems)->records[0]['name'])->toBe('<b>stored text</b>');
    $settings = read(ReportPluginView::MySettings)->records[0];
    expect(array_map('intval', [$settings['height'], $settings['width'], $settings['graph_columns'], $settings['owner_id']]))->toBe([120, 480, 3, 42])
        ->and($settings['subject'])->toBe('<subject>');
    $schedule = read(ReportPluginView::MySchedule)->records[0];
    expect(array_map('intval', [$schedule['interval_id'], $schedule['repeat_count'], $schedule['offset_seconds']]))->toBe([11, 2, 600]);
    $item = read(ReportPluginView::MyItems)->records[0];
    expect(array_map('intval', [$item['tree_id'], $item['branch_id'], $item['graph_id']]))->toBe([9, 10, 12]);
    $change = read(ReportPluginView::PluginChanges)->records[0];
    expect([$change['name'], $change['column_name'], $change['method']])->toBe(['stored_table', 'stored_column', 'add'])
        ->and(read(ReportPluginView::PluginRealms)->records[0]['file'])->toBe('a.php,b.php')
        ->and(read(ReportPluginView::PluginSettings)->records[0]['webpage'])->toBe('javascript:alert(1)');
});

test('personal ownership is applied to every parent and child read', function (): void {
    seed();
    foreach ([ReportPluginView::MySettings, ReportPluginView::MySchedule, ReportPluginView::MyItems] as $view) {
        $this->queries = 0;
        try {
            read($view, [], 5);
            $this->fail('Another account report was exposed');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    expect(read(ReportPluginView::AdminSettings, [], 5)->parentName)->toBe('foreign-report')
        ->and(read(ReportPluginView::AdminItems, [], 5)->records[0]['name'])->toBe('foreign-item')
        ->and(read(ReportPluginView::MySchedule, [], 5, 84)->parentName)->toBe('foreign-report');
});

test('ownership transfer between queries cannot expose personal report details', function (): void {
    seed();
    foreach ([ReportPluginView::MySettings, ReportPluginView::MySchedule, ReportPluginView::MyItems] as $view) {
        $this->admin->exec('UPDATE reports SET user_id = 42 WHERE id = 4');
        $changed = false;
        $this->beforeQuery = function (string $sql) use (&$changed): void {
            if (str_contains($sql, 'report.id = ?')) {
                $this->beforeQuery = null;
                $this->admin->exec('UPDATE reports SET user_id = 84 WHERE id = 4');
                $changed = true;
            }
        };
        expect(read($view)->records)->toBe([])
            ->and($changed)->toBeTrue('Ownership transfer must reach the real child query');
    }
});

test('plugin directory identity is not an integer id or truncated prefix', function (): void {
    seed();
    $long = 'sixteen-char-key--long-plugin';
    $this->database->executeStatement('UPDATE plugin_config SET directory = ? WHERE id = 4', [$long]);
    $this->database->insert('plugin_hooks', ['name' => $long, 'hook' => 'long-directory']);
    $this->database->insert('plugin_db_changes', ['plugin' => substr($long, 0, 16), '`table`' => 'prefix-canary', '`column`' => 'x']);
    expect(read(ReportPluginView::PluginHooks)->records[0]['name'])->toBe('long-directory')
        ->and(read(ReportPluginView::PluginChanges)->records)->toBe([])
        ->and(read(ReportPluginView::PluginRealms)->records)->toBe([]);
});

test('maximum pages remain bounded and callbacks are only stored text', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('reports_items', ['id' => $id, 'report_id' => 4, 'item_text' => 'same-name']);
    }
    $this->queries = 0;
    expect(read(ReportPluginView::MyItems, ['rows' => '100'])->records)->toHaveCount(101)
        ->and($this->queries)->toBe(2);
    $first = read(ReportPluginView::MyItems, ['rows' => '10'])->records;
    $next = read(ReportPluginView::MyItems, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($next, 0, 10), 'id')))->toBe([])
        ->and(read(ReportPluginView::MyItems, ['page' => '99999'])->records)->toBe([])
        ->and(read(ReportPluginView::MyItems, ['filter' => 'unmatched'])->records)->toBe([]);
    $file = tempnam(sys_get_temp_dir(), 'plugin-read-test-');
    expect($file)->toBeString();
    $marker = $file . '.executed';
    try {
        expect(file_put_contents($file, '<?php file_put_contents(' . var_export($marker, true) . ', "executed");'))->not->toBeFalse();
        $this->database->executeStatement('UPDATE plugin_hooks SET file = ? WHERE id = 7', [$file]);
        $row = read(ReportPluginView::PluginHooks)->records[0];
        expect($row['file'])->toBe($file)
            ->and($marker)->not->toBeFile();
    } finally {
        unlink($file);
        if (is_file($marker)) {
            unlink($marker);
        }
    }
});

test('missing and unavailable storage remain distinct', function (): void {
    foreach (ReportPluginView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view);
            $this->fail('Missing owner accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    seed();
    $this->database->executeStatement('DELETE FROM reports_items');
    expect(read(ReportPluginView::MyItems)->records)->toBe([]);
    $this->database->executeStatement('DROP TABLE reports_items');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(ReportPluginView::MyItems);
});

function read(ReportPluginView $view, array $query = [], int $id = 4, int $viewer = 42): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id, $viewer);
}
