<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalDataSourceCreationCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataSourceCreationCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT)',
        'CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT)',
        "INSERT INTO host VALUES (1, 'sw1'), (2, 'rt1')",
        "INSERT INTO data_template VALUES (3, 'Traffic'), (4, 'Load')",
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalDataSourceCreationCatalog($this->db, $this->db);
});

test('a device and a template are found by id', function (): void {
    $device = $this->catalog->findDevice(OperatorDatabase::Local, '2');
    $template = $this->catalog->findDataTemplate(OperatorDatabase::Local, '4');

    expect([$device?->id, $device?->name])->toBe([2, 'rt1'])
        ->and([$template?->id, $template?->name])->toBe([4, 'Load'])
        ->and($this->catalog->findDevice(OperatorDatabase::Local, '9'))->toBeNull()
        ->and($this->catalog->findDataTemplate(OperatorDatabase::Local, '9'))->toBeNull();
});

test('a device is not a template', function (): void {
    expect($this->catalog->findDevice(OperatorDatabase::Local, '3'))->toBeNull()
        ->and($this->catalog->findDataTemplate(OperatorDatabase::Local, '1'))->toBeNull();
});

test('the main connection is used for main', function (): void {
    $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $other->executeStatement('CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT)');
    $other->executeStatement("INSERT INTO data_template VALUES (7, 'Main only')");
    $catalog = new DbalDataSourceCreationCatalog($this->db, $other);

    expect($catalog->findDataTemplate(OperatorDatabase::Main, '7')?->id)->toBe(7)
        ->and($catalog->findDataTemplate(OperatorDatabase::Local, '7'))->toBeNull();
});

test('an id is bound not concatenated', function (): void {
    expect($this->catalog->findDevice(OperatorDatabase::Local, "1 OR 1=1"))->toBeNull()
        ->and($this->catalog->findDataTemplate(OperatorDatabase::Local, "3' OR '1'='1"))->toBeNull();
});
