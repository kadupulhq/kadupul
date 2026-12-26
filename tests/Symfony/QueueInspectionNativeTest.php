<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\QueueInspectionNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\QueueInspectionView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalQueueInspection;

const TABLES = ['poller', 'host', 'data_template', 'data_local', 'poller_item', 'poller_output', 'poller_output_rejected', 'poller_output_boost'];

beforeEach(function (): void {
    $this->admin = null;
    $this->schema = '';
    $this->queries = 0;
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
    foreach ([4, 5] as $id) {
        test()->database->insert('poller', ['id' => $id, 'name' => '0', 'dbpass' => 'private-canary']);
        test()->database->insert('host', ['id' => $id, 'poller_id' => $id, 'description' => '<device-' . $id . '>', 'snmp_community' => 'private-canary']);
        test()->database->insert('data_template', ['id' => $id, 'name' => '0']);
        test()->database->insert('data_local', ['id' => $id + 3, 'host_id' => $id, 'data_template_id' => $id]);
        foreach (['a', 'b'] as $field) {
            test()->database->insert('poller_item', ['local_data_id' => $id + 3, 'rrd_name' => $field,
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
                test()->database->insert($table, $row);
            }
        }
    }
}

test('every projection sort and query budget against the shipped schema', function (): void {
    seed();
    $before = [];
    foreach (TABLES as $table) {
        $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
    }
    expect(QueueInspectionView::cases())->toHaveCount(10);
    foreach (QueueInspectionView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::TemplateCache], true) ? 2 : 1)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary');
            }
        }
    }
    foreach ($before as $table => $rows) {
        expect($this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'))->toBe($rows, $table);
    }
    $cache = read(QueueInspectionView::CollectorCache)->records;
    expect(array_column($cache, 'id'))->toBe(['7:a', '7:b'])
        ->and(array_values(array_map('intval', array_intersect_key($cache[0], array_flip(['source_id', 'device_id', 'collector_id', 'action_id', 'present', 'step', 'next_step'])))))->toBe([7, 4, 4, 2, 0, 60, -1]);
    $schedule = read(QueueInspectionView::CollectorSchedule)->records[0];
    expect($schedule['id'])->toBe('60:-1')
        ->and(array_map('intval', [$schedule['record_count'], $schedule['source_count']]))->toBe([2, 1]);
    foreach ([QueueInspectionView::CollectorPending, QueueInspectionView::TemplatePending, QueueInspectionView::CollectorBoost, QueueInspectionView::TemplateBoost, QueueInspectionView::CollectorRejected, QueueInspectionView::TemplateRejected] as $view) {
        $row = read($view)->records[0];
        expect(array_map('intval', [$row['id'], $row['record_count'], $row['field_count']]))->toBe([7, 3, 2])
            ->and($row['first_sample'])->toBe('2026-01-01 00:00:01')
            ->and($row['last_sample'])->toBe('2026-01-01 00:00:03');
    }
    $rejection = read(QueueInspectionView::TemplateRejected)->records[0];
    expect($rejection['first_rejected'])->toBe('2026-02-01 00:00:00')
        ->and($rejection['last_rejected'])->toBe('2026-02-02 00:00:00');
});

test('current collector attribution does not rewrite recorded cache ownership', function (): void {
    seed();
    $this->database->executeStatement('UPDATE host SET poller_id = 5 WHERE id = 4');
    expect(read(QueueInspectionView::CollectorCache)->records)->toHaveCount(2);
    foreach ([QueueInspectionView::CollectorPending, QueueInspectionView::CollectorRejected, QueueInspectionView::CollectorBoost] as $view) {
        expect(read($view)->records)->toBe([])
            ->and(read($view, [], 5)->records)->toHaveCount(2);
    }
    $row = read(QueueInspectionView::TemplatePending)->records[0];
    expect((int) $row['collector_id'])->toBe(5)
        ->and((int) read(QueueInspectionView::TemplateCache)->records[0]['collector_id'])->toBe(4);
});

test('non device and missing device samples remain in their template scope', function (): void {
    seed();
    foreach ([9 => 0, 10 => 99] as $local => $host) {
        $this->database->insert('data_local', ['id' => $local, 'host_id' => $host, 'data_template_id' => 4]);
        foreach (['poller_output', 'poller_output_rejected', 'poller_output_boost'] as $table) {
            $this->database->insert($table, ['local_data_id' => $local, 'rrd_name' => 'a', 'time' => '2026-01-01 00:00:00', 'output' => 'private-canary']);
        }
    }
    foreach ([QueueInspectionView::TemplatePending, QueueInspectionView::TemplateRejected, QueueInspectionView::TemplateBoost] as $view) {
        $rows = read($view)->records;
        expect($rows)->toHaveCount(3);
        foreach ($rows as $row) {
            if ((int) $row['id'] !== 7) {
                expect($row['collector_id'])->toBeNull()
                    ->and($row['name'])->toBeNull();
            }
        }
    }
    expect(read(QueueInspectionView::CollectorPending)->records)->toHaveCount(1);
});

test('unattributable queue rows are excluded but recorded collector cache survives', function (): void {
    seed();
    $this->database->executeStatement('DELETE FROM data_local WHERE id = 7');
    foreach (QueueInspectionView::cases() as $view) {
        if (in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::CollectorSchedule], true)) {
            expect(read($view)->records)->not->toBeEmpty();
        } else {
            expect(read($view)->records)->toBe([], $view->value);
        }
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM poller_output WHERE local_data_id = 7'))->toBe(3);
});

test('stable composite pagination and maximum page size', function (): void {
    seed();
    foreach (range(100, 224) as $id) {
        $this->database->insert('poller_item', ['local_data_id' => $id, 'rrd_name' => 'same-field', 'host_id' => 4, 'poller_id' => 4, 'rrd_step' => 60, 'rrd_next_step' => -1]);
    }
    expect(read(QueueInspectionView::CollectorCache, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(QueueInspectionView::CollectorCache, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(27);
    $first = read(QueueInspectionView::CollectorCache, ['rows' => '10'])->records;
    $second = read(QueueInspectionView::CollectorCache, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')))->toBe([]);
    $schedule = read(QueueInspectionView::CollectorSchedule)->records[0];
    expect(array_map('intval', [$schedule['record_count'], $schedule['source_count']]))->toBe([127, 126]);
});

test('missing parents empty pages and unavailable storage remain distinct', function (): void {
    seed();
    foreach (QueueInspectionView::cases() as $view) {
        expect(read($view, ['page' => '99999'])->records)->toBe([]);
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing parent accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    $this->database->executeStatement('DROP TABLE poller_output');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(QueueInspectionView::CollectorPending);
});

function read(QueueInspectionView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
