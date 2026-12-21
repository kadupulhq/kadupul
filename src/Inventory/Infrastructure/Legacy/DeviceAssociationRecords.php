<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\DeviceAssociations;
use PDO;

/**
 * Reads a device's current associations and the list of targets that can be associated.
 */
final class DeviceAssociationRecords
{
    /**
     * Builds the association snapshot for one device row.
     *
     * @param array<string, mixed> $row The device's id, description, site, collector, template and SNMP version.
     * @param string $kind Either "graph" or "query".
     * @param bool $lock Whether to lock the association rows for update.
     * @throws \InvalidArgumentException When $kind is unknown.
     * @throws \RuntimeException When the rows cannot be read.
     */
    public function snapshot(PDO $db, array $row, string $kind, bool $lock = false): DeviceAssociations
    {
        $deviceId = self::int($row['id'] ?? 0);
        if ($kind === 'query') {
            $sql = ("SELECT hq.snmp_query_id, COALESCE(sq.name, '') AS name, hq.reindex_method FROM host_snmp_query hq LEFT JOIN snmp_query sq ON sq.id = hq.snmp_query_id WHERE hq.host_id = ? ORDER BY hq.snmp_query_id" . ($lock ? ' FOR UPDATE' : ''));
            $rows = $this->read($db, $sql, [$deviceId], PDO::FETCH_ASSOC);
            $items = $methods = [];
            foreach ($rows as $item) {
                if (!is_array($item)) {
                    throw new \RuntimeException('Association snapshot unavailable');
                }
                $queryId = self::int($item['snmp_query_id'] ?? 0);
                $items[$queryId] = self::string($item['name'] ?? '');
                $methods[$queryId] = self::int($item['reindex_method'] ?? 0);
            }
            return new DeviceAssociations($deviceId, self::string($row['description'] ?? ''), self::int($row['site_id'] ?? 0), self::int($row['poller_id'] ?? 0), self::int($row['host_template_id'] ?? 0), $items, $methods, $kind, self::int($row['snmp_version'] ?? 0));
        }
        if ($kind !== 'graph') {
            throw new \InvalidArgumentException('Invalid association kind.');
        }
        $sql = ("SELECT hg.graph_template_id, COALESCE(gt.name, '') AS name FROM host_graph hg LEFT JOIN graph_templates gt ON gt.id = hg.graph_template_id WHERE hg.host_id = ? ORDER BY hg.graph_template_id" . ($lock ? ' FOR UPDATE' : ''));
        $items = $this->pairs($this->read($db, $sql, [$deviceId], PDO::FETCH_KEY_PAIR));
        return new DeviceAssociations($deviceId, self::string($row['description'] ?? ''), self::int($row['site_id'] ?? 0), self::int($row['poller_id'] ?? 0), self::int($row['host_template_id'] ?? 0), $items, [], 'graph', self::int($row['snmp_version'] ?? 0));
    }
    /**
     * Lists the graph templates or data queries that can be associated, with names keyed by id.
     * Graph templates owned by data queries are left out because they are attached through the query. Data queries that need SNMP are left out when $snmpVersion is 0.
     *
     * @param bool $lock Whether to lock the rows in share mode.
     * @return array<int, string> Map from int to string.
     * @throws \InvalidArgumentException When $kind is unknown.
     */
    public function available(PDO $db, string $kind, bool $lock = false, int $snmpVersion = 0): array
    {
        if ($kind === 'query') {
            return $this->pairs($this->read($db, "SELECT id, COALESCE(name, '') AS name FROM snmp_query WHERE id > 0" . ($snmpVersion === 0 ? " AND data_input_id <> 2" : "") . " ORDER BY id" . ($lock ? ' LOCK IN SHARE MODE' : ''), [], PDO::FETCH_KEY_PAIR));
        }
        if ($kind !== 'graph') {
            throw new \InvalidArgumentException('Invalid association kind.');
        }
        // Preserve the legacy catalog: query-owned templates are attached via data queries.
        return $this->pairs($this->read($db, "SELECT DISTINCT gt.id, gt.name FROM graph_templates gt LEFT JOIN snmp_query_graph sqg ON sqg.graph_template_id = gt.id INNER JOIN graph_templates_item gti ON gti.graph_template_id = gt.id INNER JOIN data_template_rrd dtr ON gti.task_item_id = dtr.id INNER JOIN data_template_data dtd ON dtd.data_template_id = dtr.data_template_id WHERE sqg.name IS NULL AND gti.local_graph_id = 0 AND dtr.local_data_id = 0 ORDER BY gt.id" . ($lock ? ' LOCK IN SHARE MODE' : ''), [], PDO::FETCH_KEY_PAIR));
    }
    /**
     * Runs a read query and fails closed when it cannot be completed.
     *
     * @param array<int|string, mixed> $parameters Map from int|string to mixed.
     * @param int $mode A PDO fetch mode.
     * @return array<int|string, mixed> Map from int|string to mixed.
     * @throws \RuntimeException When the query fails.
     */
    private function read(PDO $db, string $sql, array $parameters, int $mode): array
    {
        $query = $db->prepare($sql);
        if (!$query instanceof \PDOStatement || !$query->execute($parameters)) {
            throw new \RuntimeException('Association snapshot unavailable');
        }
        $rows = $query->fetchAll($mode);
        if ($query->errorCode() !== '00000') {
            throw new \RuntimeException('Association snapshot unavailable');
        }
        return $rows;
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return array<int, string>
     */
    private function pairs(array $rows): array
    {
        $items = [];
        foreach ($rows as $id => $name) {
            $items[(int) $id] = self::string($name);
        }
        return $items;
    }

    private static function int(mixed $value): int
    {
        return is_scalar($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

}
