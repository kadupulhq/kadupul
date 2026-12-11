<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Application\Query\CollectorRefused;
use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorId;
use Kadupul\Collection\Domain\CollectorRecord;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The poller table writes of pollers.php through bound DBAL statements. The
 * duplicate checks run inside the write transaction, after the row lock, so
 * two saves cannot both claim one address.
 */
#[AsAlias(CollectorEditor::class)]
final readonly class DbalCollectorEditor implements CollectorEditor
{
    public const string STALE = 'The Data Collector changed since you opened this form. Reload before saving.';
    public const string SELECTION_CHANGED = 'One or more selected Data Collectors changed since you opened this page. Reload before retrying.';
    public const string MISSING = 'One or more selected Data Collectors no longer exist.';
    public const string INVALID = 'Invalid Data Collector selection.';
    /** MySQL ships about 600 zone names; the editor lists them all. */
    public const int TIMEZONE_LIMIT = 1000;

    /** Tables a delete reassigns to the primary collector, as form_actions() did. automation_processes is a MEMORY table and follows the commit. */
    private const array REASSIGNED = ['automation_networks', 'poller_command', 'poller_item', 'poller_output_realtime', 'poller_time'];
    private const array WRITE_TABLES = ['poller', 'host', ...self::REASSIGNED, 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private const string COLUMNS = 'id, disabled, name, hostname, timezone, notes, processes, threads, sync_interval, dbdefault, dbhost, dbuser, dbpass, dbport, dbretries, dbssl, dbsslkey, dbsslcert, dbsslca';

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        CollectorAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
        private OperatorLog $log,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private string $revisionKey,
    ) {
        if ($revisionKey === '') {
            throw new \LogicException('The Data Collector revision key is not configured.');
        }
        $this->writes = new AuditedPrimaryWrite(
            $database,
            $audit,
            $configuration,
            $access->assertCurrent(...),
            self::WRITE_TABLES,
            'Data Collector',
            'Data Collectors',
            'collection.collector',
            'collector'
        );
    }

    public function find(int $id): ?CollectorRecord
    {
        $row = $this->database->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM poller WHERE id = ?', [$id]);
        return $row === false ? null : $this->record($row);
    }

    public function findSelection(array $ids): array
    {
        $records = [];
        foreach ($this->database->fetchAllAssociative('SELECT ' . self::COLUMNS . ' FROM poller WHERE id IN (?) ORDER BY id', [$ids], [ArrayParameterType::INTEGER]) as $row) {
            $record = $this->record($row);
            $records[$record->id] = $record;
        }
        return $records;
    }

    public function save(int $actorId, int $id, CollectorChange $change, string $revision, CollectorAddresses $hostname, ?CollectorAddresses $databaseHost): void
    {
        $this->writes->run($actorId, 'edit', (string) $id, function () use ($id, $change, $revision, $hostname, $databaseHost): void {
            $row = $this->database->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM poller WHERE id = ?' . ($this->locks() ? ' FOR UPDATE' : ''), [$id]);
            if ($row === false) {
                throw new \InvalidArgumentException('Data Collector not found.');
            }
            if (!hash_equals(CollectorRecord::revisionOf($row, $this->revisionKey), $revision)) {
                throw new \InvalidArgumentException(self::STALE);
            }
            // The primary collector has no remote database; every other one has.
            if ($change->isRemote() === ($id === CollectorId::PRIMARY_ID) || ($databaseHost === null) === $change->isRemote()) {
                throw new \InvalidArgumentException('Invalid Data Collector settings.');
            }
            $reasons = [];
            $host = (string) $change->settings['hostname'];
            if ($this->usedElsewhere($id, 'hostname', $hostname)) {
                $reasons[] = ['You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.', ['%hostname%' => $host]];
            }
            if ($databaseHost !== null) {
                $dbhost = (string) $change->settings['dbhost'];
                if ($this->usedElsewhere($id, 'dbhost', $databaseHost)) {
                    $reasons[] = ['You have already used this database hostname \'%hostname%\'. Please enter a non-duplicate database hostname.', ['%hostname%' => $dbhost]];
                }
                if ($dbhost === 'localhost') {
                    $reasons[] = ['Your Remote Database Hostname must be something other than \'localhost\' for each Remote Data Collector.', []];
                } elseif ($this->databaseHostPrefixUsed($id, $dbhost)) {
                    $reasons[] = ['When saving a Remote Data Collector, the Database Hostname must be unique from all others.', []];
                }
            }
            if ($reasons !== []) {
                throw new CollectorRefused($reasons);
            }
            // Column names are written into the SQL, so only the editor's columns are kept.
            $settings = $change->columns();
            $columns = [];
            foreach ([...CollectorChange::COMMON, ...CollectorChange::REMOTE, 'dbpass'] as $column) {
                if (array_key_exists($column, $settings)) {
                    $columns[$column] = $settings[$column];
                }
            }
            $this->database->update('poller', $columns, ['id' => $id]);
        });
    }

    public function apply(int $actorId, string $operation, array $ids, array $revisions): bool
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, CollectorId::MAX_ID, self::INVALID, self::SELECTION_CHANGED);
        if (!in_array($operation, ['delete', 'disable', 'enable', 'clear-statistics'], true)) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $this->writes->run($actorId, $operation, implode(',', $ids), function () use ($operation, $ids, $revisions): void {
            $rows = $this->database->fetchAllAssociative('SELECT ' . self::COLUMNS . ' FROM poller WHERE id IN (?) ORDER BY id' . ($this->locks() ? ' FOR UPDATE' : ''), [$ids], [ArrayParameterType::INTEGER]);
            if (count($rows) !== count($ids)) {
                throw new \InvalidArgumentException(self::MISSING);
            }
            foreach ($rows as $row) {
                if (!hash_equals($revisions[self::int($row['id'])], CollectorRecord::revisionOf($row, $this->revisionKey))) {
                    throw new \InvalidArgumentException(self::SELECTION_CHANGED);
                }
            }
            // pollers.php allowed deleting or disabling the main collector, which orphans every device's polling.
            if (in_array(CollectorId::PRIMARY_ID, $ids, true) && in_array($operation, ['delete', 'disable'], true)) {
                throw new \InvalidArgumentException($operation === 'delete' ? 'The Main Data Collector cannot be deleted.' : 'The Main Data Collector cannot be disabled.');
            }
            $types = [ArrayParameterType::INTEGER];
            match ($operation) {
                'delete' => $this->delete($ids),
                'disable', 'enable' => $this->database->executeStatement('UPDATE poller SET disabled = ? WHERE id IN (?)', [$operation === 'disable' ? 'on' : '', $ids], [\Doctrine\DBAL\ParameterType::STRING, ...$types]),
                default => $this->database->executeStatement('UPDATE poller SET total_time = 0, max_time = 0, min_time = 9999999, avg_time = 0, total_polls = 0 WHERE id IN (?)', [$ids], $types),
            };
        });
        // The change is committed; a failed follow-up is reported, not treated as an uncertain outcome.
        $complete = true;
        if ($operation === 'delete') {
            try {
                // Running discovery processes follow their network; MEMORY tables cannot join the transaction.
                $this->database->executeStatement('UPDATE automation_processes SET poller_id = 1 WHERE poller_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
            } catch (\Throwable) {
                $complete = false;
            }
        }
        if ($operation !== 'clear-statistics') {
            $verb = ['delete' => 'deleted', 'disable' => 'disabled', 'enable' => 'enabled'][$operation];
            try {
                $this->log->record('WEBUI', 'NOTE: The poller(s) with the id(s): ' . implode(',', $ids) . ' ' . $verb . ' by user ' . $actorId);
            } catch (\Throwable) {
                $complete = false;
            }
        }
        return $complete;
    }

    public function timezones(string $term, ?int $limit = null): array
    {
        $limit ??= filter_var($this->database->fetchOne("SELECT value FROM settings WHERE name = 'autocomplete_rows'"), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $pattern = '%' . addcslashes($term, '%_\\') . '%';
        $names = $this->database->createQueryBuilder()->select('Name')->from('mysql.time_zone_name')->where('Name LIKE :term')->orderBy('Name')
            ->setParameter('term', $pattern)->setMaxResults(is_int($limit) ? max(1, min($limit, self::TIMEZONE_LIMIT)) : 30)->fetchFirstColumn();
        return array_values(array_filter($names, 'is_string'));
    }

    public function storedPassword(int $id): ?string
    {
        $password = $this->database->fetchOne('SELECT dbpass FROM poller WHERE id = ?', [$id]);
        return is_string($password) ? $password : null;
    }

    /** @param non-empty-list<int> $ids */
    private function delete(array $ids): void
    {
        $types = [ArrayParameterType::INTEGER];
        $this->database->executeStatement('DELETE FROM poller WHERE id IN (?)', [$ids], $types);
        $this->database->executeStatement("UPDATE host SET poller_id = 1 WHERE deleted = '' AND poller_id IN (?)", [$ids], $types);
        foreach (self::REASSIGNED as $table) {
            $this->database->executeStatement('UPDATE ' . $table . ' SET poller_id = 1 WHERE poller_id IN (?)', [$ids], $types);
        }
    }

    /**
     * poller_check_duplicate_poller_id(): another collector whose column holds
     * one of the addresses, or one of the names or its first label. Every
     * value is bound.
     */
    private function usedElsewhere(int $id, string $column, CollectorAddresses $candidates): bool
    {
        if ($candidates->addresses === [] && $candidates->hostnames === []) {
            return false;
        }
        // The column is written into the SQL, so it must be one of these two.
        $column = match ($column) {
            'hostname' => 'hostname',
            'dbhost' => 'dbhost',
            default => throw new \LogicException('Unexpected Data Collector address column.'),
        };
        $conditions = [];
        $parameters = [$id];
        $types = [\Doctrine\DBAL\ParameterType::INTEGER];
        if ($candidates->addresses !== []) {
            $conditions[] = $column . ' IN (?)';
            $parameters[] = $candidates->addresses;
            $types[] = ArrayParameterType::STRING;
        }
        foreach ($candidates->hostnames as $name) {
            $conditions[] = '(' . $column . ' = ? OR ' . $column . ' = ?)';
            array_push($parameters, explode('.', $name)[0], $name);
            array_push($types, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING);
        }
        return $this->database->fetchOne('SELECT id FROM poller WHERE id != ? AND (' . implode(' OR ', $conditions) . ') LIMIT 1', $parameters, $types) !== false;
    }

    /** poller_host_duplicate(): another collector's database host starting with this one. */
    private function databaseHostPrefixUsed(int $id, string $host): bool
    {
        // '!' escapes the LIKE wildcards: a backslash literal means different things to MySQL and SQLite.
        return self::int($this->database->fetchOne("SELECT COUNT(*) FROM poller WHERE dbhost LIKE ? ESCAPE '!' AND id != ?", [strtr($host, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%', $id])) > 0;
    }

    private function locks(): bool
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): CollectorRecord
    {
        $id = self::int($row['id']);
        $settings = [];
        foreach (['name', 'hostname', 'timezone', 'notes'] as $column) {
            $settings[$column] = self::text($row[$column]);
        }
        $settings['processes'] = self::int($row['processes'] ?? 1);
        $settings['threads'] = self::int($row['threads'] ?? 1);
        if ($id !== CollectorId::PRIMARY_ID) {
            $settings['sync_interval'] = self::int($row['sync_interval'] ?? 7200);
            foreach (['dbdefault', 'dbhost', 'dbuser', 'dbsslkey', 'dbsslcert', 'dbsslca'] as $column) {
                $settings[$column] = self::text($row[$column]);
            }
            $settings['dbport'] = self::int($row['dbport'] ?? 3306);
            $settings['dbretries'] = self::int($row['dbretries'] ?? 2);
            $settings['dbssl'] = self::text($row['dbssl']) === 'on' ? 'on' : '';
        }
        return new CollectorRecord($id, self::text($row['disabled']) === 'on', $settings, self::text($row['dbpass']) !== '', CollectorRecord::revisionOf($row, $this->revisionKey));
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('The poller table returned an unexpected row.');
        }
        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
