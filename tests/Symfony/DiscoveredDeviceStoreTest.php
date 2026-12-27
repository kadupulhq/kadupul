<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveredDeviceStore;

use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationAdministrationCatalog;
use Kadupul\Automation\Infrastructure\Persistence\DbalDiscoveredDeviceStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\LegacyConfiguration;

// automation_devices as automation_devices.php changed and exported it.

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    // The cacti.sql columns the store reads, with their defaults.
    foreach ([
        "CREATE TABLE automation_devices (id INTEGER PRIMARY KEY AUTOINCREMENT, network_id INT NOT NULL DEFAULT 0, hostname TEXT NOT NULL DEFAULT '',
                ip TEXT NOT NULL DEFAULT '', snmp_version INT NOT NULL DEFAULT 1, snmp_port INT NOT NULL DEFAULT 161, sysName TEXT NOT NULL DEFAULT '',
                sysLocation TEXT NOT NULL DEFAULT '', sysContact TEXT NOT NULL DEFAULT '', sysDescr TEXT NOT NULL DEFAULT '', sysUptime INT NOT NULL DEFAULT 0,
                os TEXT NOT NULL DEFAULT '', snmp INT NOT NULL DEFAULT 0, up INT NOT NULL DEFAULT 0, time INT NOT NULL DEFAULT 0)",
        "CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '')",
        "INSERT INTO automation_networks VALUES (3, 'Edge'), (4, 'Core'), (5, 'Empty')",
        "INSERT INTO automation_devices (id, network_id, hostname, ip, sysName, sysLocation, sysContact, sysDescr, sysUptime, os, snmp, up, time) VALUES
                (7, 3, 'edge-gw', '10.0.0.10', 'edge:seven', 'Hall 7', 'noc', '=cmd|calc', 9000000, 'Linux', 1, 1, 100),
                (8, 3, '', '10.0.0.9', '', '', '', '', 0, '', 0, 0, 100),
                (9, 4, 'core 100%', '10.0.1.1', 'core_1', '', '', 'Core switch', 0, 'IOS', 1, 0, 100)",
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new AutomationTemplateAccessDenied(false);
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalDiscoveredDeviceStore($this->database, $access, $audit, $configuration);
});

test('find returns only existing rows with a label and a revision', function (): void {
    $found = $this->store->findDevices([9, 8, 7, 12]);
    expect(array_keys($found))->toBe([7, 8, 9])
        ->and(array_map(static fn($device): string => $device->label(), array_values($found)))->toBe(['edge-gw (10.0.0.10)', 'unknown (10.0.0.9)', 'core 100% (10.0.1.1)'])
        ->and($found[7]->revision)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($this->store->findDevices([]))->toBe([]);
    // Only Networks with results are offered, in name order.
    expect($this->store->networks())->toBe([4 => 'Core', 3 => 'Edge']);
});

test('delete removes only the selection after rechecking access and revisions', function (): void {
    $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7, 8]));
    $this->store->deleteDevices(42, [7, 8], $revisions);
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_devices')))->toBe([9])
        ->and($this->checkedInTransaction)->toBe([true])
        ->and([$this->audit[0]->action, $this->audit[0]->decision, $this->audit[0]->outcome])->toBe(['automation.discovered_device.delete', 'allowed', 'succeeded']);
});

test('a delete that the database does not confirm is rolled back', function (): void {
    $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7]));
    // A trigger that swallows the delete leaves the row in place, as a lost write would.
    $this->database->executeStatement('CREATE TRIGGER keep_row BEFORE DELETE ON automation_devices BEGIN SELECT RAISE(IGNORE); END');
    expect(fn() => $this->store->deleteDevices(42, [7], $revisions))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Discovered Device deletion was not confirmed.');
    }, message: 'An unconfirmed delete was reported as done.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'))->toBe(3);
});

