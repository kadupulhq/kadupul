<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverActivity;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The managers.php Notifications and Logs tabs through bound DBAL statements:
 * the MIB, severity and search filters reach SQL only as bound values.
 */
#[AsAlias(NotificationReceiverActivity::class)]
final readonly class DbalNotificationReceiverActivity implements NotificationReceiverActivity
{
    private const string NOT_FOUND = 'Notification receiver not found.';
    // Every table a write changes or locks, with the permission tables the actor recheck reads.
    private const array WRITE_TABLES = ['snmpagent_managers', 'snmpagent_managers_notifications', 'snmpagent_notifications_log', 'snmpagent_cache',
        'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        NotificationReceiverAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        $this->writes = new AuditedPrimaryWrite(
            $database,
            $audit,
            $configuration,
            $access->assertCurrent(...),
            self::WRITE_TABLES,
            'SNMP Notification Receiver',
            'SNMP Notification Receivers',
            'utilities.notification_receiver',
            'notification_receiver'
        );
    }

    public function mibs(): array
    {
        return array_values(array_filter($this->database->fetchFirstColumn('SELECT DISTINCT mib FROM snmpagent_cache ORDER BY mib'), 'is_string'));
    }

    public function notifications(int $receiverId, array $filters): array
    {
        $query = $this->database->createQueryBuilder()->from('snmpagent_cache')->where("kind = 'Notification'");
        if ($filters['mib'] !== '') {
            $query->andWhere('mib = :mib')->setParameter('mib', $filters['mib']);
        }
        if ($filters['filter'] !== '') {
            $query->andWhere("(oid LIKE :search ESCAPE '!' OR name LIKE :search ESCAPE '!' OR mib LIKE :search ESCAPE '!')")->setParameter('search', self::like($filters['filter']));
        }
        $total = self::int((clone $query)->select('COUNT(*)')->fetchOne());
        $rows = $this->page($query->select('oid', 'name', 'mib', 'kind', '`max-access` AS max_access', 'description')->orderBy('oid'), $filters)->fetchAllAssociative();
        $monitored = [];
        foreach ($this->database->fetchAllAssociative('SELECT notification, mib FROM snmpagent_managers_notifications WHERE manager_id = ?', [$receiverId]) as $row) {
            $monitored[self::text($row['mib']) . "\0" . self::text($row['notification'])] = true;
        }
        $records = [];
        foreach ($rows as $row) {
            $name = self::text($row['name']);
            $mib = self::text($row['mib']);
            $records[] = ['oid' => self::text($row['oid']), 'name' => $name, 'mib' => $mib, 'kind' => self::text($row['kind']),
                'max_access' => self::text($row['max_access']), 'description' => self::text($row['description']),
                'monitored' => isset($monitored[$mib . "\0" . $name])];
        }
        return ['records' => $records, 'total' => $total];
    }

    public function findNotifications(array $oids): array
    {
        $found = [];
        foreach ($this->database->fetchAllAssociative("SELECT oid, name, mib FROM snmpagent_cache WHERE kind = 'Notification' AND oid IN (?) ORDER BY oid", [$oids], [ArrayParameterType::STRING]) as $row) {
            $found[self::text($row['oid'])] = ['name' => self::text($row['name']), 'mib' => self::text($row['mib'])];
        }
        return $found;
    }

    public function setForwarding(int $actorId, int $receiverId, array $oids, bool $forward): void
    {
        if (count($oids) > self::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid notification selection.');
        }
        $this->writes->run($actorId, $forward ? 'forward' : 'stop_forwarding', (string) $receiverId, function () use ($receiverId, $oids, $forward): void {
            $this->lockReceiver($receiverId);
            $notifications = $this->database->fetchAllAssociative("SELECT oid, name, mib FROM snmpagent_cache WHERE kind = 'Notification' AND oid IN (?)", [$oids], [ArrayParameterType::STRING]);
            if (count($notifications) !== count(array_unique($oids))) {
                throw new \InvalidArgumentException('One or more selected notifications no longer exist.');
            }
            foreach ($notifications as $notification) {
                $key = ['manager_id' => $receiverId, 'notification' => self::text($notification['name']), 'mib' => self::text($notification['mib'])];
                if (!$forward) {
                    $this->database->delete('snmpagent_managers_notifications', $key);
                } elseif ($this->database->fetchOne('SELECT 1 FROM snmpagent_managers_notifications WHERE manager_id = ? AND notification = ? AND mib = ?', array_values($key)) === false) {
                    // managers.php used INSERT IGNORE: a row already there is the requested state.
                    $this->database->insert('snmpagent_managers_notifications', $key);
                }
            }
        });
    }

    public function log(int $receiverId, array $filters): array
    {
        $query = $this->database->createQueryBuilder()->from('snmpagent_notifications_log', 'snl')->where('snl.manager_id = :receiver')->setParameter('receiver', $receiverId);
        if ($filters['severity'] > 0) {
            $query->andWhere('snl.severity = :severity')->setParameter('severity', $filters['severity']);
        }
        if ($filters['filter'] !== '') {
            $query->andWhere("snl.varbinds LIKE :search ESCAPE '!'")->setParameter('search', self::like($filters['filter']));
        }
        $total = self::int((clone $query)->select('COUNT(*)')->fetchOne());
        $rows = $this->page($query->select('snl.id', 'snl.time', 'snl.severity', 'snl.notification', 'snl.varbinds', 'sc.description')
            ->leftJoin('snl', '(SELECT mib, name, MIN(description) AS description FROM snmpagent_cache GROUP BY mib, name)', 'sc', 'sc.name = snl.notification AND sc.mib = snl.mib')
            ->orderBy('snl.id', 'DESC'), $filters)->fetchAllAssociative();
        $records = [];
        foreach ($rows as $row) {
            $records[] = ['id' => self::int($row['id']), 'time' => self::int($row['time']), 'severity' => self::int($row['severity']),
                'notification' => self::text($row['notification']), 'description' => self::text($row['description'] ?? null), 'varbinds' => self::text($row['varbinds'])];
        }
        return ['records' => $records, 'total' => $total];
    }

    public function purgeLog(int $actorId, int $receiverId): void
    {
        $this->writes->run($actorId, 'purge_log', (string) $receiverId, function () use ($receiverId): void {
            $this->lockReceiver($receiverId);
            $this->database->executeStatement('DELETE FROM snmpagent_notifications_log WHERE manager_id = ?', [$receiverId]);
        });
    }

    public function defaultRows(): int
    {
        $rows = filter_var($this->database->fetchOne("SELECT value FROM settings WHERE name = 'num_rows_table'"), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        return is_int($rows) ? $rows : 30;
    }

    /** @param array{rows: int, page: int} $filters */
    private function page(QueryBuilder $query, array $filters): QueryBuilder
    {
        $rows = $filters['rows'] > 0 ? $filters['rows'] : $this->defaultRows();
        return $query->setFirstResult($rows * ($filters['page'] - 1))->setMaxResults($rows);
    }

    private function lockReceiver(int $receiverId): void
    {
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        if ($this->database->fetchOne('SELECT id FROM snmpagent_managers WHERE id = ?' . $lock, [$receiverId]) === false) {
            throw new \InvalidArgumentException(self::NOT_FOUND);
        }
    }

    /** A search for the text as typed: LIKE wildcards in it match only themselves. '!' escapes them on MySQL and SQLite alike. */
    private static function like(string $value): string
    {
        return '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('The notification tables returned an unexpected row.');
        }
        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
