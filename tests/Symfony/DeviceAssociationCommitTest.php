<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceAssociationCommit;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceAssociationWriter;
use PDO;

test('primary commit precedes remote and failures cannot publish success', function (): void {
    foreach (['success', 'primary-false', 'primary-throw', 'remote-false', 'remote-throw'] as $failure) {
        $events = [];
        $primary = $this->createMock(PDO::class);
        $remote = $this->createMock(PDO::class);
        foreach (['primary' => $primary, 'remote' => $remote] as $name => $db) {
            $db->method('inTransaction')->willReturn(true);
            $db->method('commit')->willReturnCallback(static function () use (&$events, $name, $failure): bool {
                $events[] = $name;
                if ($failure === $name . '-throw') {
                    throw new \RuntimeException('driver failure');
                }
                return $failure !== $name . '-false';
            });
        }
        $error = null;
        try {
            (new DeviceAssociationWriter())->commit($primary, $remote);
        } catch (\RuntimeException $caught) {
            $error = $caught;
        }
        expect($events)->toBe(str_starts_with($failure, 'primary') ? ['primary'] : ['primary', 'remote'])
            ->and($error !== null)->toBe($failure !== 'success');
    }
});

test('lost transaction state rejects commit on both connections', function (): void {
    foreach (['primary', 'remote'] as $missing) {
        $primary = $this->createMock(PDO::class);
        $remote = $this->createMock(PDO::class);
        foreach (['primary' => $primary, 'remote' => $remote] as $name => $db) {
            $db->method('inTransaction')->willReturn($name !== $missing);
            $db->expects($this->never())->method('commit');
        }
        expect(fn() => (new DeviceAssociationWriter())->commit($primary, $remote))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('Association transaction unavailable');
        }, message: 'Lost transaction state was accepted');
    }
});

test('local success commits the actual caller transaction', function (): void {
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE host_graph (host_id INTEGER,graph_template_id INTEGER)');
    $db->beginTransaction();
    $db->exec('INSERT INTO host_graph VALUES (7,9)');
    (new DeviceAssociationWriter())->commit($db, null);
    expect($db->inTransaction())->toBeFalse()
        ->and((int) $db->query('SELECT COUNT(*) FROM host_graph')->fetchColumn())->toBe(1);
});
