<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Collection\DbalCollectorCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Collection\Application\UseCase\ListCollectors;
use Kadupul\Collection\Domain\CollectorId;
use Kadupul\Collection\Domain\CollectorStatus;
use Kadupul\Collection\Infrastructure\Persistence\DbalCollectorCatalog;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement(
        "CREATE TABLE poller (
                id INTEGER PRIMARY KEY,
                disabled TEXT DEFAULT '',
                name TEXT,
                status INTEGER NOT NULL DEFAULT 0,
                hostname TEXT NOT NULL DEFAULT '',
                processes INTEGER DEFAULT 1,
                threads INTEGER DEFAULT 1,
                sync_interval INTEGER DEFAULT 7200,
                last_update TEXT NOT NULL DEFAULT '0000-00-00 00:00:00'
            )",
    );
    $this->database->executeStatement(
        "INSERT INTO poller (id, disabled, name, status, hostname, processes, threads, sync_interval, last_update) VALUES
                (1, '', 'Main Poller', 2, 'poller01.example', 2, 8, 7200, '2026-11-26 10:00:00'),
                (2, 'on', 'Standby Poller', 4, 'poller02.example', 1, 4, 3600, '2026-11-25 10:00:00')",
    );

    $this->catalog = new DbalCollectorCatalog($this->database);
});

test('reads collectors ordered by id', function (): void {
    $collectors = $this->catalog->findAll();
    expect($collectors)->toHaveCount(2)
        ->and($collectors[0]->id->isPrimary())->toBeTrue()
        ->and($collectors[0]->name)->toBe('Main Poller')
        ->and($collectors[0]->status)->toBe(CollectorStatus::Idle)
        ->and($collectors[0]->disabled)->toBeFalse();

    expect($collectors[1]->id->toInt())->toBe(2)
        ->and($collectors[1]->disabled)->toBeTrue()
        ->and($collectors[1]->status)->toBe(CollectorStatus::Disabled);
});

test('find by id and list use case', function (): void {
    $found = $this->catalog->findById(CollectorId::fromInt(2));
    expect($found)->not->toBeNull()
        ->and($found->name)->toBe('Standby Poller')
        ->and($this->catalog->findById(CollectorId::fromInt(99)))->toBeNull();

    $useCase = new ListCollectors($this->catalog);
    expect($useCase->findEnabled())->toHaveCount(1)
        ->and($useCase->findById(1)?->statusLabel)->toBe('idle');
});
