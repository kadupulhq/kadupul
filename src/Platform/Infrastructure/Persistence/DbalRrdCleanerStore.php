<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupUnsupported;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * rrdcleaner.php's reads and writes on data_source_purge_temp and
 * data_source_purge_action. Each write is one transaction that rechecks the
 * Utilities realm under lock; TRUNCATE is not used because it commits.
 */
#[AsAlias(RrdCleanerStore::class)]
final readonly class DbalRrdCleanerStore implements RrdCleanerStore
{
    private const string FROM = ' FROM data_source_purge_temp AS rc LEFT JOIN data_template AS dt ON dt.id = rc.data_template_id';
    private const array SORT_EXPRESSIONS = [
        'name' => 'rc.name',
        'name_cache' => 'rc.name_cache',
        'local_data_id' => 'rc.local_data_id',
        'data_template_id' => 'rc.data_template_id',
        'data_template_name' => 'dt.name',
        'last_mod' => 'rc.last_mod',
        'size' => 'rc.size',
    ];
    private const string SELECT = 'SELECT rc.id, rc.name, rc.name_cache, rc.local_data_id, rc.data_template_id, dt.name AS data_template_name, rc.last_mod, rc.size';
    // rrdcleaner.php inserted the scanned files 400 rows at a time.
    private const int SCAN_BATCH = 400;
    private const array TABLES = ['data_source_purge_temp', 'data_source_purge_action', 'data_template_data'];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private RrdCheckAccess $access,
        private AuditTrail $audit,
        private LegacyConfiguration $configuration,
        // PHP_OS_FAMILY of the web server; a parameter so both policies can be tested.
        private string $osFamily = PHP_OS_FAMILY,
    ) {}

    public function defaultRows(): int
    {
        $rows = filter_var($this->setting('num_rows_table'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        return $rows === false ? 30 : $rows;
    }

    public function cleanupSupported(): bool
    {
        // rrd_maintenance_cleanup_supported(): Windows has no validated
        // exclusive lease for local files, so only proxy storage qualifies,
        // and config.php can force local storage regardless of the setting.
        return $this->osFamily !== 'Windows'
            || ((bool) $this->setting('storage_location') && ($this->configuration->values()['force_storage_location_local'] ?? false) !== true);
    }

    public function list(RrdCleanerFilters $filters): RrdCleanerPage
    {
        // The database clock stamps last_mod on a scan, so age uses it too.
        if ($filters->age === 0) {
            $where = ' WHERE rc.in_cacti = 0 AND rc.last_mod >= NOW() - INTERVAL 604800 SECOND';
            $params = [];
            $types = [];
        } else {
            $where = ' WHERE rc.in_cacti = 0 AND rc.last_mod <= NOW() - INTERVAL ? SECOND';
            $params = [$filters->age];
            $types = [ParameterType::INTEGER];
        }
        if ($filters->filter !== '') {
            $where .= ' AND (rc.name LIKE ? OR rc.name_cache LIKE ? OR dt.name LIKE ?)';
            $like = '%' . $filters->filter . '%';
            array_push($params, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }
        $totals = $this->database->fetchAssociative('SELECT COUNT(rc.id) AS files, COALESCE(SUM(rc.size), 0) AS bytes' . self::FROM . $where, $params, $types);
        $order = self::SORT_EXPRESSIONS[$filters->sortColumn] . ' ' . $filters->sortDirection;
        $rows = $this->database->fetchAllAssociative(
            self::SELECT . self::FROM . $where . ' ORDER BY ' . $order . ', rc.id ASC LIMIT ? OFFSET ?',
            [...$params, $filters->rows, ($filters->page - 1) * $filters->rows],
            [...$types, ParameterType::INTEGER, ParameterType::INTEGER],
        );
        $lastScan = $this->database->fetchOne(
            'SELECT UPDATE_TIME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['data_source_purge_temp'],
        );
        return new RrdCleanerPage(
            array_map(self::file(...), $rows),
            self::int($totals['files'] ?? 0),
            self::int($totals['bytes'] ?? 0),
            is_string($lastScan) && $lastScan !== '' ? $lastScan : null,
            $filters,
        );
    }

    public function countUnused(): int
    {
        return self::int($this->database->fetchOne('SELECT COUNT(*) FROM data_source_purge_temp WHERE in_cacti = 0'));
    }

    public function findUnused(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->database->fetchAllAssociative(
            self::SELECT . self::FROM . ' WHERE rc.in_cacti = 0 AND rc.id IN (?) ORDER BY rc.id',
            [$ids],
            [ArrayParameterType::INTEGER],
        );
        $files = [];
        foreach ($rows as $row) {
            $file = self::file($row);
            $files[$file->id] = $file;
        }
        return $files;
    }

    public function queue(int $actorId, RrdCleanupAction $action, array $ids): int
    {
        if ($ids === [] || count($ids) > self::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner selection.');
        }
        return $this->write($actorId, 'platform.rrdcleaner.' . $action->operation(), function () use ($action, $ids): int {
            // Only rows the list offered: a file a data source still uses is never queued.
            $rows = $this->database->fetchAllAssociative(
                'SELECT id, name, local_data_id FROM data_source_purge_temp WHERE in_cacti = 0 AND id IN (?) ORDER BY id FOR UPDATE',
                [$ids],
                [ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                // As rrdcleaner.php did: a file already queued keeps its first action.
                $this->database->executeStatement(
                    'INSERT INTO data_source_purge_action (name, local_data_id, action) VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE local_data_id = VALUES(local_data_id)',
                    [$row['name'], self::int($row['local_data_id']), $action->value],
                    [ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
                );
            }
            if ($rows === []) {
                return 0;
            }
            $this->database->executeStatement(
                'DELETE FROM data_source_purge_temp WHERE id IN (?)',
                [array_map(static fn(array $row): int => self::int($row['id']), $rows)],
                [ArrayParameterType::INTEGER],
            );
            return count($rows);
        });
    }

    public function queueAll(int $actorId, RrdCleanupAction $action): int
    {
        return $this->write($actorId, 'platform.rrdcleaner.' . $action->operation() . '_all', function () use ($action): int {
            $this->database->executeStatement(
                'INSERT INTO data_source_purge_action (name, local_data_id, action)
                    SELECT name, local_data_id, ? FROM data_source_purge_temp WHERE in_cacti = 0
                    ON DUPLICATE KEY UPDATE action = VALUES(action)',
                [$action->value],
                [ParameterType::INTEGER],
            );
            return (int) $this->database->executeStatement('DELETE FROM data_source_purge_temp WHERE in_cacti = 0');
        });
    }

    public function replaceScan(int $actorId, iterable $files): int
    {
        $supported = $this->cleanupSupported();
        return $this->write($actorId, 'platform.rrdcleaner.rescan', function () use ($files, $supported): int {
            $this->database->executeStatement('DELETE FROM data_source_purge_temp');
            // A rescan dropped the pending queue too, except where the poller cannot work it.
            if ($supported) {
                $this->database->executeStatement('DELETE FROM data_source_purge_action');
            }
            $this->database->executeStatement(
                "INSERT INTO data_source_purge_temp (local_data_id, data_template_id, name_cache, name, in_cacti)
                    SELECT local_data_id, data_template_id, name_cache, REPLACE(data_source_path, '<path_rra>/', ''), 1
                    FROM data_template_data WHERE local_data_id > 0
                    ON DUPLICATE KEY UPDATE local_data_id = VALUES(local_data_id)",
            );
            $recorded = 0;
            $batch = [];
            foreach ($files as $file) {
                $batch[] = $file;
                if (count($batch) === self::SCAN_BATCH) {
                    $recorded += $this->insertScanned($batch);
                    $batch = [];
                }
            }
            return $recorded + $this->insertScanned($batch);
        });
    }

    /** @param list<RrdFileRecord> $batch */
    private function insertScanned(array $batch): int
    {
        if ($batch === []) {
            return 0;
        }
        $params = [];
        $types = [];
        foreach ($batch as $file) {
            array_push($params, $file->name, $file->bytes, $file->modified);
            array_push($types, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER);
        }
        // Only placeholders are repeated; every value is bound.
        $rows = implode(', ', array_fill(0, count($batch), '(?, ?, FROM_UNIXTIME(?), 0)'));
        $this->database->executeStatement(
            'INSERT INTO data_source_purge_temp (name, size, last_mod, in_cacti) VALUES ' . $rows
                . ' ON DUPLICATE KEY UPDATE size = VALUES(size), last_mod = VALUES(last_mod)',
            $params,
            $types,
        );
        return count($batch);
    }

    /** @param \Closure(): int $work */
    private function write(int $actorId, string $event, \Closure $work): int
    {
        $decision = AuditEvent::DENIED;
        $outcome = AuditEvent::DENIED;
        try {
            if (!$this->cleanupSupported() && $event !== 'platform.rrdcleaner.rescan') {
                throw new RrdCleanupUnsupported();
            }
            PrimaryWriteGuard::prepare($this->database, $this->configuration, self::TABLES, 'RRD Cleaner');
            $this->database->beginTransaction();
            try {
                $this->access->assertCurrent($actorId);
                $decision = AuditEvent::ALLOWED;
                $outcome = AuditEvent::FAILED;
                $count = $work();
                $this->database->commit();
            } catch (\Throwable $error) {
                if ($this->database->isTransactionActive()) {
                    $this->database->rollBack();
                }
                throw $error;
            }
            $outcome = AuditEvent::SUCCEEDED;
            return $count;
        } finally {
            try {
                $this->audit->record(new AuditEvent(bin2hex(random_bytes(16)), $actorId, $event, 'rrdcleaner', 'data_source_purge_action', $decision, $outcome));
            } catch (\Throwable) { /* Audit failure cannot change a confirmed persistence result. */
            }
        }
    }

    private function setting(string $name): mixed
    {
        return $this->database->fetchOne('SELECT value FROM settings WHERE name = ?', [$name]);
    }

    /** @param array<string, mixed> $row */
    private static function file(array $row): RrdCleanerFile
    {
        $template = $row['data_template_name'] ?? null;
        return new RrdCleanerFile(
            self::int($row['id']),
            self::text($row['name']),
            self::text($row['name_cache']),
            self::int($row['local_data_id']),
            self::int($row['data_template_id']),
            is_string($template) && $template !== '' ? $template : null,
            self::text($row['last_mod']),
            self::int($row['size']),
        );
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('The RRD Cleaner tables returned an unexpected row.');
        }
        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
