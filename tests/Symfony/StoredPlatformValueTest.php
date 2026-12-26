<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\StoredPlatformValue;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalConfigurationSettings;
use Kadupul\Platform\Infrastructure\Persistence\DbalRrdCheckPreferences;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
});

test('a setting with no value reads as empty text', function (): void {
    $this->database->executeStatement('CREATE TABLE settings (name TEXT, value TEXT)');
    $this->database->executeStatement("INSERT INTO settings VALUES ('set', '7'), ('unset', NULL), ('other', 'x')");

    expect((new DbalConfigurationSettings($this->database))->values(['set', 'unset', 'absent']))->toBe(['set' => '7', 'unset' => '']);
});

dataset('unusable filters', function (): array {
    return [
        'a filter the page does not have' => ['{"return_url":"x"}'],
        'a value that is not text' => ['{"rows":10}'],
        'a list' => ['["10"]'],
    ];
});

test('stored rrd check filters of the wrong shape are ignored', function (string $stored): void {
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $this->database->executeStatement("INSERT INTO settings_user VALUES (9, 'rrdcheck_filters', ?)", [$stored]);
    $access = $this->createMock(RrdCheckAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'operator'));

    expect((new DbalRrdCheckPreferences($access, $this->database, $this->createMock(LegacyConfiguration::class)))->load())->toBeNull();
})->with('unusable filters');
