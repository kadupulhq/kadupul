<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveredDeviceStore;
use Kadupul\Automation\Domain\DiscoveredDevice;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * automation_devices. poller_automation.php inserts and updates these rows
 * while a discovery runs; automation_add_device() deletes a row once its
 * device exists.
 */
#[AsAlias(DiscoveredDeviceStore::class)]
final readonly class DbalDiscoveredDeviceStore implements DiscoveredDeviceStore
{
    // Every table a write changes or locks, with the permission tables the actor recheck reads.
    private const array WRITE_TABLES = ['automation_devices', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private const string STALE = 'A selected Discovered Device changed since you opened this form. Reload before retrying.';
    private const string SELECTION_INVALID = 'Invalid Discovered Device selection.';
    private const string SELECTION_MISSING = 'One or more selected Discovered Devices no longer exist.';
    /** automation_devices.id is an unsigned bigint column; IDs above PHP's integer range cannot be selected. */
    private const int MAX_ID = PHP_INT_MAX;

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        AutomationTemplateAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        // Discovery results share the automation realm, so the Device Rules recheck applies unchanged.
        $this->writes = new AuditedPrimaryWrite(
            $database,
            $audit,
            $configuration,
            $access->assertCurrent(...),
            self::WRITE_TABLES,
            'Discovered Device',
            'Discovered Devices',
            'automation.discovered_device',
            'automation_device'
        );
    }

    public function findDevices(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $devices = [];
        foreach ($this->database->fetchAllAssociative(
            'SELECT ' . implode(', ', DiscoveredDevice::REVISION_COLUMNS) . ' FROM automation_devices WHERE id IN (?) ORDER BY id',
            [$ids],
            [ArrayParameterType::INTEGER],
        ) as $row) {
            $device = self::device($row);
            $devices[$device->id] = $device;
        }
        return $devices;
    }

    public function deleteDevices(int $actorId, array $ids, array $revisions): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, self::MAX_ID, self::SELECTION_INVALID, self::STALE);
        $this->writes->run($actorId, 'delete', 'automation_device', function () use ($ids, $revisions): void {
            $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
            $found = 0;
            foreach ($this->database->fetchAllAssociative(
                'SELECT ' . implode(', ', DiscoveredDevice::REVISION_COLUMNS) . ' FROM automation_devices WHERE id IN (?) ORDER BY id' . $lock,
                [$ids],
                [ArrayParameterType::INTEGER],
            ) as $row) {
                $device = self::device($row);
                if (!hash_equals($device->revision, $revisions[$device->id] ?? '')) {
                    throw new \InvalidArgumentException(self::STALE);
                }
                $found++;
            }
            if ($found !== count($ids)) {
                throw new \InvalidArgumentException(self::SELECTION_MISSING);
            }
            if ($this->database->executeStatement('DELETE FROM automation_devices WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]) !== count($ids)) {
                throw new \RuntimeException('Discovered Device deletion was not confirmed.');
            }
        });
    }

    public function networks(): array
    {
        $networks = [];
        foreach ($this->database->fetchAllAssociative(
            'SELECT n.id, n.name FROM automation_networks n WHERE EXISTS (SELECT 1 FROM automation_devices d WHERE d.network_id = n.id) ORDER BY n.name, n.id'
        ) as $row) {
            $networks[self::int($row['id'])] = self::text($row['name']);
        }
        return $networks;
    }

    public function purge(int $actorId, ?int $networkId): void
    {
        if ($networkId !== null && $networkId < 1) {
            throw new \InvalidArgumentException('Invalid Network selection.');
        }
        $this->writes->run($actorId, 'purge', 'automation_device', function () use ($networkId): void {
            // A row-by-row delete keeps the purge inside the audited transaction; legacy truncated the table.
            if ($networkId === null) {
                $this->database->executeStatement('DELETE FROM automation_devices');
            } else {
                $this->database->executeStatement('DELETE FROM automation_devices WHERE network_id = ?', [$networkId]);
            }
        });
    }

    public function export(string $filter, string $os = '-1'): iterable
    {
        // '!' escapes the wildcards: MySQL reads '\' as an unterminated string, so a backslash cannot be the escape character portably.
        $search = '%' . strtr($filter, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $columns = ['hostname', 'ip', 'sysName', 'sysDescr', 'sysLocation', 'sysContact'];
        $order = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'INET_ATON(ip), id' : 'ip, id';
        $conditions = [];
        $params = [];
        if ($filter !== '') {
            $conditions[] = '(' . implode(' OR ', array_map(static fn(string $column): string => $column . " LIKE ? ESCAPE '!'", $columns)) . ')';
            $params = array_fill(0, count($columns), $search);
        }
        if ($os !== '-1') {
            $conditions[] = 'os = ?';
            $params[] = $os;
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $rows = $this->database->iterateAssociative(
            'SELECT hostname, ip, sysName, sysLocation, sysContact, sysDescr, os, sysUptime, snmp, up FROM automation_devices' . $where . ' ORDER BY ' . $order,
            $params,
        );
        foreach ($rows as $row) {
            yield [
                'hostname' => self::text($row['hostname']),
                'ip' => self::text($row['ip']),
                'sysName' => self::text($row['sysName']),
                'sysLocation' => self::text($row['sysLocation']),
                'sysContact' => self::text($row['sysContact']),
                'sysDescr' => self::text($row['sysDescr']),
                'os' => self::text($row['os']),
                'sysUptime' => self::int($row['sysUptime']),
                'snmp' => self::int($row['snmp']) === 1,
                'up' => self::int($row['up']) === 1,
            ];
        }
    }

    /** @param array<string, mixed> $row */
    private static function device(array $row): DiscoveredDevice
    {
        return new DiscoveredDevice(self::int($row['id']), self::int($row['network_id']), self::text($row['hostname']), self::text($row['ip']), DiscoveredDevice::revisionOf($row));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
