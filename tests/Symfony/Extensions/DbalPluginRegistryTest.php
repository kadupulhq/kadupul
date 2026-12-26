<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\DbalPluginRegistry;

use Doctrine\DBAL\DriverManager;
use Kadupul\Extensions\Application\UseCase\ListPlugins;
use Kadupul\Extensions\Domain\PluginSlug;
use Kadupul\Extensions\Domain\PluginStatus;
use Kadupul\Extensions\Infrastructure\Persistence\DbalPluginRegistry;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement(
        "CREATE TABLE plugin_config (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                directory TEXT NOT NULL DEFAULT '',
                name TEXT NOT NULL DEFAULT '',
                status INTEGER NOT NULL DEFAULT 0,
                author TEXT NOT NULL DEFAULT '',
                webpage TEXT NOT NULL DEFAULT '',
                version TEXT NOT NULL DEFAULT ''
            )",
    );
    $this->database->executeStatement(
        "INSERT INTO plugin_config (id, directory, name, status, author, webpage, version) VALUES
                (1, 'thold', 'Thresholds', 1, 'Kadupul', 'https://example.org/thold', '1.8.2'),
                (2, 'monitor', 'Device Monitor', 4, 'Kadupul', 'javascript:alert(1)', '2.7'),
                (3, '../bad', 'Unsafe Row', 1, 'Bad', '', '1.0')",
    );

    $this->registry = new DbalPluginRegistry($this->database);
});

test('reads valid plugin rows and sanitizes unsafe webpage', function (): void {
    $plugins = $this->registry->findAll();
    expect($plugins)->toHaveCount(2);

    expect($plugins[0]->metadata->slug->value())->toBe('monitor')
        ->and($plugins[0]->status)->toBe(PluginStatus::Disabled)
        ->and($plugins[0]->metadata->webpage)->toBeNull();

    expect($plugins[1]->metadata->slug->value())->toBe('thold')
        ->and($plugins[1]->status)->toBe(PluginStatus::Enabled)
        ->and($plugins[1]->metadata->webpage)->toBe('https://example.org/thold');
});

test('find by slug and use case integration', function (): void {
    $found = $this->registry->findBySlug(PluginSlug::fromString('thold'));
    expect($found)->not->toBeNull()
        ->and($found->metadata->name)->toBe('Thresholds')
        ->and($this->registry->findBySlug(PluginSlug::fromString('absent')))->toBeNull();

    $listPlugins = new ListPlugins($this->registry);
    expect($listPlugins->isEnabled('thold'))->toBeTrue()
        ->and($listPlugins->isEnabled('monitor'))->toBeFalse()
        ->and($listPlugins->list(true))->toHaveCount(1);
});
