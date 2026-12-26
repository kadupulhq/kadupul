<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceOptionsWriter;

use Kadupul\Inventory\Domain\DeviceOptionsChange;
use Kadupul\Inventory\Domain\DeviceState;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceOptionsWriter;

function connection(): \PDO
{
    $connection = new \PDO('sqlite::memory:');
    $connection->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER, deleted TEXT, location TEXT, snmp_timeout INTEGER)");
    $connection->exec("INSERT INTO host VALUES (7, 1, '', 'Original', 500)");
    return $connection;
}

test('apply and verify read actual stored values', function (): void {
    $connection = connection();
    $writer = new DeviceOptionsWriter();
    $device = new DeviceState(7, 'Device', 'device.invalid', true, 0, 1, 0);
    $change = new DeviceOptionsChange(['location' => 'Rack 東京', 'snmp_timeout' => '750']);
    $writer->apply($connection, $device, $change);
    $writer->verify($connection, $device, $change);
    expect($connection->query('SELECT location, snmp_timeout FROM host')->fetch(\PDO::FETCH_ASSOC))->toBe(['location' => 'Rack 東京', 'snmp_timeout' => 750]);
});

dataset('unavailable rows', function (): array {
    return [["UPDATE host SET poller_id=2"], ["UPDATE host SET deleted='on'"], ["DELETE FROM host"]];
});

test('apply rejects missing selected copy', function (string $mutation): void {
    $connection = connection();
    $connection->exec($mutation);
    $this->expectExceptionMessage('Device options could not be saved.');
    (new DeviceOptionsWriter())->apply($connection, new DeviceState(7, 'Device', 'device.invalid', true, 0, 1, 0), new DeviceOptionsChange(['location' => 'Rack']));
})->with('unavailable rows');

test('verify rejects missing selected copy', function (string $mutation): void {
    $connection = connection();
    $connection->exec($mutation);
    $this->expectExceptionMessage('Device options could not be confirmed.');
    (new DeviceOptionsWriter())->verify($connection, new DeviceState(7, 'Device', 'device.invalid', true, 0, 1, 0), new DeviceOptionsChange(['location' => 'Original']));
})->with('unavailable rows');

test('trigger rewrite is detected and caller can rollback', function (): void {
    $connection = connection();
    $connection->exec("CREATE TRIGGER rewrite_location AFTER UPDATE ON host BEGIN UPDATE host SET location='Rewritten' WHERE id=NEW.id; END");
    $writer = new DeviceOptionsWriter();
    $device = new DeviceState(7, 'Device', 'device.invalid', true, 0, 1, 0);
    $change = new DeviceOptionsChange(['location' => 'Rack']);
    $connection->beginTransaction();
    $writer->apply($connection, $device, $change);
    expect($connection->query('SELECT location FROM host')->fetchColumn())->toBe('Rewritten');
    expect(fn() => $writer->verify($connection, $device, $change))->toThrow(function (\RuntimeException $error) use (&$connection): void {
        expect($error->getMessage())->toBe('Device options could not be confirmed.')
            ->and($connection->inTransaction())->toBeTrue();
    }, message: 'Rewritten value was reported as confirmed');
    $connection->rollBack();
    expect($connection->query('SELECT location FROM host')->fetchColumn())->toBe('Original');
});

test('a read that did not run confirms nothing', function (): void {
    $statement = $this->createMock(\PDOStatement::class);
    $statement->method('execute')->willReturn(false);
    $statement->expects($this->never())->method('fetch');
    $connection = $this->createMock(\PDO::class);
    $connection->method('prepare')->willReturn($statement);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Device options could not be confirmed.');
    (new DeviceOptionsWriter())->verify($connection, new DeviceState(7, 'Device', 'device.invalid', true, 0, 1, 0), new DeviceOptionsChange(['location' => 'Rack']));
});
