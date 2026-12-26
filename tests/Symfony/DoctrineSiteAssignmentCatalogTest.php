<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DoctrineSiteAssignmentCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Inventory\Infrastructure\Persistence\DoctrineSiteAssignmentCatalog;

test('it returns assignable sites in display order', function (): void {
    $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $database->executeStatement('CREATE TABLE sites (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)');
    $database->executeStatement("INSERT INTO sites (id, name) VALUES (2, 'Zulu'), (0, 'Console'), (3, 'Alpha'), (1, 'Alpha')");

    expect((new DoctrineSiteAssignmentCatalog($database))->sites())->toBe([1 => 'Alpha', 3 => 'Alpha', 2 => 'Zulu']);
});
