<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalPollerCacheSettings;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Infrastructure\Persistence\DbalPollerCacheSettings;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

// The commands_processes read the --threads error quotes.

function database(?string $value, bool $row = true): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NULL)');
    $db->executeStatement("INSERT INTO settings VALUES ('commands_process', '9')");
    if ($row) {
        $db->executeStatement("INSERT INTO settings VALUES ('commands_processes', ?)", [$value]);
    }

    return $db;
}

test('the stored text is returned as typed', function (): void {
    foreach (['5', ' 7', '', 'x'] as $value) {
        expect((new DbalPollerCacheSettings(database($value), database('0')))->concurrentProcesses(OperatorDatabase::Local))->toBe($value);
    }
});

test('a missing row falls back to the settings default and a null one to the scripts five', function (): void {
    expect((new DbalPollerCacheSettings(database(null, false), database('0')))->concurrentProcesses(OperatorDatabase::Local))->toBe('1')
        ->and((new DbalPollerCacheSettings(database(null), database('0')))->concurrentProcesses(OperatorDatabase::Local))->toBe('5');
});

test('the main connection is used for main', function (): void {
    $settings = new DbalPollerCacheSettings(database('2'), database('6'));

    expect($settings->concurrentProcesses(OperatorDatabase::Main))->toBe('6')
        ->and($settings->concurrentProcesses(OperatorDatabase::Local))->toBe('2');
});
