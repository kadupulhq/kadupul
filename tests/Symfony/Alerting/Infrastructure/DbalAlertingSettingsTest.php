<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Infrastructure\DbalAlertingSettings;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\AlertingConfiguration;
use Kadupul\Alerting\Infrastructure\Dbal\DbalAlertingSettings;
use Kadupul\Alerting\Infrastructure\Dbal\DbalInactiveWarningRecord;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value VARCHAR(4096) NOT NULL)');
});

function set(string $name, string $value): void
{
    test()->database->executeStatement('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
}

test('the inactive warning time is stored and an unreadable one is no record', function (): void {
    $record = new DbalInactiveWarningRecord($this->database);
    expect($record->lastWarnedAt())->toBeNull();

    $record->warnedAt(1_800_000_000);
    expect($record->lastWarnedAt())->toBe(1_800_000_000);
    $record->warnedAt(1_800_003_600);
    expect($record->lastWarnedAt())->toBe(1_800_003_600)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(1);

    foreach (['', ' 1', '1.5', '-1', '01', 'never'] as $value) {
        set(DbalInactiveWarningRecord::SETTING, $value);
        expect($record->lastWarnedAt())->toBeNull(var_export($value, true));
    }
});

test('missing settings are off with the defaults', function (): void {
    // An upgraded installation has no rows: alerting stays off (ADR 0011 decision 10).
    expect((new DbalAlertingSettings($this->database))->current())->toEqual(new AlertingConfiguration(false, AlertingConfiguration::DEFAULT_BATCH_SIZE, AlertingConfiguration::DEFAULT_BUDGET_SECONDS));
});

test('only on enables', function (): void {
    foreach (['' => false, 'off' => false, 'ON' => false, ' on' => false, 'on' => true] as $value => $enabled) {
        set('alerting_enable', (string) $value);
        expect((new DbalAlertingSettings($this->database))->current()->enabled)->toBe($enabled, var_export($value, true));
    }
});

test('stored batch size and budget are used', function (): void {
    set('alerting_enable', 'on');
    set('alerting_batch_size', '250');
    set('alerting_time_budget', '60');

    expect((new DbalAlertingSettings($this->database))->current())->toEqual(new AlertingConfiguration(true, 250, 60.0));
});

dataset('malformed', function (): iterable {
    foreach (['alerting_batch_size', 'alerting_time_budget'] as $name) {
        foreach (['', '0', '-1', '1.5', '1e3', ' 100', '100 ', '0100', 'abc', '99999999999999999999'] as $value) {
            yield $name . ' ' . var_export($value, true) => [$name, $value];
        }
    }
    yield 'batch above its cap' => ['alerting_batch_size', '10001'];
    yield 'budget above its cap' => ['alerting_time_budget', '3601'];
});

test('a malformed or out of range value falls back to its default', function (string $name, string $value): void {
    set($name, $value);

    $current = (new DbalAlertingSettings($this->database))->current();

    expect($current->batchSize)->toBe(AlertingConfiguration::DEFAULT_BATCH_SIZE)
        ->and($current->budgetSeconds)->toBe(AlertingConfiguration::DEFAULT_BUDGET_SECONDS);
})->with('malformed');

test('an unreadable settings table is an error', function (): void {
    $this->database->executeStatement('DROP TABLE settings');

    $this->expectException(\Doctrine\DBAL\Exception::class);
    (new DbalAlertingSettings($this->database))->current();
});

test('the shipped settings match the defaults', function (): void {
    // include/global_settings.php needs the legacy bootstrap to load, so its
    // alerting fields are read as source; the adapter is the runtime truth.
    $source = file_get_contents(dirname(__DIR__, 4) . '/include/global_settings.php');
    expect($source)->toBeString();
    foreach (['alerting_enable' => "''", 'alerting_batch_size' => "'" . AlertingConfiguration::DEFAULT_BATCH_SIZE . "'", 'alerting_time_budget' => "'" . (int) AlertingConfiguration::DEFAULT_BUDGET_SECONDS . "'"] as $name => $default) {
        expect(preg_match("/'" . $name . "' => array\\((.*?)\\n        \\),/s", $source, $field))->toBe(1, $name)
            ->and(preg_match("/'default' => " . preg_quote($default, '/') . ",?\\n/", $field[1] . "\n"))->toBe(1, $name . ' default');
    }
});
