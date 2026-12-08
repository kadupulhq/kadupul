<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Infrastructure\Persistence\DbalDiscoveredDeviceStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;

/** automation_devices as automation_devices.php changed and exported it. */
final class DiscoveredDeviceStoreTest extends TestCase
{
    private Connection $database;
    private DbalDiscoveredDeviceStore $store;
    private bool $revoked = false;
    /** @var list<bool> */
    private array $checkedInTransaction = [];
    /** @var list<AuditEvent> */
    private array $audit = [];

    protected function setUp(): void
    {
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
    }

    public function testFindReturnsOnlyExistingRowsWithALabelAndARevision(): void
    {
        $found = $this->store->findDevices([9, 8, 7, 12]);
        self::assertSame([7, 8, 9], array_keys($found));
        self::assertSame(['edge-gw (10.0.0.10)', 'unknown (10.0.0.9)', 'core 100% (10.0.1.1)'], array_map(static fn($device): string => $device->label(), array_values($found)));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $found[7]->revision);
        self::assertSame([], $this->store->findDevices([]));
        // Only Networks with results are offered, in name order.
        self::assertSame([4 => 'Core', 3 => 'Edge'], $this->store->networks());
    }

    public function testDeleteRemovesOnlyTheSelectionAfterRecheckingAccessAndRevisions(): void
    {
        $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7, 8]));
        $this->store->deleteDevices(42, [7, 8], $revisions);
        self::assertSame([9], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_devices')));
        self::assertSame([true], $this->checkedInTransaction);
        self::assertSame(['automation.discovered_device.delete', 'allowed', 'succeeded'], [$this->audit[0]->action, $this->audit[0]->decision, $this->audit[0]->outcome]);
    }

    public function testADeleteThatTheDatabaseDoesNotConfirmIsRolledBack(): void
    {
        $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7]));
        // A trigger that swallows the delete leaves the row in place, as a lost write would.
        $this->database->executeStatement('CREATE TRIGGER keep_row BEFORE DELETE ON automation_devices BEGIN SELECT RAISE(IGNORE); END');
        try {
            $this->store->deleteDevices(42, [7], $revisions);
            self::fail('An unconfirmed delete was reported as done.');
        } catch (\RuntimeException $error) {
            self::assertSame('Discovered Device deletion was not confirmed.', $error->getMessage());
        }
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'));
    }

    public function testDeleteRefusesAChangedMissingOrRevokedSelectionWithoutWriting(): void
    {
        $revisions = array_map(static fn($device): string => $device->revision, $this->store->findDevices([7, 9]));
        $this->database->executeStatement("UPDATE automation_devices SET up = 0 WHERE id = 7");
        foreach ([
            'changed' => [[7, 9], $revisions, \InvalidArgumentException::class],
            'missing' => [[9, 12], [9 => $revisions[9], 12 => $revisions[9]], \InvalidArgumentException::class],
        ] as $case => [$ids, $selection, $class]) {
            try {
                $this->store->deleteDevices(42, $ids, $selection);
                self::fail($case . ' was deleted');
            } catch (\Throwable $error) {
                self::assertInstanceOf($class, $error, $case);
            }
        }
        $this->revoked = true;
        $current = array_map(static fn($device): string => $device->revision, $this->store->findDevices([8]));
        $this->expectException(AutomationTemplateAccessDenied::class);
        try {
            $this->store->deleteDevices(42, [8], $current);
        } finally {
            self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'));
            self::assertSame('denied', $this->audit[array_key_last($this->audit)]->decision);
        }
    }

    public function testPurgeDeletesOneNetworksResultsOrAllOfThem(): void
    {
        $this->store->purge(42, 3);
        self::assertSame([9], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_devices')));
        self::assertSame(['automation.discovered_device.purge', 'automation_device', 'succeeded'], [$this->audit[0]->action, $this->audit[0]->targetType, $this->audit[0]->outcome]);
        $this->store->purge(42, null);
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'));
        $this->expectException(\InvalidArgumentException::class);
        $this->store->purge(42, 0);
    }

    public function testPurgeIsRefusedWithoutAccess(): void
    {
        $this->revoked = true;
        try {
            $this->store->purge(42, null);
            self::fail('a revoked account purged');
        } catch (AutomationTemplateAccessDenied) {
        }
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_devices'));
        self::assertSame('denied', $this->audit[0]->decision);
    }

    public function testExportSearchesTheLegacyColumnsLiterallyInAddressOrder(): void
    {
        $all = iterator_to_array($this->store->export(''), false);
        self::assertSame(['10.0.0.10', '10.0.0.9', '10.0.1.1'], array_column($all, 'ip'));
        self::assertSame(['hostname' => 'edge-gw', 'ip' => '10.0.0.10', 'sysName' => 'edge:seven', 'sysLocation' => 'Hall 7', 'sysContact' => 'noc',
            'sysDescr' => '=cmd|calc', 'os' => 'Linux', 'sysUptime' => 9000000, 'snmp' => true, 'up' => true], $all[0]);
        self::assertSame(['10.0.0.10'], array_column(iterator_to_array($this->store->export('Hall'), false), 'ip'));
        // % and _ are searched as text, not as LIKE wildcards.
        self::assertSame(['10.0.1.1'], array_column(iterator_to_array($this->store->export('100%'), false), 'ip'));
        self::assertSame(['10.0.1.1'], array_column(iterator_to_array($this->store->export('core_'), false), 'ip'));
        self::assertSame([], iterator_to_array($this->store->export('ore_1x'), false));
        self::assertSame([], iterator_to_array($this->store->export('!'), false));
    }
}
