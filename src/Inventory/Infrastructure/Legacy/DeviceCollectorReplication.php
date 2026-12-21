<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\DeviceRemoval;
use PDO;

/** Verifies the legacy transfer inside the isolated worker; never exports row data. */
final class DeviceCollectorReplication
{
    /**
     * Checks that the target collector holds the same rows for the device as the primary.
     * Only columns present on both ends are compared, and values that pollers update continuously (status and timing observations) are ignored.
     *
     * @param PDO $primary The primary database connection.
     * @param PDO $target The collector's connection.
     * @throws \RuntimeException When a required identity column is missing or the rows differ.
     */
    public function verifyTarget(PDO $primary, PDO $target, int $deviceId): void
    {
        $queries = [
            'host' => 'id = ?',
            'host_graph' => 'host_id = ?',
            'host_snmp_query' => 'host_id = ?',
            'host_snmp_cache' => 'host_id = ?',
            'poller_item' => 'host_id = ?',
            'poller_reindex' => 'host_id = ?',
            'data_local' => 'host_id = ?',
            'graph_local' => 'host_id = ?',
            'data_template_data' => 'local_data_id IN (SELECT id FROM data_local WHERE host_id = ?)',
            'data_template_rrd' => 'local_data_id IN (SELECT id FROM data_local WHERE host_id = ?)',
            'graph_templates_item' => 'local_graph_id IN (SELECT id FROM graph_local WHERE host_id = ?)',
            'data_input_data' => 'data_template_data_id IN (SELECT id FROM data_template_data WHERE local_data_id IN (SELECT id FROM data_local WHERE host_id = ?))',
        ];
        foreach ($queries as $table => $where) {
            // Match the legacy transfer's schema compatibility: only columns
            // present on both ends are copied. Identity is always mandatory.
            $columns = static function (PDO $db) use ($table): array {
                $statement = $db->query("SHOW COLUMNS FROM $table");
                if ($statement === false) {
                    throw new \RuntimeException('Collector schema lacks required identity');
                }
                $names = [];
                foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $column) {
                    $names[] = is_scalar($column) ? (string) $column : '';
                }
                return $names;
            };
            $common = array_values(array_intersect($columns($primary), $columns($target)));
            $required = match ($table) {
                'host' => ['id', 'poller_id', 'host_template_id', 'hostname', 'disabled', 'deleted'],
                'host_graph' => ['host_id', 'graph_template_id'],
                'host_snmp_query' => ['host_id', 'snmp_query_id'],
                'host_snmp_cache' => ['host_id', 'snmp_query_id', 'field_name', 'snmp_index'],
                'poller_item' => ['host_id', 'poller_id', 'local_data_id', 'rrd_name'],
                'poller_reindex' => ['host_id', 'data_query_id', 'arg1'],
                'data_local' => ['id', 'host_id', 'data_template_id', 'snmp_query_id', 'snmp_index'],
                'graph_local' => ['id', 'host_id', 'graph_template_id', 'snmp_query_id', 'snmp_query_graph_id', 'snmp_index'],
                'data_template_data' => ['id', 'local_data_id', 'local_data_template_data_id', 'data_template_id', 'data_input_id'],
                'data_template_rrd' => ['id', 'local_data_id', 'local_data_template_rrd_id', 'data_template_id', 'data_source_name', 'data_input_field_id'],
                'graph_templates_item' => ['id', 'local_graph_id', 'local_graph_template_item_id', 'graph_template_id', 'task_item_id'],
                'data_input_data' => ['data_template_data_id', 'data_input_field_id'],
            };
            if ($common === [] || array_diff($required, $common) !== []) {
                throw new \RuntimeException('Collector schema lacks required identity');
            }
            foreach ($common as $column) {
                if (preg_match('/\A[a-zA-Z0-9_]+\z/D', $column) !== 1) {
                    throw new \RuntimeException('Unexpected collector column');
                }
            }
            $projection = implode(', ', array_map(static fn(string $column): string => "`$column`", $common));
            $read = static function (PDO $db) use ($table, $where, $deviceId, $projection): array {
                $query = $db->prepare("SELECT $projection FROM $table WHERE $where");
                if (!$query->execute([$deviceId])) {
                    throw new \RuntimeException('Collector replication verification failed');
                }
                $rows = [];
                foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!is_array($row)) {
                        throw new \RuntimeException('Collector replication verification failed');
                    }
                    // Pollers own these observations; they can change immediately
                    // after replication without changing device configuration.
                    $volatile = match ($table) {
                        'host' => ['status', 'status_event_count', 'status_fail_date', 'status_rec_date', 'status_last_error', 'min_time', 'max_time', 'cur_time', 'avg_time', 'polling_time', 'total_polls', 'failed_polls', 'availability', 'last_updated', 'snmp_sysDescr', 'snmp_sysObjectID', 'snmp_sysUpTimeInstance', 'snmp_sysContact', 'snmp_sysName', 'snmp_sysLocation'],
                        'poller_item' => ['rrd_next_step', 'last_updated', 'present'],
                        'host_snmp_cache' => ['last_updated', 'present', 'field_value', 'oid'],
                        'poller_reindex' => ['assert_value', 'present'],
                        default => [],
                    };
                    $row = array_diff_key($row, array_flip($volatile));
                    ksort($row);
                    $rows[] = json_encode(array_map(static fn(mixed $value): ?string => $value === null ? null : (is_scalar($value) ? (string) $value : throw new \RuntimeException('Collector replication verification failed')), $row), JSON_THROW_ON_ERROR);
                }
                sort($rows, SORT_STRING);
                return $rows;
            };
            if ($read($primary) !== $read($target)) {
                throw new \RuntimeException('Collector replication could not be confirmed');
            }
        }
    }

    /**
     * Locks and checks that the device still has exactly the graphs and data sources that were reviewed for removal.
     *
     * @throws \LogicException When no transaction is active.
     * @throws \RuntimeException When the set of graphs or data sources changed.
     */
    public function assertRemovalScope(PDO $source, DeviceRemoval $snapshot): void
    {
        if (!$source->inTransaction()) {
            throw new \LogicException('Collector removal scope requires a transaction');
        }
        $lock = $source->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        foreach (['graph_local' => $snapshot->graphIds, 'data_local' => $snapshot->dataSourceIds] as $table => $expected) {
            $query = $source->prepare("SELECT id FROM $table WHERE host_id = ? ORDER BY id" . $lock);
            if (!$query->execute([$snapshot->device->id]) || self::ints($query->fetchAll(PDO::FETCH_COLUMN)) !== $expected) {
                throw new \RuntimeException('Collector removal scope changed');
            }
        }
    }

    /**
     * Deletes the device's dependent rows (data input values, data template rows and graph items) from a collector and checks that none remain.
     *
     * @throws \RuntimeException When a delete fails or rows remain.
     */
    public function purgeDependents(PDO $source, int $deviceId): void
    {
        foreach ([
            'data_input_data' => 'data_template_data_id IN (SELECT id FROM data_template_data WHERE local_data_id IN (SELECT id FROM data_local WHERE host_id = ?))',
            'data_template_rrd' => 'local_data_id IN (SELECT id FROM data_local WHERE host_id = ?)',
            'data_template_data' => 'local_data_id IN (SELECT id FROM data_local WHERE host_id = ?)',
            'graph_templates_item' => 'local_graph_id IN (SELECT id FROM graph_local WHERE host_id = ?)',
        ] as $table => $where) {
            $delete = $source->prepare("DELETE FROM $table WHERE $where");
            if (!$delete->execute([$deviceId])) {
                throw new \RuntimeException('Previous collector dependent cleanup failed');
            }
            $verify = $source->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            if (!$this->confirmedAbsent($verify, [$deviceId])) {
                throw new \RuntimeException('Previous collector dependents remain');
            }
        }
    }

    /**
     * Capture stable dependent identities, including composite polling keys.
     *
     * @return array<string, list<mixed>>
     */
    public function purgeReviewedDependents(PDO $source, DeviceRemoval $snapshot): array
    {
        if (!$source->inTransaction()) {
            throw new \LogicException('Reviewed collector cleanup requires a transaction');
        }
        $lock = $source->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $templateIds = $rrdIds = $graphItemIds = [];
        if ($snapshot->dataSourceIds !== []) {
            $query = $source->prepare('SELECT id FROM data_template_data WHERE local_data_id IN (SELECT id FROM data_local WHERE host_id = ? AND id IN (' . implode(',', array_fill(0, count($snapshot->dataSourceIds), '?')) . ')) ORDER BY id' . $lock);
            if (!$query->execute([$snapshot->device->id, ...$snapshot->dataSourceIds])) {
                throw new \RuntimeException('Collector dependent scope unavailable');
            }
            $templateIds = self::ints($query->fetchAll(PDO::FETCH_COLUMN));
            $query = $source->prepare('SELECT id FROM data_template_rrd WHERE local_data_id IN (SELECT id FROM data_local WHERE host_id = ? AND id IN (' . implode(',', array_fill(0, count($snapshot->dataSourceIds), '?')) . ')) ORDER BY id' . $lock);
            if (!$query->execute([$snapshot->device->id, ...$snapshot->dataSourceIds])) {
                throw new \RuntimeException('Collector RRD scope unavailable');
            }
            $rrdIds = self::ints($query->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($snapshot->graphIds !== []) {
            $query = $source->prepare('SELECT id FROM graph_templates_item WHERE local_graph_id IN (SELECT id FROM graph_local WHERE host_id = ? AND id IN (' . implode(',', array_fill(0, count($snapshot->graphIds), '?')) . ')) ORDER BY id' . $lock);
            if (!$query->execute([$snapshot->device->id, ...$snapshot->graphIds])) {
                throw new \RuntimeException('Collector graph item scope unavailable');
            }
            $graphItemIds = self::ints($query->fetchAll(PDO::FETCH_COLUMN));
        }
        $inputFields = [];
        if ($templateIds !== []) {
            $query = $source->prepare('SELECT data_template_data_id, data_input_field_id FROM data_input_data WHERE data_template_data_id IN (' . implode(',', array_fill(0, count($templateIds), '?')) . ') ORDER BY data_template_data_id, data_input_field_id' . $lock);
            if (!$query->execute($templateIds)) {
                throw new \RuntimeException('Collector input field scope unavailable');
            }
            $inputFields = self::inputFieldPairs($query->fetchAll(PDO::FETCH_ASSOC));
        }
        $placements = [];
        foreach (['graph_tree_items' => 'tree_items', 'reports_items' => 'report_items', 'poller_item' => 'poller_items'] as $table => $key) {
            $columns = $table === 'poller_item' ? 'local_data_id, rrd_name' : 'id';
            $query = $source->prepare("SELECT $columns FROM $table WHERE host_id = ?" . $lock);
            if ($query === false || !$query->execute([$snapshot->device->id])) {
                throw new \RuntimeException('Collector placement scope unavailable');
            }
            $placementRows = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $placementRow) {
                if (!is_array($placementRow)) {
                    throw new \RuntimeException('Collector placement scope unavailable');
                }
                $placementRows[] = $placementRow;
            }
            $placements[$key] = $placementRows;
            if ($query->errorCode() !== '00000') {
                throw new \RuntimeException('Collector placement scope unavailable');
            }
        }
        $this->assertNoOutsideReferences($source, $snapshot->graphIds, $rrdIds);
        // Delete children while their ownership can still be discovered. The
        // legacy purge removes the parent rows without foreign-key cascades.
        if ($templateIds !== []) {
            $query = $source->prepare('SELECT data_template_data_id, data_input_field_id FROM data_input_data WHERE data_template_data_id IN (' . implode(',', array_fill(0, count($templateIds), '?')) . ') ORDER BY data_template_data_id, data_input_field_id' . $lock);
            if (!$query->execute($templateIds)) {
                throw new \RuntimeException('Collector input field scope unavailable');
            }
            $currentFields = self::inputFieldPairs($query->fetchAll(PDO::FETCH_ASSOC));
            if ($currentFields !== $inputFields) {
                throw new \RuntimeException('Collector input field scope changed');
            }
        }
        foreach ([
            'poller_output' => ['local_data_id IN (SELECT id FROM data_local WHERE host_id = ? AND id IN (%s))', $snapshot->dataSourceIds],
            'poller_output_boost' => ['local_data_id IN (SELECT id FROM data_local WHERE host_id = ? AND id IN (%s))', $snapshot->dataSourceIds],
        ] as $table => [$where, $ids]) {
            if ($ids === []) {
                continue;
            }
            $where = sprintf($where, implode(',', array_fill(0, count($ids), '?')));
            $parameters = [$snapshot->device->id, ...$ids];
            $delete = $source->prepare("DELETE FROM $table WHERE $where");
            if (!$delete->execute($parameters)) {
                throw new \RuntimeException('Previous collector dependent cleanup failed');
            }
            $verify = $source->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            if (!$verify->execute($parameters) || (int) $verify->fetchColumn() !== 0) {
                throw new \RuntimeException('Previous collector dependents remain');
            }
        }
        foreach ([
            'data_template_data' => [$templateIds, 'data_template_data'],
            'data_template_rrd' => [$rrdIds, 'data_template_rrd'],
            'graph_templates_item' => [$graphItemIds, 'graph_templates_item'],
        ] as $table => [$reviewedIds, $identity]) {
            [$where, $parents] = match ($table) {
                'data_template_data', 'data_template_rrd' => ['local_data_id IN (SELECT id FROM data_local WHERE host_id = ? AND id IN (' . implode(',', array_fill(0, count($snapshot->dataSourceIds), '?')) . '))', [$snapshot->device->id, ...$snapshot->dataSourceIds]],
                default => ['local_graph_id IN (SELECT id FROM graph_local WHERE host_id = ? AND id IN (' . implode(',', array_fill(0, count($snapshot->graphIds), '?')) . '))', [$snapshot->device->id, ...$snapshot->graphIds]],
            };
            if ($reviewedIds === []) {
                continue;
            }
            $current = $source->prepare("SELECT id FROM $table WHERE $where ORDER BY id$lock");
            if (!$current->execute($parents) || self::ints($current->fetchAll(PDO::FETCH_COLUMN)) !== $reviewedIds) {
                throw new \RuntimeException('Collector dependent scope changed');
            }
            $delete = $source->prepare("DELETE FROM $table WHERE id IN (" . implode(',', array_fill(0, count($reviewedIds), '?')) . ") AND $where");
            if (!$delete->execute([...$reviewedIds, ...$parents])) {
                throw new \RuntimeException('Previous collector dependent cleanup failed');
            }
        }
        foreach ($inputFields as $field) {
            $delete = $source->prepare('DELETE FROM data_input_data WHERE data_template_data_id = ? AND data_input_field_id = ?');
            if (!$delete->execute([$field['data_template_data_id'], $field['data_input_field_id']]) || $delete->rowCount() !== 1) {
                throw new \RuntimeException('Previous collector input field cleanup failed');
            }
        }
        return ['templates' => $templateIds, 'rrds' => $rrdIds, 'graph_items' => $graphItemIds] + $placements;
    }

    /**
     * Checks that a collector no longer holds the device or any data reviewed for it.
     *
     * @param ?DeviceRemoval $snapshot The reviewed graphs and data sources that must also be gone; null checks only the device's own rows.
     * @param array<string, mixed> $reviewedDependents Reviewed dependent ids, such as "templates" for data input rows.
     * @throws \RuntimeException When anything remains or its absence cannot be confirmed.
     */
    public function verifyPurged(PDO $source, int $deviceId, ?DeviceRemoval $snapshot = null, array $reviewedDependents = []): void
    {
        $lock = $source->inTransaction() && $source->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        foreach (['host' => 'id', 'host_graph' => 'host_id', 'host_snmp_query' => 'host_id', 'host_snmp_cache' => 'host_id', 'poller_item' => 'host_id', 'poller_reindex' => 'host_id', 'graph_tree_items' => 'host_id', 'reports_items' => 'host_id', 'data_local' => 'host_id', 'graph_local' => 'host_id'] as $table => $column) {
            $query = $source->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?" . $lock);
            if (!$this->confirmedAbsent($query, [$deviceId])) {
                throw new \RuntimeException('Previous collector cleanup could not be confirmed');
            }
        }
        if ($snapshot !== null) {
            foreach (['graph_local' => $snapshot->graphIds, 'data_local' => $snapshot->dataSourceIds] as $table => $ids) {
                if ($ids === []) {
                    continue;
                }
                $query = $source->prepare("SELECT COUNT(*) FROM $table WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')' . $lock);
                if (!$this->confirmedAbsent($query, $ids)) {
                    throw new \RuntimeException('Reviewed collector association remains');
                }
            }
        }
        $reviewedTemplates = is_array($reviewedDependents['templates'] ?? null) ? self::ints($reviewedDependents['templates']) : [];
        $reviewedRrds = is_array($reviewedDependents['rrds'] ?? null) ? self::ints($reviewedDependents['rrds']) : [];
        $reviewedGraphItems = is_array($reviewedDependents['graph_items'] ?? null) ? self::ints($reviewedDependents['graph_items']) : [];
        if ($snapshot !== null) {
            foreach ([
                'poller_output' => ['local_data_id', $snapshot->dataSourceIds],
                'poller_output_boost' => ['local_data_id', $snapshot->dataSourceIds],
                'data_template_data' => ['local_data_id', $snapshot->dataSourceIds],
                'data_template_rrd' => ['local_data_id', $snapshot->dataSourceIds],
                'graph_templates_item' => ['local_graph_id', $snapshot->graphIds],
                'data_input_data' => ['data_template_data_id', $reviewedTemplates],
            ] as $table => [$column, $ids]) {
                if ($ids === []) {
                    continue;
                }
                // Parents have already been removed: do not rediscover ownership
                // through joins that would hide newly inserted orphan children.
                $query = $source->prepare("SELECT COUNT(*) FROM $table WHERE $column IN (" . implode(',', array_fill(0, count($ids), '?')) . ')' . $lock);
                if (!$this->confirmedAbsent($query, $ids)) {
                    throw new \RuntimeException('Reviewed collector dependents remain');
                }
            }
        }
        if ($snapshot !== null) {
            foreach (['data_template_data' => $reviewedTemplates, 'data_template_rrd' => $reviewedRrds, 'graph_templates_item' => $reviewedGraphItems] as $table => $ids) {
                if ($ids === []) {
                    continue;
                }
                $query = $source->prepare("SELECT COUNT(*) FROM $table WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')' . $lock);
                if (!$this->confirmedAbsent($query, $ids)) {
                    throw new \RuntimeException('Reviewed collector dependent identity remains');
                }
            }
            foreach (['graph_tree_items' => 'tree_items', 'reports_items' => 'report_items', 'poller_item' => 'poller_items'] as $table => $key) {
                $identities = is_array($reviewedDependents[$key] ?? null) ? $reviewedDependents[$key] : [];
                foreach ($identities as $identity) {
                    if (!is_array($identity)) {
                        throw new \RuntimeException('Reviewed collector placement identity remains');
                    }
                    $where = $table === 'poller_item' ? 'local_data_id = ? AND rrd_name = ?' : 'id = ?';
                    $parameters = $table === 'poller_item' ? [$identity['local_data_id'] ?? null, $identity['rrd_name'] ?? null] : [$identity['id'] ?? null];
                    $query = $source->prepare("SELECT COUNT(*) FROM $table WHERE $where" . $lock);
                    if (!$this->confirmedAbsent($query, $parameters)) {
                        throw new \RuntimeException('Reviewed collector placement identity remains');
                    }
                }
            }
            $this->assertNoOutsideReferences($source, $snapshot->graphIds, $reviewedRrds);
        }
        $query = $source->prepare("SELECT COUNT(*) FROM poller_command WHERE SUBSTRING_INDEX(command, ':', 1) = ?" . $lock);
        if (!$this->confirmedAbsent($query, [(string) $deviceId])) {
            throw new \RuntimeException('Previous collector commands remain');
        }
    }
    /**
     * Runs a count query and returns true only when it succeeds and counts zero rows.
     *
     * @param array<int|string, mixed> $parameters Map from int|string to mixed.
     */
    private function confirmedAbsent(\PDOStatement|false $query, array $parameters): bool
    {
        if ($query === false || !$query->execute($parameters) || $query->errorCode() !== "00000") {
            return false;
        }
        return $this->fetchedZero($query);
    }

    private function fetchedZero(\PDOStatement $query): bool
    {
        $count = $query->fetchColumn();
        return ($count === 0 || $count === "0") && $query->errorCode() === "00000";
    }

    /**
     * Checks that no graph outside the reviewed set uses the given data source items.
     *
     * @param array<int|string, int> $graphIds Reviewed graph ids.
     * @param list<int> $rrdIds Data source item ids to check.
     * @throws \RuntimeException When an unreviewed graph references them.
     */
    private function assertNoOutsideReferences(PDO $source, array $graphIds, array $rrdIds): void
    {
        if ($rrdIds === []) {
            return;
        }
        $lock = $source->inTransaction() && $source->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $joinedGraphs = implode(',', array_map(intval(...), $graphIds));
        $graphs = $joinedGraphs !== '' && $joinedGraphs !== '0' ? $joinedGraphs : '-1';
        $query = $source->prepare('SELECT COUNT(*) FROM graph_templates_item WHERE task_item_id IN (' . implode(',', array_fill(0, count($rrdIds), '?')) . ") AND local_graph_id NOT IN ($graphs)" . $lock);
        if (!$query->execute($rrdIds) || ($count = $query->fetchColumn()) === false || (int) $count !== 0) {
            throw new \RuntimeException('Collector data is shared with an unreviewed graph');
        }
    }

    /**
     * @param array<int|string, mixed> $values
     * @return list<int>
     */
    private static function ints(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            $result[] = is_scalar($value) ? (int) $value : 0;
        }
        return $result;
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return list<array{data_template_data_id: int, data_input_field_id: int}>
     */
    private static function inputFieldPairs(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Collector input field scope unavailable');
            }
            $pairs[] = [
                'data_template_data_id' => is_scalar($row['data_template_data_id'] ?? null) ? (int) $row['data_template_data_id'] : 0,
                'data_input_field_id' => is_scalar($row['data_input_field_id'] ?? null) ? (int) $row['data_input_field_id'] : 0,
            ];
        }
        usort($pairs, static fn(array $left, array $right): int => [$left['data_template_data_id'], $left['data_input_field_id']] <=> [$right['data_template_data_id'], $right['data_input_field_id']]);
        return $pairs;
    }

}
