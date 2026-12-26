<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\DbalUserPreferenceStore;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Infrastructure\Persistence\DbalUserPreferenceStore;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
    $this->store = new DbalUserPreferenceStore($this->database);
});

test('reads writes updates and removes user preference', function (): void {
    expect($this->store->get(7, 'selected_theme'))->toBeNull();

    $this->store->set(7, 'selected_theme', 'dark');
    expect($this->store->get(7, 'selected_theme'))->toBe('dark');

    $this->store->set(7, 'selected_theme', 'modern');
    expect($this->store->get(7, 'selected_theme'))->toBe('modern');

    $this->store->remove(7, 'selected_theme');
    expect($this->store->get(7, 'selected_theme'))->toBeNull();
});

test('rejects out of range user id', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->store->set(-1, 'selected_theme', 'modern');
});
