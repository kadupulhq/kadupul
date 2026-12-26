<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\LegacySettingsStorageFallback;

use Kadupul\Platform\Infrastructure\Legacy\LegacySettingsStorage;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// Arguments the column types cannot hold still go to the db_* helpers, whose
// false means the database refused the statement.

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    // Each case runs in its own process, so these stand-ins stay there.
    require_once __DIR__ . '/settings_storage_refusing_helpers.php';
    $GLOBALS['refused_statements'] = [];
});

test('a refused fallback is never reported as success', function (): void {
    isolated(function (): void {
        $storage = new LegacySettingsStorage();

        expect($storage->settingValues(['a', 7]))->toBe([])
            ->and($storage->userSettingRow(['name'], 1))->toBeFalse()
            ->and($storage->writeUserSetting(1, 'name', 1.5))->toBeFalse()
            ->and($storage->removeUserSetting('name', 1.5))->toBeFalse()
            ->and($GLOBALS['refused_statements'])->toBe([['a', 7], [['name'], 1], [1, 'name', 1.5], ['name', 1.5]]);
    });
});

test('stored values are read through the shared handle', function (): void {
    isolated(function (): void {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT); INSERT INTO settings VALUES ('a', '1'), ('b', '2')");
        $GLOBALS['database_hostname'] = 'host';
        $GLOBALS['database_port'] = '1';
        $GLOBALS['database_default'] = 'db';
        $GLOBALS['database_sessions'] = ['host:1:db' => $pdo];
        $storage = new LegacySettingsStorage();

        expect($storage->settingValues(['a', 'b', 'c']))->toBe(['a' => '1', 'b' => '2'])
            ->and($GLOBALS['affected_rows'][spl_object_id($pdo)])->toBe(2);

        // Inside a transaction the helpers fail without logging, and so does this.
        $pdo->exec('DROP TABLE settings');
        $pdo->beginTransaction();
        expect($storage->settingValues(['a']))->toBe([])
            ->and($GLOBALS['affected_rows'][spl_object_id($pdo)])->toBe(0);
    });
});
