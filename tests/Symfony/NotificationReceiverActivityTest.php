<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalNotificationReceiverActivity;
use Kadupul\Platform\Infrastructure\Persistence\DbalNotificationReceiverStore;
use PHPUnit\Framework\TestCase;

/** The managers.php list actions and its Notifications and Logs tabs against an SQLite copy of the tables. */
final class NotificationReceiverActivityTest extends TestCase
{
    private Connection $database;
    private DbalNotificationReceiverActivity $activity;
    private DbalNotificationReceiverStore $store;
    private bool $revoked = false;

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            "CREATE TABLE snmpagent_managers (id INTEGER PRIMARY KEY AUTOINCREMENT, hostname TEXT NOT NULL, description TEXT NOT NULL, disabled TEXT DEFAULT NULL,
                max_log_size INT NOT NULL DEFAULT 31, snmp_version INT NOT NULL DEFAULT 2, snmp_community TEXT NOT NULL DEFAULT '', snmp_username TEXT NOT NULL DEFAULT '',
                snmp_password TEXT NOT NULL DEFAULT '', snmp_auth_protocol TEXT NOT NULL DEFAULT '', snmp_priv_passphrase TEXT NOT NULL DEFAULT '', snmp_priv_protocol TEXT NOT NULL DEFAULT '',
                snmp_engine_id TEXT DEFAULT NULL, snmp_port INT NOT NULL DEFAULT 162, snmp_message_type INT NOT NULL DEFAULT 1, notes TEXT)",
            'CREATE TABLE snmpagent_managers_notifications (manager_id INT NOT NULL, notification TEXT NOT NULL, mib TEXT NOT NULL, PRIMARY KEY (manager_id, notification, mib))',
            'CREATE TABLE snmpagent_notifications_log (id INTEGER PRIMARY KEY AUTOINCREMENT, time INT NOT NULL, severity INT NOT NULL, manager_id INT NOT NULL, notification TEXT NOT NULL, mib TEXT NOT NULL, varbinds TEXT NOT NULL)',
            "CREATE TABLE snmpagent_cache (oid TEXT PRIMARY KEY, name TEXT NOT NULL, mib TEXT NOT NULL, type TEXT NOT NULL DEFAULT '', otype TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT '',
                \"max-access\" TEXT NOT NULL DEFAULT 'not-accessible', value TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '')",
            'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
            "INSERT INTO snmpagent_managers (id, hostname, description) VALUES (1, 'a.example.net', 'NOC'), (2, 'b.example.net', 'Backup')",
            "INSERT INTO snmpagent_cache (oid, name, mib, kind, description) VALUES ('1.3.6.1.4.1.1', 'linkDown', 'IF-MIB', 'Notification', 'Link down'),
                ('1.3.6.1.4.1.2', 'quoteTrap', 'X'' OR ''1''=''1', 'Notification', ''), ('1.3.6.1.4.1.3', 'ifIndex', 'IF-MIB', 'Object', ''),
                ('1.3.6.1.4.1.4', 'linkDown', 'OTHER-MIB', 'Object', 'Other MIB'), ('1.3.6.1.4.1.5', 'linkDown', 'OTHER-MIB2', 'Object', 'Other MIB 2')",
            "INSERT INTO snmpagent_managers_notifications VALUES (1, 'linkDown', 'IF-MIB'), (2, 'linkDown', 'IF-MIB')",
            "INSERT INTO snmpagent_notifications_log (time, severity, manager_id, notification, mib, varbinds) VALUES
                (100, 1, 1, 'linkDown', 'IF-MIB', 'low 100%'), (200, 4, 1, 'linkDown', 'IF-MIB', 'critical'), (300, 1, 2, 'linkDown', 'IF-MIB', 'other')",
        ] as $statement) {
            $this->database->executeStatement($statement);
        }
        $access = $this->createMock(NotificationReceiverAccess::class);
        $access->method('assertCurrent')->willReturnCallback(function (): void {
            if ($this->revoked) {
                throw new NotificationReceiverAccessDenied(false);
            }
        });
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $audit = $this->createMock(AuditTrail::class);
        $this->activity = new DbalNotificationReceiverActivity($this->database, $access, $audit, $configuration);
        $this->store = new DbalNotificationReceiverStore($this->database, $access, $audit, $configuration, 'test-revision-key');
    }

    public function testDeleteRemovesTheReceiversWithTheirChoicesAndLog(): void
    {
        $selected = $this->store->findSelection([1]);
        $this->store->apply(7, 'delete', [1], [1 => $selected[1]->revision]);
        self::assertSame([2], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM snmpagent_managers')));
        self::assertSame([2], array_map('intval', $this->database->fetchFirstColumn('SELECT manager_id FROM snmpagent_managers_notifications')));
        self::assertSame([2], array_map('intval', $this->database->fetchFirstColumn('SELECT manager_id FROM snmpagent_notifications_log')));
    }

    public function testDisableAndEnableStoreTheLegacyFlagAndAChangedReceiverIsRefused(): void
    {
        $selected = $this->store->findSelection([1, 2]);
        $this->store->apply(7, 'disable', [1, 2], [1 => $selected[1]->revision, 2 => $selected[2]->revision]);
        self::assertSame(['on', 'on'], $this->database->fetchFirstColumn('SELECT disabled FROM snmpagent_managers ORDER BY id'));
        try {
            $this->store->apply(7, 'enable', [1], [1 => $selected[1]->revision]);
            self::fail('A stale revision was applied.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        $this->revoked = true;
        $this->expectException(NotificationReceiverAccessDenied::class);
        $this->store->apply(7, 'enable', [1], [1 => $this->store->findSelection([1])[1]->revision]);
    }

    public function testTheMibAndSearchFiltersAreBoundValues(): void
    {
        $all = $this->activity->notifications(1, ['filter' => '', 'mib' => '', 'rows' => 10, 'page' => 1]);
        self::assertSame(2, $all['total']);
        self::assertSame([true, false], array_column($all['records'], 'monitored'));
        $quoted = $this->activity->notifications(1, ['filter' => '', 'mib' => "X' OR '1'='1", 'rows' => 10, 'page' => 1]);
        self::assertSame(['quoteTrap'], array_column($quoted['records'], 'name'));
        self::assertSame(0, $this->activity->notifications(1, ['filter' => "' OR 1=1 --", 'mib' => '', 'rows' => 10, 'page' => 1])['total']);
        self::assertSame(['IF-MIB', 'OTHER-MIB', 'OTHER-MIB2', "X' OR '1'='1"], $this->activity->mibs());
    }

    public function testTheLogFiltersBySeverityAndLiteralSearchText(): void
    {
        $critical = $this->activity->log(1, ['filter' => '', 'severity' => 4, 'rows' => 10, 'page' => 1]);
        self::assertSame(['critical'], array_column($critical['records'], 'varbinds'));
        self::assertSame('Link down', $critical['records'][0]['description']);
        // The description comes from the recorded MIB, and other MIBs naming the same object add no rows.
        self::assertSame(2, $this->activity->log(1, ['filter' => '', 'severity' => 0, 'rows' => 10, 'page' => 1])['total']);
        self::assertCount(2, $this->activity->log(1, ['filter' => '', 'severity' => 0, 'rows' => 10, 'page' => 1])['records']);
        // % is searched for literally.
        self::assertSame(['low 100%'], array_column($this->activity->log(1, ['filter' => '0%', 'severity' => 0, 'rows' => 10, 'page' => 1])['records'], 'varbinds'));
        self::assertSame(0, $this->activity->log(1, ['filter' => '_', 'severity' => 0, 'rows' => 10, 'page' => 1])['total']);
    }

    public function testForwardingIsIdempotentAndStoppable(): void
    {
        $this->activity->setForwarding(7, 1, ['1.3.6.1.4.1.1', '1.3.6.1.4.1.2'], true);
        $this->activity->setForwarding(7, 1, ['1.3.6.1.4.1.2'], true);
        self::assertSame(['linkDown', 'quoteTrap'], $this->database->fetchFirstColumn('SELECT notification FROM snmpagent_managers_notifications WHERE manager_id = 1 ORDER BY notification'));
        $this->activity->setForwarding(7, 1, ['1.3.6.1.4.1.1'], false);
        self::assertSame(['quoteTrap'], $this->database->fetchFirstColumn('SELECT notification FROM snmpagent_managers_notifications WHERE manager_id = 1'));
        // An object that is not a notification is refused with nothing written.
        try {
            $this->activity->setForwarding(7, 1, ['1.3.6.1.4.1.3'], true);
            self::fail('A non-notification object was forwarded.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_managers_notifications WHERE manager_id = 1'));
    }

    public function testOnlyCachedNotificationsAreFoundForASelection(): void
    {
        self::assertSame([
            '1.3.6.1.4.1.1' => ['name' => 'linkDown', 'mib' => 'IF-MIB'],
            '1.3.6.1.4.1.2' => ['name' => 'quoteTrap', 'mib' => "X' OR '1'='1"],
        ], $this->activity->findNotifications(['1.3.6.1.4.1.2', '1.3.6.1.4.1.3', '1.3.6.1.4.1.1', '1.3.6.1.4.1.9']));
    }

    public function testAnOversizedForwardingSelectionIsRefusedBeforeAnyWrite(): void
    {
        $oids = array_map(static fn(int $n): string => '1.3.6.1.4.1.' . $n, range(1, DbalNotificationReceiverActivity::MAX_SELECTION + 1));
        try {
            $this->activity->setForwarding(7, 1, $oids, false);
            self::fail('An oversized selection was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Invalid notification selection.', $error->getMessage());
        }
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_managers_notifications WHERE manager_id = 1'));
    }

    public function testTheDefaultPageSizeIsTheConfiguredRowCountWithinItsRange(): void
    {
        $all = ['filter' => '', 'severity' => 0, 'rows' => -1, 'page' => 1];
        // num_rows_table unset or out of range: 30 rows, as the legacy lists used.
        self::assertSame(30, $this->activity->defaultRows());
        self::assertCount(2, $this->activity->log(1, $all)['records']);
        $this->database->executeStatement("INSERT INTO settings (name, value) VALUES ('num_rows_table', '5001')");
        self::assertSame(30, $this->activity->defaultRows());
        $this->database->executeStatement("UPDATE settings SET value = '1' WHERE name = 'num_rows_table'");
        self::assertSame(1, $this->activity->defaultRows());
        $page = $this->activity->log(1, ['page' => 2] + $all);
        self::assertSame([2, ['low 100%']], [$page['total'], array_column($page['records'], 'varbinds')]);
        self::assertCount(1, $this->activity->notifications(1, ['filter' => '', 'mib' => '', 'rows' => -1, 'page' => 1])['records']);
    }

    public function testAMalformedLogRowIsAnErrorNotAZero(): void
    {
        $this->database->executeStatement("UPDATE snmpagent_notifications_log SET time = 'yesterday' WHERE varbinds = 'critical'");
        $this->expectException(\UnexpectedValueException::class);
        $this->activity->log(1, ['filter' => '', 'severity' => 4, 'rows' => 10, 'page' => 1]);
    }

    public function testAnUnknownOperationOrAVanishedReceiverChangesNothing(): void
    {
        $selected = $this->store->findSelection([1, 2]);
        $revisions = [1 => $selected[1]->revision, 2 => $selected[2]->revision];
        foreach ([['purge', [1, 2], $revisions, 'Invalid notification receiver selection.'], ['delete', [1, 2, 3], $revisions + [3 => $selected[1]->revision], 'One or more selected notification receivers no longer exist.']] as [$operation, $ids, $expected, $message]) {
            try {
                $this->store->apply(7, $operation, $ids, $expected);
                self::fail($operation . ' was applied.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        self::assertSame([1, 2], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM snmpagent_managers ORDER BY id')));
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_notifications_log'));
    }

    public function testPurgeDeletesOnlyThisReceiversLog(): void
    {
        $this->activity->purgeLog(7, 1);
        self::assertSame([2], array_map('intval', $this->database->fetchFirstColumn('SELECT manager_id FROM snmpagent_notifications_log')));
        $this->expectExceptionMessage('Notification receiver not found.');
        $this->activity->purgeLog(7, 99);
    }
}
