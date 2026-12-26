<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalGraphTemplateAssignmentCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateAssignmentCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, host_template_id INTEGER)',
        'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE host_graph (host_id INTEGER, graph_template_id INTEGER)',
        "INSERT INTO host VALUES (1, 'sw1', 'Access switch', 1), (2, 'rt1', 'Core router', 2)",
        "INSERT INTO graph_templates VALUES (3, 'Traffic'), (4, 'Errors')",
        'INSERT INTO host_graph VALUES (2, 4)',
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalGraphTemplateAssignmentCatalog($this->db, $this->db);
});

test('a device and a template are found by id', function (): void {
    $device = $this->catalog->findDevice(OperatorDatabase::Local, '2');
    $template = $this->catalog->findGraphTemplate(OperatorDatabase::Local, '4');

    expect([$device?->id, $device?->hostname, $device?->hostTemplateId, $device?->description])->toBe([2, 'rt1', 2, 'Core router'])
        ->and([$template?->id, $template?->name])->toBe([4, 'Errors'])
        ->and($this->catalog->findDevice(OperatorDatabase::Local, '9'))->toBeNull()
        ->and($this->catalog->findGraphTemplate(OperatorDatabase::Local, '9'))->toBeNull();
});

test('an association is per device and template', function (): void {
    expect($this->catalog->isAssociated(OperatorDatabase::Local, 2, 4))->toBeTrue()
        ->and($this->catalog->isAssociated(OperatorDatabase::Local, 1, 4))->toBeFalse()
        ->and($this->catalog->isAssociated(OperatorDatabase::Local, 2, 3))->toBeFalse();
});

test('the lists are in id order', function (): void {
    expect(array_map(static fn($device): int => $device->id, $this->catalog->devices(OperatorDatabase::Local)))->toBe([1, 2])
        ->and(array_map(static fn($template): array => [$template->id, $template->name], $this->catalog->graphTemplates(OperatorDatabase::Local)))->toBe([[3, 'Traffic'], [4, 'Errors']]);
});

test('the main connection is used for main', function (): void {
    $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $other->executeStatement('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');
    $other->executeStatement("INSERT INTO graph_templates VALUES (7, 'Main only')");
    $catalog = new DbalGraphTemplateAssignmentCatalog($this->db, $other);

    expect($catalog->findGraphTemplate(OperatorDatabase::Main, '7')?->id)->toBe(7)
        ->and($catalog->findGraphTemplate(OperatorDatabase::Local, '7'))->toBeNull();
});
