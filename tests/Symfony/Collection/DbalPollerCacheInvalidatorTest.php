<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Collection\DbalPollerCacheInvalidator;

use Doctrine\DBAL\DriverManager;
use Kadupul\Collection\Application\UseCase\InvalidatePollerCache;
use Kadupul\Collection\Infrastructure\Persistence\DbalPollerCacheInvalidator;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement(
        "CREATE TABLE poller (id INTEGER PRIMARY KEY, requires_sync TEXT DEFAULT '')",
    );
    $this->database->executeStatement(
        'CREATE TABLE poller_item (local_data_id INTEGER NOT NULL, poller_id INTEGER NOT NULL, host_id INTEGER NOT NULL, rrd_name TEXT NOT NULL)',
    );
    $this->database->executeStatement("INSERT INTO poller VALUES (1, ''), (2, '')");
    $this->database->executeStatement(
        "INSERT INTO poller_item VALUES
                (100, 1, 10, 'traffic_in'),
                (101, 2, 10, 'traffic_out'),
                (102, 2, 20, 'cpu')",
    );

    $this->invalidator = new InvalidatePollerCache(new DbalPollerCacheInvalidator($this->database));
});

test('invalidates scoped device and flags remote poller sync', function (): void {
    $this->invalidator->invalidateDevice(10, 2);

    $remaining = $this->database->fetchFirstColumn('SELECT local_data_id FROM poller_item ORDER BY local_data_id');
    expect(array_map('intval', $remaining))->toBe([100, 102])
        ->and($this->database->fetchOne('SELECT requires_sync FROM poller WHERE id = 1'))->toBe('')
        ->and($this->database->fetchOne('SELECT requires_sync FROM poller WHERE id = 2'))->toBe('on');
});

test('invalidates data source across all collectors', function (): void {
    $this->invalidator->invalidateDataSource(100);

    $remaining = $this->database->fetchFirstColumn('SELECT local_data_id FROM poller_item ORDER BY local_data_id');
    expect(array_map('intval', $remaining))->toBe([101, 102]);
});

test('invalidate collector marks sync flag', function (): void {
    $this->invalidator->invalidateCollector(1);
    expect($this->database->fetchOne('SELECT requires_sync FROM poller WHERE id = 1'))->toBe('on');
});
