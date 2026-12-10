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
use Kadupul\Navigation\Contract\QueueInspectionView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalQueueInspection;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use PHPUnit\Framework\TestCase;

final class QueueInspectionNativeTest extends TestCase
{
    private const array TABLES = ['poller', 'host', 'data_template', 'data_local', 'poller_item', 'poller_output', 'poller_output_rejected', 'poller_output_boost'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalQueueInspection $details;
    private int $queries = 0;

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
        $logger = new class (function (): void {
            $this->queries++;
        }) extends \Psr\Log\AbstractLogger {
            public function __construct(private readonly \Closure $record) {}
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'debug') {
                    ($this->record)();
                }
            }
        };
        $configuration->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
        $this->database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306), 'dbname' => $this->schema, 'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'], $configuration);
        $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $this->details = new DbalQueueInspection($this->database);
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
        foreach ([4, 5] as $id) {
            $this->database->insert('poller', ['id' => $id, 'name' => '0', 'dbpass' => 'private-canary']);
            $this->database->insert('host', ['id' => $id, 'poller_id' => $id, 'description' => '<device-' . $id . '>', 'snmp_community' => 'private-canary']);
            $this->database->insert('data_template', ['id' => $id, 'name' => '0']);
            $this->database->insert('data_local', ['id' => $id + 3, 'host_id' => $id, 'data_template_id' => $id]);
            foreach (['a', 'b'] as $field) {
                $this->database->insert('poller_item', ['local_data_id' => $id + 3, 'rrd_name' => $field,
                    'host_id' => $id, 'poller_id' => $id, 'action' => 2, 'present' => 0, 'rrd_step' => 60, 'rrd_next_step' => -1,
                    'arg1' => 'private-canary', 'rrd_path' => 'private-canary', 'snmp_password' => 'private-canary']);
            }
            foreach (['poller_output', 'poller_output_rejected', 'poller_output_boost'] as $table) {
                foreach ([1, 2, 3] as $time) {
                    $row = ['local_data_id' => $id + 3, 'rrd_name' => $time === 3 ? 'b' : 'a',
                        'time' => '2026-01-01 00:00:0' . $time, 'output' => 'private-canary'];
                    if ($table === 'poller_output_rejected') {
                        $row += ['rrd_path' => 'private-canary', 'reason' => 'private-canary',
                            'first_rejected' => '2026-02-01 00:00:00', 'last_rejected' => '2026-02-02 00:00:00'];
                    }
                    $this->database->insert($table, $row);
                }
            }
        }
    }

    public function testEveryProjectionSortAndQueryBudgetAgainstTheShippedSchema(): void
    {
        $this->seed();
        $before = [];
        foreach (self::TABLES as $table) {
            $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
        }
        self::assertCount(10, QueueInspectionView::cases());
        foreach (QueueInspectionView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::TemplateCache], true) ? 2 : 1, $page->records);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                }
            }
        }
        foreach ($before as $table => $rows) {
            self::assertSame($rows, $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'), $table);
        }
        $cache = $this->read(QueueInspectionView::CollectorCache)->records;
        self::assertSame(['7:a', '7:b'], array_column($cache, 'id'));
        self::assertSame([7, 4, 4, 2, 0, 60, -1], array_values(array_map('intval', array_intersect_key($cache[0], array_flip(['source_id', 'device_id', 'collector_id', 'action_id', 'present', 'step', 'next_step'])))));
        $schedule = $this->read(QueueInspectionView::CollectorSchedule)->records[0];
        self::assertSame('60:-1', $schedule['id']);
        self::assertSame([2, 1], array_map('intval', [$schedule['record_count'], $schedule['source_count']]));
        foreach ([QueueInspectionView::CollectorPending, QueueInspectionView::TemplatePending, QueueInspectionView::CollectorBoost, QueueInspectionView::TemplateBoost, QueueInspectionView::CollectorRejected, QueueInspectionView::TemplateRejected] as $view) {
            $row = $this->read($view)->records[0];
            self::assertSame([7, 3, 2], array_map('intval', [$row['id'], $row['record_count'], $row['field_count']]));
            self::assertSame('2026-01-01 00:00:01', $row['first_sample']);
            self::assertSame('2026-01-01 00:00:03', $row['last_sample']);
        }
        $rejection = $this->read(QueueInspectionView::TemplateRejected)->records[0];
        self::assertSame('2026-02-01 00:00:00', $rejection['first_rejected']);
        self::assertSame('2026-02-02 00:00:00', $rejection['last_rejected']);
    }

    public function testCurrentCollectorAttributionDoesNotRewriteRecordedCacheOwnership(): void
    {
        $this->seed();
        $this->database->executeStatement('UPDATE host SET poller_id = 5 WHERE id = 4');
        self::assertCount(2, $this->read(QueueInspectionView::CollectorCache)->records);
        foreach ([QueueInspectionView::CollectorPending, QueueInspectionView::CollectorRejected, QueueInspectionView::CollectorBoost] as $view) {
            self::assertSame([], $this->read($view)->records);
            self::assertCount(2, $this->read($view, [], 5)->records);
        }
        $row = $this->read(QueueInspectionView::TemplatePending)->records[0];
        self::assertSame(5, (int) $row['collector_id']);
        self::assertSame(4, (int) $this->read(QueueInspectionView::TemplateCache)->records[0]['collector_id']);
    }

    public function testNonDeviceAndMissingDeviceSamplesRemainInTheirTemplateScope(): void
    {
        $this->seed();
        foreach ([9 => 0, 10 => 99] as $local => $host) {
            $this->database->insert('data_local', ['id' => $local, 'host_id' => $host, 'data_template_id' => 4]);
            foreach (['poller_output', 'poller_output_rejected', 'poller_output_boost'] as $table) {
                $this->database->insert($table, ['local_data_id' => $local, 'rrd_name' => 'a', 'time' => '2026-01-01 00:00:00', 'output' => 'private-canary']);
            }
        }
        foreach ([QueueInspectionView::TemplatePending, QueueInspectionView::TemplateRejected, QueueInspectionView::TemplateBoost] as $view) {
            $rows = $this->read($view)->records;
            self::assertCount(3, $rows);
            foreach ($rows as $row) {
                if ((int) $row['id'] !== 7) {
                    self::assertNull($row['collector_id']);
                    self::assertNull($row['name']);
                }
            }
        }
        self::assertCount(1, $this->read(QueueInspectionView::CollectorPending)->records);
    }

    public function testUnattributableQueueRowsAreExcludedButRecordedCollectorCacheSurvives(): void
    {
        $this->seed();
        $this->database->executeStatement('DELETE FROM data_local WHERE id = 7');
        foreach (QueueInspectionView::cases() as $view) {
            if (in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::CollectorSchedule], true)) {
                self::assertNotEmpty($this->read($view)->records);
            } else {
                self::assertSame([], $this->read($view)->records, $view->value);
            }
        }
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM poller_output WHERE local_data_id = 7'));
    }

    public function testStableCompositePaginationAndMaximumPageSize(): void
    {
        $this->seed();
        foreach (range(100, 224) as $id) {
            $this->database->insert('poller_item', ['local_data_id' => $id, 'rrd_name' => 'same-field', 'host_id' => 4, 'poller_id' => 4, 'rrd_step' => 60, 'rrd_next_step' => -1]);
        }
        self::assertCount(101, $this->read(QueueInspectionView::CollectorCache, ['rows' => '100'])->records);
        self::assertCount(27, $this->read(QueueInspectionView::CollectorCache, ['rows' => '100', 'page' => '2'])->records);
        $first = $this->read(QueueInspectionView::CollectorCache, ['rows' => '10'])->records;
        $second = $this->read(QueueInspectionView::CollectorCache, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')));
        $schedule = $this->read(QueueInspectionView::CollectorSchedule)->records[0];
        self::assertSame([127, 126], array_map('intval', [$schedule['record_count'], $schedule['source_count']]));
    }

    public function testMissingParentsEmptyPagesAndUnavailableStorageRemainDistinct(): void
    {
        $this->seed();
        foreach (QueueInspectionView::cases() as $view) {
            self::assertSame([], $this->read($view, ['page' => '99999'])->records);
            $this->queries = 0;
            try {
                $this->read($view, [], 99);
                self::fail('Missing parent accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->database->executeStatement('DROP TABLE poller_output');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(QueueInspectionView::CollectorPending);
    }

    private function read(QueueInspectionView $view, array $query = [], int $id = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
    }
}