test('delete refuses a changed missing or revoked selection without writing', function (): void {
    $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7, 9]));
    $this->database->executeStatement("UPDATE automation_devices SET up = 0 WHERE id = 7");
    foreach ([
        'changed' => [[7, 9], $revisions, \InvalidArgumentException::class],
        'missing' => [[9, 12], [9 => $revisions[9], 12 => $revisions[9]], \InvalidArgumentException::class],
    ] as $case => [$ids, $selection, $class]) {
        expect(fn() => $this->store->deleteDevices(42, $ids, $selection))->toThrow(function (\Throwable $error) use (&$class, &$case): void {
            expect($error)->toBeInstanceOf($class, $case);
        }, message: $case . ' was deleted');
    }
    $this->revoked = true;
    $current = array_map(static fn($device): string => $device->revision, $this->store->findDevices([8]));
    $this->expectException(AutomationTemplateAccessDenied::class);
    try {
        $this->store->deleteDevices(42, [8], $current);
    } finally {
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'))->toBe(3)
            ->and($this->audit[array_key_last($this->audit)]->decision)->toBe('denied');
    }
});

test('purge deletes one networks results or all of them', function (): void {
    $this->store->purge(42, 3);
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_devices')))->toBe([9])
        ->and([$this->audit[0]->action, $this->audit[0]->targetType, $this->audit[0]->outcome])->toBe(['automation.discovered_device.purge', 'automation_device', 'succeeded']);
    $this->store->purge(42, null);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'))->toBe(0);
    $this->expectException(\InvalidArgumentException::class);
    $this->store->purge(42, 0);
});

test('purge is refused without access', function (): void {
    $this->revoked = true;
    expect(fn() => $this->store->purge(42, null))->toThrow(AutomationTemplateAccessDenied::class, message: 'a revoked account purged');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'))->toBe(3)
        ->and($this->audit[0]->decision)->toBe('denied');
});

test('export searches the legacy columns literally in address order', function (): void {
    $all = iterator_to_array($this->store->export(''), false);
    expect(array_column($all, 'ip'))->toBe(['10.0.0.10', '10.0.0.9', '10.0.1.1'])
        ->and($all[0])->toBe(['hostname' => 'edge-gw', 'ip' => '10.0.0.10', 'sysName' => 'edge:seven', 'sysLocation' => 'Hall 7', 'sysContact' => 'noc',
            'sysDescr' => '=cmd|calc', 'os' => 'Linux', 'sysUptime' => 9000000, 'snmp' => true, 'up' => true])
        ->and(array_column(iterator_to_array($this->store->export('Hall'), false), 'ip'))->toBe(['10.0.0.10']);
    expect(array_column(iterator_to_array($this->store->export('', 'Linux'), false), 'ip'))->toBe(['10.0.0.10'])
        ->and(iterator_to_array($this->store->export('edge', 'IOS'), false))->toBe([])
        ->and(iterator_to_array($this->store->export('', 'Lin%'), false))->toBe([]);
    // % and _ are searched as text, not as LIKE wildcards.
    expect(array_column(iterator_to_array($this->store->export('100%'), false), 'ip'))->toBe(['10.0.1.1'])
        ->and(array_column(iterator_to_array($this->store->export('core_'), false), 'ip'))->toBe(['10.0.1.1'])
        ->and(iterator_to_array($this->store->export('ore_1x'), false))->toBe([])
        ->and(iterator_to_array($this->store->export('!'), false))->toBe([]);
});

test('discovered devices match the stored OS before display formatting and pagination', function (): void {
    $screen = ListScreen::DiscoveredDevices;
    $this->database->executeStatement('DELETE FROM automation_devices');
    foreach (['Linux', 'Router:OS', 'Router OS', 'Router:OS', ''] as $i => $os) {
        $this->database->insert('automation_devices', ['id' => $i + 1, 'ip' => '192.0.2.' . ($i + 1), 'os' => $os, 'hostname' => $i === 3 ? 'branch' : 'edge']);
    }
    $catalog = new DbalAutomationAdministrationCatalog($this->database);
    $devices = static fn(array $query): array => array_map('intval', array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'id'));
    expect($devices(['os' => 'Router:OS']))->toBe([2, 4])
        ->and($devices(['filter' => 'edge', 'os' => 'Router:OS']))->toBe([2])
        ->and($devices(['os' => 'Router:OS', 'rows' => '1', 'page' => '2']))->toBe([4])
        ->and($devices(['os' => 'Router%']))->toBe([])
        ->and($devices(['os' => '-1']))->toBe([1, 2, 3, 4, 5]);
    $choices = $catalog->choices($screen, ListFilters::fromQuery($screen, []));
    expect($choices['os'])->toHaveCount(3)->toHaveKey('Router:OS')->toHaveKey('Router OS');
});
