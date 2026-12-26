<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\DbalSettingsWriter;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Infrastructure\Persistence\DbalSettingsWriter;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $this->writer = new DbalSettingsWriter($this->database);
});

test('inserts updates and deletes setting', function (): void {
    $this->writer->write('poller_interval', 300);
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'poller_interval'"))->toBe('300');

    $this->writer->write('poller_interval', 60);
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'poller_interval'"))->toBe('60');

    $this->writer->delete('poller_interval');
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'poller_interval'"))->toBeFalse();
});

test('rejects empty setting name', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->writer->write('', 'value');
});
