<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalReportPluginDetails;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ReportPluginDetailsNativeTest extends TestCase
{
    private const array TABLES = ['reports', 'reports_items', 'plugin_config', 'plugin_hooks', 'plugin_realms', 'plugin_db_changes'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalReportPluginDetails $details;
    private int $queries = 0;
    private ?\Closure $beforeQuery = null;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for native management contracts.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'management_test_' . bin2hex(random_bytes(8));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->admin->exec('USE `' . $this->schema . '`');
        $this->admin->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertIsString($schema);
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', $schema, $match), $table);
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
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        if ($this->admin !== null && $this->schema !== '') {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
    }

    private function seed(): void
    {
        foreach ([4 => 42, 5 => 84] as $id => $owner) {
            $this->database->insert('reports', ['id' => $id, 'user_id' => $owner, 'name' => $id === 4 ? '0' : 'foreign-report', 'from_name' => '', 'from_email' => 'private-canary', 'email' => 'private-canary', 'bcc' => 'private-canary', 'subject' => '<subject>', 'graph_height' => 120, 'graph_width' => 480, 'graph_columns' => 3, 'intrvl' => 11, '`count`' => 2, '`offset`' => 600, 'mailtime' => '18446744073709551614']);
            $this->database->insert('reports_items', ['id' => $id + 3, 'report_id' => $id, 'item_text' => $id === 4 ? '<b>stored text</b>' : 'foreign-item', 'sequence' => 1, 'host_id' => -1, 'site_id' => -1, 'tree_id' => 9, 'branch_id' => 10, 'local_graph_id' => 12, 'graph_name_regexp' => '<expression>']);
            $directory = $id === 4 ? 'example' : 'other';
            $this->database->insert('plugin_config', ['id' => $id, 'name' => '0', 'directory' => $directory, 'webpage' => 'javascript:alert(1)']);
            $this->database->insert('plugin_hooks', ['id' => $id + 3, 'name' => $directory, 'hook' => $id === 4 ? 'config_arrays' : 'foreign-hook', 'file' => 'not-a-real-file.php', '`function`' => 'untrusted_callback']);
            $this->database->insert('plugin_realms', ['id' => $id + 3, 'plugin' => $directory, 'display' => $id === 4 ? 'Stored realm' : 'foreign-realm', 'file' => 'a.php,b.php']);
            $this->database->insert('plugin_db_changes', ['id' => $id + 3, 'plugin' => $directory, '`table`' => $id === 4 ? 'stored_table' : 'foreign-table', '`column`' => 'stored_column', 'method' => 'add']);
        }
    }

    public function testEveryProjectionAndSortReadsTheShippedSchemaWithTwoQueries(): void
    {
        $this->seed();
        self::assertCount(10, ReportPluginView::cases());
        foreach (ReportPluginView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                    self::assertStringNotContainsString('foreign-', json_encode($page->records));
                }
            }
        }
        self::assertSame('18446744073709551614', (string) $this->read(ReportPluginView::MySchedule)->records[0]['mailtime']);
        self::assertSame(-1, (int) $this->read(ReportPluginView::MyItems)->records[0]['device_id']);
        self::assertSame('<b>stored text</b>', $this->read(ReportPluginView::MyItems)->records[0]['name']);
        $settings = $this->read(ReportPluginView::MySettings)->records[0];
        self::assertSame([120, 480, 3, 42], array_map('intval', [$settings['height'], $settings['width'], $settings['graph_columns'], $settings['owner_id']]));
        self::assertSame('<subject>', $settings['subject']);
        $schedule = $this->read(ReportPluginView::MySchedule)->records[0];
        self::assertSame([11, 2, 600], array_map('intval', [$schedule['interval_id'], $schedule['repeat_count'], $schedule['offset_seconds']]));
        $item = $this->read(ReportPluginView::MyItems)->records[0];
        self::assertSame([9, 10, 12], array_map('intval', [$item['tree_id'], $item['branch_id'], $item['graph_id']]));
        $change = $this->read(ReportPluginView::PluginChanges)->records[0];
        self::assertSame(['stored_table', 'stored_column', 'add'], [$change['name'], $change['column_name'], $change['method']]);
        self::assertSame('a.php,b.php', $this->read(ReportPluginView::PluginRealms)->records[0]['file']);
        self::assertSame('javascript:alert(1)', $this->read(ReportPluginView::PluginSettings)->records[0]['webpage']);

    }

    public function testPersonalOwnershipIsAppliedToEveryParentAndChildRead(): void
    {
        $this->seed();
        foreach ([ReportPluginView::MySettings, ReportPluginView::MySchedule, ReportPluginView::MyItems] as $view) {
            $this->queries = 0;
            try {
                $this->read($view, [], 5);
                self::fail('Another account report was exposed');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        self::assertSame('foreign-report', $this->read(ReportPluginView::AdminSettings, [], 5)->parentName);
        self::assertSame('foreign-item', $this->read(ReportPluginView::AdminItems, [], 5)->records[0]['name']);
        self::assertSame('foreign-report', $this->read(ReportPluginView::MySchedule, [], 5, 84)->parentName);
    }

    public function testOwnershipTransferBetweenQueriesCannotExposePersonalReportDetails(): void
    {
        $this->seed();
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
            self::assertSame([], $this->read($view)->records);
            self::assertTrue($changed, 'Ownership transfer must reach the real child query');
        }
    }

    public function testPluginDirectoryIdentityIsNotAnIntegerIdOrTruncatedPrefix(): void
    {
        $this->seed();
        $long = 'sixteen-char-key--long-plugin';
        $this->database->executeStatement('UPDATE plugin_config SET directory = ? WHERE id = 4', [$long]);
        $this->database->insert('plugin_hooks', ['name' => $long, 'hook' => 'long-directory']);
        $this->database->insert('plugin_db_changes', ['plugin' => substr($long, 0, 16), '`table`' => 'prefix-canary', '`column`' => 'x']);
        self::assertSame('long-directory', $this->read(ReportPluginView::PluginHooks)->records[0]['name']);
        self::assertSame([], $this->read(ReportPluginView::PluginChanges)->records);
        self::assertSame([], $this->read(ReportPluginView::PluginRealms)->records);
    }

    public function testMaximumPagesRemainBoundedAndCallbacksAreOnlyStoredText(): void
    {
        $this->seed();
        foreach (range(20, 144) as $id) {
            $this->database->insert('reports_items', ['id' => $id, 'report_id' => 4, 'item_text' => 'same-name']);
        }
        $this->queries = 0;
        self::assertCount(101, $this->read(ReportPluginView::MyItems, ['rows' => '100'])->records);
        self::assertSame(2, $this->queries);
        $first = $this->read(ReportPluginView::MyItems, ['rows' => '10'])->records;
        $next = $this->read(ReportPluginView::MyItems, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($next, 0, 10), 'id')));
        self::assertSame([], $this->read(ReportPluginView::MyItems, ['page' => '99999'])->records);
        self::assertSame([], $this->read(ReportPluginView::MyItems, ['filter' => 'unmatched'])->records);
        $file = tempnam(sys_get_temp_dir(), 'plugin-read-test-');
        self::assertIsString($file);
        $marker = $file . '.executed';
        try {
            self::assertNotFalse(file_put_contents($file, '<?php file_put_contents(' . var_export($marker, true) . ', "executed");'));
            $this->database->executeStatement('UPDATE plugin_hooks SET file = ? WHERE id = 7', [$file]);
            $row = $this->read(ReportPluginView::PluginHooks)->records[0];
            self::assertSame($file, $row['file']);
            self::assertFileDoesNotExist($marker);
        } finally {
            unlink($file);
            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    public function testMissingAndUnavailableStorageRemainDistinct(): void
    {
        foreach (ReportPluginView::cases() as $view) {
            $this->queries = 0;
            try {
                $this->read($view);
                self::fail('Missing owner accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->seed();
        $this->database->executeStatement('DELETE FROM reports_items');
        self::assertSame([], $this->read(ReportPluginView::MyItems)->records);
        $this->database->executeStatement('DROP TABLE reports_items');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(ReportPluginView::MyItems);
    }

    private function read(ReportPluginView $view, array $query = [], int $id = 4, int $viewer = 42): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id, $viewer);
    }
}
