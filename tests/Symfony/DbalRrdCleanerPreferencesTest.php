<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Infrastructure\Persistence\DbalRrdCleanerPreferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The RRD Cleaner filters an account keeps in settings_user, as rrdcleaner.php kept them in its session. */
final class DbalRrdCleanerPreferencesTest extends TestCase
{
    private Connection $database;

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
    }

    public function testSavedFiltersAreTheAccountsOwn(): void
    {
        $preferences = new DbalRrdCleanerPreferences($this->database);
        self::assertNull($preferences->load(7), 'an account that saved nothing restores nothing');
        $preferences->save(7, ['filter' => 'disk', 'age' => '604800']);
        $preferences->save(8, ['filter' => 'other']);
        $preferences->save(7, ['filter' => 'router', 'rows' => '50']);

        self::assertSame(['filter' => 'router', 'rows' => '50'], $preferences->load(7));
        self::assertSame(['filter' => 'other'], $preferences->load(8));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableValues(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['{"filter":'];
        yield 'nested too deep' => [str_repeat('[', 9) . str_repeat(']', 9)];
        yield 'not an object' => ['"disk"'];
        yield 'unknown key' => ['{"filter":"disk","drp_action":"1"}'];
        yield 'non-string value' => ['{"filter":["disk"]}'];
    }

    #[DataProvider('unusableValues')]
    public function testAStoredValueThatIsNotAFilterSetIsIgnored(string $value): void
    {
        $this->database->insert('settings_user', ['user_id' => 7, 'name' => 'rrdcleaner_filters', 'value' => $value]);

        self::assertNull((new DbalRrdCleanerPreferences($this->database))->load(7));
    }

    /** @return iterable<string, array{int, array<array-key, mixed>}> */
    public static function refusedSaves(): iterable
    {
        yield 'no account' => [0, ['filter' => 'disk']];
        yield 'unknown key' => [7, ['filter' => 'disk', 'action' => 'remall']];
        yield 'non-string value' => [7, ['rows' => 50]];
    }

    /** @param array<array-key, mixed> $filters */
    #[DataProvider('refusedSaves')]
    public function testOnlyAnAccountsKnownFiltersAreSaved(int $actorId, array $filters): void
    {
        try {
            (new DbalRrdCleanerPreferences($this->database))->save($actorId, $filters);
            self::fail('The filters were saved.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Invalid RRD Cleaner filters.', $error->getMessage());
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'));
    }
}
