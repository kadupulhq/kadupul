<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugCheck;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugPage;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugReport;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugStatus;
use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * data_debug.php's queries as bound DBAL statements. The joins and filters
 * are the legacy debug_get_filter() ones; the device scope is the management
 * predicate for debug checks, which needs a permitted device. Writes run in
 * AuditedPrimaryWrite: on the primary collector, in a transaction that
 * rechecks the account, both realms and the selection's scope first.
 */
#[AsAlias(DataSourceDebugStore::class)]
final readonly class DbalDataSourceDebugStore implements DataSourceDebugStore
{
    /** The device drop-down lists at most this many permitted devices. */
    public const int DEVICE_CHOICES = 1000;
    private const array WRITE_TABLES = ['data_debug', 'data_local', 'host', 'user_auth', 'user_auth_realm', 'settings'];
    private const string FROM = ' FROM data_local dl
        INNER JOIN data_template_data dtd ON dtd.local_data_id = dl.id
        INNER JOIN data_template dt ON dt.id = dl.data_template_id
        INNER JOIN host h ON h.id = dl.host_id ';
    private const array SORTS = [
        'name_cache' => 'dtd.name_cache',
        'username' => 'u.username',
        'started' => 'dd.started',
        'local_data_id' => 'dtd.local_data_id',
    ];
    /** The empty result set debug_rerun() stored before the poller analysed a check. */
    private const array EMPTY_INFO = [
        'rrd_folder_writable' => '', 'rrd_exists' => '', 'rrd_writable' => '', 'active' => '', 'owner' => '',
        'runas_poller' => '', 'runas_website' => '', 'last_result' => '', 'valid_data' => '',
        'rra_timestamp' => '', 'rra_timestamp2' => '', 'rrd_match' => '',
    ];

    private AuditedPrimaryWrite $writes;
    private DbalRealmPolicy $policy;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private ManagementGraphScope $scope,
        private ConsoleAccess $console,
        private LegacyConfiguration $configuration,
        AuditTrail $audit,
        private ?\Closure $runningUser = null,
    ) {
        $this->policy = new DbalRealmPolicy($database);
        $this->writes = new AuditedPrimaryWrite($database, $audit, $configuration, $this->assertCurrent(...), self::WRITE_TABLES, 'Data Source debug', 'Data Source debug checks', 'graphing.data_source_debug', 'data_source_debug');
    }

    public function defaultRows(): int
    {
        $rows = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'num_rows_table'");
        $rows = is_scalar($rows) && preg_match('/\A[1-9][0-9]{0,3}\z/D', (string) $rows) === 1 ? (int) $rows : 30;

        return min($rows, self::MAX_SELECTION);
    }

    public function list(int $actorId, DebugFilters $filters): DebugPage
    {
        $scope = $this->scope->forActor($actorId);
        [$where, $parameters, $join] = $this->filter($scope, $filters);
        $from = self::FROM . $join . ' JOIN data_debug dd ON dd.datasource = dl.id LEFT JOIN user_auth u ON u.id = dd.`user`' . $where;
        $types = array_fill(0, count($parameters), ParameterType::STRING);
        $total = self::int($this->database->fetchOne('SELECT COUNT(*)' . $from, $parameters, $types));
        $rows = $this->database->fetchAllAssociative(
            'SELECT dtd.local_data_id, dtd.name_cache, dd.datasource, dd.started, dd.done, dd.info, dd.issue, u.username'
                . $from . ' ORDER BY ' . self::SORTS[$filters->sortColumn] . ' ' . ($filters->sortDirection === 'DESC' ? 'DESC' : 'ASC')
                . ', dtd.local_data_id ASC LIMIT ? OFFSET ?',
            [...$parameters, $filters->rows, ($filters->page - 1) * $filters->rows],
            [...$types, ParameterType::INTEGER, ParameterType::INTEGER],
        );
        $checks = [];
        foreach ($rows as $row) {
            $debugging = $row['datasource'] !== null;
            $checks[] = new DebugCheck(
                self::int($row['local_data_id']),
                self::text($row['name_cache']),
                $debugging,
                $debugging && $row['username'] !== null ? self::text($row['username']) : null,
                $debugging ? self::int($row['started']) : null,
                $debugging && self::int($row['done']) === 1,
                $debugging ? self::info($row['info']) : [],
                $debugging ? self::issues($row['issue']) : [],
            );
        }

        return new DebugPage(
            $checks,
            $total,
            $filters,
            $this->choices('SELECT id, name FROM sites ORDER BY name, id'),
            $this->devices($scope, $filters),
            $this->choices('SELECT DISTINCT dt.id, dt.name FROM data_template dt INNER JOIN data_template_data dtd ON dtd.data_template_id = dt.id WHERE dtd.local_data_id > 0 ORDER BY dt.name, dt.id'),
            $this->choices('SELECT id, name FROM data_source_profiles ORDER BY name, id'),
            $filters->hostId > 0 ? $this->deviceName($scope, $filters->hostId) : null,
        );
    }

    public function report(int $actorId, int $dataSourceId): ?DebugReport
    {
        $predicate = ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $this->scope->forActor($actorId));
        $source = $this->database->fetchAssociative(
            'SELECT dtd.name_cache, dtd.data_source_path FROM data_local dl
                INNER JOIN data_template_data dtd ON dtd.local_data_id = dl.id WHERE dl.id = ? AND ' . $predicate,
            [$dataSourceId],
        );
        if ($source === false) {
            return null;
        }
        $check = $this->database->fetchAssociative('SELECT done, info, issue FROM data_debug WHERE datasource = ? ORDER BY id LIMIT 1', [$dataSourceId]);
        $info = $check === false ? [] : self::info($check['info']);
        $mismatches = [];
        $match = is_array($info['rrd_match_array'] ?? null) ? $info['rrd_match_array'] : [];
        foreach (is_array($match['ds'] ?? null) ? $match['ds'] : [] as $name => $details) {
            foreach (is_array($details) ? $details : [] as $attribute => $recommendation) {
                $mismatches[(string) $name][(string) $attribute] = is_scalar($recommendation) ? (string) $recommendation : '';
            }
        }
        $tune = [];
        foreach (is_array($match['tune'] ?? null) ? $match['tune'] : [] as $options) {
            if (is_string($options)) {
                $tune[] = $this->rrdtool() . ' tune ' . $options;
            }
        }
        $path = self::text($source['data_source_path']);
        $root = $this->configuration->values()['root'] ?? '';

        return new DebugReport(
            $dataSourceId,
            self::text($source['name_cache']),
            $path === '' ? null : str_replace('<path_rra>', (is_string($root) ? $root : '') . '/rra', $path),
            $check === false ? DebugStatus::NotStarted : DebugStatus::of(self::int($check['done']) === 1, $check['issue'] === null ? null : self::text($check['issue'])),
            $info,
            $check === false ? [] : self::issues($check['issue']),
            $mismatches,
            $tune,
            $tune !== [] && in_array($info['rrd_match'] ?? null, [0, '0', null, false], true),
        );
    }

    public function start(int $actorId, array $ids): int
    {
        $ids = self::selection($ids);

        return $this->writes->run($actorId, 'start', implode(',', $ids), function () use ($actorId, $ids): int {
            $this->assertScope($actorId, $ids);
            return $this->restart($actorId, $ids);
        });
    }

    public function repair(int $actorId, int $dataSourceId, \Closure $apply): bool
    {
        $ids = self::selection([$dataSourceId]);

        // The worker runs while the data source row is locked, so the account
        // and scope it was authorized against cannot change underneath it.
        return $this->writes->run($actorId, 'repair', (string) $ids[0], function () use ($actorId, $ids, $apply): bool {
            $this->assertScope($actorId, $ids);
            $repaired = $apply($ids[0]);
            $this->restart($actorId, $ids);

            return $repaired;
        });
    }

    public function startFiltered(int $actorId, DebugFilters $filters): int
    {
        return $this->writes->run($actorId, 'start_filtered', 'filtered', function () use ($actorId, $filters): int {
            [$where, $parameters, $join] = $this->filter($this->scope->forActor($actorId), $filters);
            // data_debug.datasource is not unique, so the join can repeat a data source.
            $ids = array_values(array_unique(array_map(self::int(...), $this->database->fetchFirstColumn(
                'SELECT dl.id' . self::FROM . $join . ' JOIN data_debug dd ON dd.datasource = dl.id' . $where . ' ORDER BY dl.id' . $this->lock(),
                $parameters,
            ))));
            return $ids === [] ? 0 : $this->restart($actorId, $ids);
        });
    }

    public function delete(int $actorId, array $ids): int
    {
        $ids = self::selection($ids);

        return $this->writes->run($actorId, 'delete', implode(',', $ids), function () use ($actorId, $ids): int {
            $this->assertScope($actorId, $ids);
            return (int) $this->database->executeStatement('DELETE FROM data_debug WHERE datasource IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        });
    }

    public function purge(int $actorId): int
    {
        return $this->writes->run($actorId, 'purge', 'all', function () use ($actorId): int {
            if ($this->unrestricted($actorId)) {
                // Unassigned and orphan checks have no device to scope them to.
                return (int) $this->database->executeStatement('DELETE FROM data_debug');
            }
            $predicate = ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $this->scope->forActor($actorId));
            return (int) $this->database->executeStatement('DELETE dd FROM data_debug dd INNER JOIN data_local dl ON dl.id = dd.datasource WHERE ' . $predicate);
        });
    }

    /** AuditedPrimaryWrite's recheck: the same console account, still eligible, with realms 8 and 15. */
    private function assertCurrent(int $actorId): void
    {
        $this->policy->assertTransaction();
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->policy->allowsWrite($actorId, self::REALM)) {
            throw new DataSourceDebugAccessDenied();
        }
    }

    /** @param non-empty-list<int> $ids */
    private function assertScope(int $actorId, array $ids): void
    {
        $permitted = [];
        $predicate = ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $this->scope->forActor($actorId));
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->database->fetchFirstColumn('SELECT dl.id FROM data_local dl WHERE dl.id IN (?) AND ' . $predicate . ' ORDER BY dl.id' . $this->lock(), [$chunk], [ArrayParameterType::INTEGER]) as $id) {
                $permitted[] = self::int($id);
            }
        }
        sort($permitted, SORT_NUMERIC);
        if ($permitted !== $ids) {
            throw new DataSourceDebugAccessDenied();
        }
    }

    /**
     * debug_rerun() then debug_delete(): one fresh check per data source,
     * started now by this account, with an empty result set.
     *
     * @param non-empty-list<int> $ids
     */
    private function restart(int $actorId, array $ids): int
    {
        $info = serialize(['runas_website' => $this->websiteUser()] + self::EMPTY_INFO);
        $now = time();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $this->database->executeStatement('DELETE FROM data_debug WHERE datasource IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
            $values = implode(', ', array_fill(0, count($chunk), '(?, 0, ?, ?, ?, \'\')'));
            $parameters = [];
            foreach ($chunk as $id) {
                array_push($parameters, $now, $actorId, $id, $info);
            }
            $this->database->executeStatement('INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES ' . $values, $parameters);
        }

        return count($ids);
    }

    /**
     * The legacy filters, all bound. A device filter of 0 matches nothing,
     * as it did, because a check needs a device.
     *
     * @param array{graphs: string, devices: string} $scope
     * @return array{0: string, 1: list<int|string>, 2: string} WHERE clause, its parameters, and the data_debug join type
     */
    private function filter(array $scope, DebugFilters $filters): array
    {
        $where = [ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $scope)];
        $parameters = [];
        // db_qstr_rlike() removed alternation and repetition braces, which
        // bounds the cost of the pattern the database evaluates per row.
        $search = str_replace(['|', '{', '}'], '', $filters->search);
        if ($search !== '') {
            $where[] = '(dtd.name_cache REGEXP ? OR CAST(dtd.local_data_id AS CHAR) REGEXP ? OR dt.name REGEXP ?)';
            array_push($parameters, $search, $search, $search);
        }
        if ($filters->hostId >= 0) {
            $where[] = 'dl.host_id = ?';
            $parameters[] = $filters->hostId;
        }
        if ($filters->siteId === 0) {
            $where[] = '(h.site_id = 0 OR h.site_id IS NULL)';
        } elseif ($filters->siteId > 0) {
            $where[] = 'h.site_id = ?';
            $parameters[] = $filters->siteId;
        }
        if ($filters->templateId >= 0) {
            $where[] = 'dtd.data_template_id = ?';
            $parameters[] = $filters->templateId;
        }
        if ($filters->profileId > 0) {
            $where[] = 'dtd.data_source_profile_id = ?';
            $parameters[] = $filters->profileId;
        }
        $where[] = match ($filters->status) {
            0 => "dd.issue != ''",
            1 => "dtd.active = 'on'",
            2 => "dtd.active = ''",
            default => '1 = 1',
        };
        if ($filters->debug === 0) {
            $where[] = 'dd.datasource IS NULL';
        }

        return [' WHERE ' . implode(' AND ', $where), $parameters, $filters->debug === 1 ? 'INNER' : 'LEFT'];
    }

    /**
     * @param array{graphs: string, devices: string} $scope
     * @return array<int, string>
     */
    private function devices(array $scope, DebugFilters $filters): array
    {
        $predicate = ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h', $scope);
        $site = $filters->siteId > 0 ? ' AND h.site_id = ?' : '';
        $rows = $this->database->fetchAllAssociative(
            'SELECT h.id, h.description, h.hostname FROM host h WHERE ' . $predicate . $site . ' ORDER BY h.description, h.id LIMIT ' . self::DEVICE_CHOICES,
            $site === '' ? [] : [$filters->siteId],
        );
        $devices = [];
        foreach ($rows as $row) {
            $devices[self::int($row['id'])] = self::text($row['description']) . ' (' . self::text($row['hostname']) . ')';
        }

        return $devices;
    }

    /** @param array{graphs: string, devices: string} $scope */
    private function deviceName(array $scope, int $hostId): ?string
    {
        $predicate = ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h', $scope);
        $row = $this->database->fetchAssociative('SELECT h.description, h.hostname FROM host h WHERE h.id = ? AND ' . $predicate, [$hostId]);

        return $row === false ? null : self::text($row['description']) . ' (' . self::text($row['hostname']) . ')';
    }

    /** @return array<int, string> */
    private function choices(string $sql): array
    {
        $choices = [];
        foreach ($this->database->fetchAllNumeric($sql) as [$id, $name]) {
            $choices[self::int($id)] = self::text($name);
        }

        return $choices;
    }

    /**
     * An account that may manage every device: a direct User Management
     * grant, an allow device policy without device exceptions, or an install
     * without authentication, the cases the legacy Purge treated as
     * unrestricted.
     */
    private function unrestricted(int $actorId): bool
    {
        if ($this->database->fetchOne('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = 1' . $this->share(), [$actorId]) !== false
            || $this->database->fetchOne("SELECT value FROM settings WHERE name = 'auth_method'") === '0') {
            return true;
        }
        $policy = $this->database->fetchOne('SELECT policy_hosts FROM user_auth WHERE id = ?' . $this->share(), [$actorId]);
        $exceptions = $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_perms WHERE user_id = ? AND type = 3' . $this->share(), [$actorId]);

        return is_scalar($policy) && (int) $policy === 1 && is_scalar($exceptions) && (int) $exceptions === 0;
    }

    private function rrdtool(): string
    {
        $path = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'path_rrdtool'");

        return is_string($path) && $path !== '' ? $path : 'rrdtool';
    }

    private function websiteUser(): string
    {
        if ($this->runningUser !== null) {
            return self::text(($this->runningUser)());
        }
        $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

        // posix_getpwuid() fails for a numeric user without a passwd entry, as in a container.
        return is_array($user) ? $user['name'] : get_current_user();
    }

    private function lock(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    private function share(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
    }

    /**
     * @param array<mixed> $ids
     * @return non-empty-list<int>
     */
    private static function selection(array $ids): array
    {
        if ($ids === [] || count($ids) > self::MAX_SELECTION || !array_is_list($ids)) {
            throw new \InvalidArgumentException('Invalid Data Source selection.');
        }
        $unique = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || $id > 16777215) {
                throw new \InvalidArgumentException('Invalid Data Source selection.');
            }
            $unique[$id] = $id;
        }
        ksort($unique, SORT_NUMERIC);

        return array_values($unique);
    }

    /** @return array<string, mixed> the poller's result fields; objects are never revived */
    private static function info(mixed $serialized): array
    {
        if (!is_string($serialized) || $serialized === '') {
            return [];
        }
        $info = @unserialize($serialized, ['allowed_classes' => false, 'max_depth' => 16]);

        if (!is_array($info)) {
            return [];
        }
        $fields = [];
        foreach ($info as $key => $value) {
            $fields[(string) $key] = $value;
        }

        return $fields;
    }

    /** A column the schema declares as an integer; a driver may return it as a string. */
    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('Unexpected integer column value.');
    }

    private static function text(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }
        throw new \UnexpectedValueException('Unexpected text column value.');
    }

    /** @return list<string> */
    private static function issues(mixed $issue): array
    {
        return is_string($issue) && $issue !== '' ? explode("\n", $issue) : [];
    }
}
