<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\LegacySettingsStorage;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Arguments the column types cannot hold still go to the db_* helpers, whose
 * false means the database refused the statement.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LegacySettingsStorageFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        // Each case runs in its own process, so these stand-ins stay there.
        require_once __DIR__ . '/settings_storage_refusing_helpers.php';
        $GLOBALS['refused_statements'] = [];
    }

    public function testARefusedFallbackIsNeverReportedAsSuccess(): void
    {
        $storage = new LegacySettingsStorage();

        self::assertSame([], $storage->settingValues(['a', 7]));
        self::assertFalse($storage->userSettingRow(['name'], 1));
        self::assertFalse($storage->writeUserSetting(1, 'name', 1.5));
        self::assertFalse($storage->removeUserSetting('name', 1.5));
        self::assertSame([['a', 7], [['name'], 1], [1, 'name', 1.5], ['name', 1.5]], $GLOBALS['refused_statements']);
    }

    public function testStoredValuesAreReadThroughTheSharedHandle(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT); INSERT INTO settings VALUES ('a', '1'), ('b', '2')");
        $GLOBALS['database_hostname'] = 'host';
        $GLOBALS['database_port'] = '1';
        $GLOBALS['database_default'] = 'db';
        $GLOBALS['database_sessions'] = ['host:1:db' => $pdo];
        $storage = new LegacySettingsStorage();

        self::assertSame(['a' => '1', 'b' => '2'], $storage->settingValues(['a', 'b', 'c']));
        self::assertSame(2, $GLOBALS['affected_rows'][spl_object_id($pdo)]);

        // Inside a transaction the helpers fail without logging, and so does this.
        $pdo->exec('DROP TABLE settings');
        $pdo->beginTransaction();
        self::assertSame([], $storage->settingValues(['a']));
        self::assertSame(0, $GLOBALS['affected_rows'][spl_object_id($pdo)]);
    }
}
