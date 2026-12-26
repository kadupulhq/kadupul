<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CdefReferenceNative;

use Kadupul\Platform\Infrastructure\Legacy\CdefReferenceContract;
use Kadupul\Platform\Infrastructure\Legacy\CdefReferenceReadiness;

// Real native API coverage; each case owns and removes a distinct schema.

beforeEach(function (): void {
    $this->database = null;
    $this->schema = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native CDEF contract verification.');
    }
    $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $schema = 'kadupul_cdef_unit_' . bin2hex(random_bytes(8));
    $this->database->exec("CREATE DATABASE `$schema`");
    $this->schema = $schema;
    $this->database->exec("USE `$schema`");
    foreach ([
        'cdef' => 'id MEDIUMINT UNSIGNED PRIMARY KEY',
        'cdef_items' => 'id INT UNSIGNED PRIMARY KEY, cdef_id MEDIUMINT UNSIGNED NOT NULL, type TINYINT UNSIGNED NOT NULL, value VARCHAR(150) NOT NULL, INDEX owner (cdef_id)',
        'graph_templates_item' => 'id INT UNSIGNED PRIMARY KEY, cdef_id MEDIUMINT UNSIGNED NOT NULL DEFAULT 0, INDEX reference_id (cdef_id)',
        'aggregate_graph_templates_item' => 'id INT UNSIGNED PRIMARY KEY, cdef_id MEDIUMINT UNSIGNED NULL',
        'aggregate_graphs_graph_item' => 'id INT UNSIGNED PRIMARY KEY, cdef_id MEDIUMINT UNSIGNED NULL',
    ] as $table => $columns) {
        $this->database->exec("CREATE TABLE `$table` ($columns) ENGINE=InnoDB");
    }
    $this->database->exec('INSERT INTO cdef VALUES(7),(8)');
});

afterEach(function (): void {
    if ($this->database !== null && $this->schema !== null) {
        if ($this->database->inTransaction()) {
            $this->database->rollBack();
        }
        $this->database->exec("DROP DATABASE `{$this->schema}`");
    }
});

test('install and idempotent recovery verify actual native metadata and data', function (): void {
    $contract = new CdefReferenceContract($this->database, 1);
    expect($contract->ready())->toBeFalse();
    $contract->install();
    expect($contract->ready())->toBeTrue()
        ->and((new CdefReferenceReadiness($this->database, 1))->ready())->toBeTrue()
        ->and((int) $this->database->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn())->toBe(10);
    $this->database->exec('DROP TRIGGER kadupul_cdef_cdef_items_insert');
    expect($contract->ready())->toBeFalse()
        ->and((new CdefReferenceReadiness($this->database, 1))->ready())->toBeFalse();
    $contract->install();
    expect($contract->ready())->toBeTrue()
        ->and((new CdefReferenceReadiness($this->database, 1))->ready())->toBeTrue()
        ->and(array_map('intval', $this->database->query('SELECT id FROM cdef ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)))->toBe([7, 8]);
});

test('actual unsafe data refuses installation without repairing it', function (): void {
    $this->database->exec('INSERT INTO aggregate_graphs_graph_item VALUES(1,16777215)');
    expect(fn() => (new CdefReferenceContract($this->database, 1))->install())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('references are unsafe');
    }, message: 'Unsafe native references accepted.');
    expect((int) $this->database->query('SELECT cdef_id FROM aggregate_graphs_graph_item WHERE id=1')->fetchColumn())->toBe(16777215)
        ->and((int) $this->database->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn())->toBe(0);
});

test('actual temporary shadow refuses installer and runtime despite persistent guards', function (): void {
    $contract = new CdefReferenceContract($this->database, 1);
    $contract->install();
    $this->database->exec('CREATE TEMPORARY TABLE cdef (id MEDIUMINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    expect((new CdefReferenceReadiness($this->database, 1))->ready())->toBeFalse();
    expect(fn() => $contract->install())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('persistent InnoDB tables');
    }, message: 'Temporary native shadow accepted.');
    $this->database->exec('DROP TEMPORARY TABLE cdef');
    expect($contract->ready())->toBeTrue();
});
