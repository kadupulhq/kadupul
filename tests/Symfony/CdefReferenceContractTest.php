<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CdefReferenceContract;

use Kadupul\Platform\Infrastructure\Legacy\CdefReferenceContract;

test('schema operations preserve the caller transaction and writes', function (): void {
    $database = new \PDO('sqlite::memory:');
    $database->exec('CREATE TABLE sentinel (id INTEGER PRIMARY KEY)');
    $database->beginTransaction();
    $database->exec('INSERT INTO sentinel VALUES (1)');
    foreach (['ready', 'install', 'preflight'] as $method) {
        expect(fn() => (new CdefReferenceContract($database, 1))->{$method}())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('caller transaction');
        }, message: 'Caller transaction was accepted by ' . $method);
        expect($database->inTransaction())->toBeTrue()
            ->and((int) $database->query('SELECT COUNT(*) FROM sentinel')->fetchColumn())->toBe(1);
    }
    $database->commit();
    expect((int) $database->query('SELECT COUNT(*) FROM sentinel')->fetchColumn())->toBe(1);
});

test('primary role must be explicit and typed before any schema access', function (): void {
    $database = new \PDO('sqlite::memory:');
    foreach ([null, false, true, '1', 0, 2, 1.0] as $role) {
        expect(fn() => (new CdefReferenceContract($database, $role))->install())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('explicitly configured primary collector');
        }, message: 'Unestablished primary role accepted.');
        expect($database->inTransaction())->toBeFalse()
            ->and((int) $database->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn())->toBe(0);
    }
});

test('unsupported native driver fails without changing error mode', function (): void {
    $database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    expect(fn() => (new CdefReferenceContract($database, 1))->install())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('native MySQL or MariaDB');
    }, message: 'SQLite schema installation accepted.');
    expect($database->getAttribute(\PDO::ATTR_ERRMODE))->toBe(\PDO::ERRMODE_SILENT)
        ->and($database->inTransaction())->toBeFalse();
});
