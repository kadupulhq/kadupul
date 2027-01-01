<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Closure;
use Kadupul\Platform\Contract\ReferenceWriteTransactionRunner;
use PDO;
use PDOStatement;
use RuntimeException;

/** Keeps buffered cache replacement within the current device assignment. */
final class PollerCacheBufferWrite
{
    /**
     * Binds the writer to the transaction runner.
     */
    public function __construct(private readonly ReferenceWriteTransactionRunner $transactions) {}

    /**
     * @param list<int> $ids
     * @param array<int|string, mixed> $items
     * @param Closure(list<int>): void $missingDevice
     */
    public function write(PDO $primary, array $ids, array $items, int $poller, string $prefix, string $suffix, Closure $connect, Closure $unavailable, Closure $missingDevice): ?int
    {
        if ($poller < 1 || $poller > 65535) {
            throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
        }
        $ids = array_values(array_unique($ids));
        $cleanupIds = $ids;
        $identities = [];
        $records = [];
        foreach ($items as $item) {
            if ($item === '' || $item === null || $item === false) {
                continue;
            }
            // Inspect only the identity prefix; plugin fields remain byte-exact.
            if (!is_string($item) || preg_match('/\A\s*\(\s*([0-9]+)\s*,\s*([0-9]+)\s*,\s*([0-9]+)\s*,/', $item, $match) !== 1
                || strlen($match[1]) > 10 || strlen($match[2]) > 5 || strlen($match[3]) > 8
                || (int) $match[1] < 1 || (int) $match[1] > 4294967295 || (int) $match[2] !== $poller
                || (int) $match[3] > 16777215) {
                throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
            }
            $id = (int) $match[1];
            $host = (int) $match[3];
            if (isset($identities[$id]) && $identities[$id] !== $host) {
                throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
            }
            $identities[$id] = $host;
            $records[] = $item;
        }
        foreach ($ids as $id) {
            if ($id < 1 || $id > 4294967295) {
                throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
            }
        }
        $selected = array_values(array_unique(array_merge($ids, array_keys($identities))));
        sort($selected, SORT_NUMERIC);
        $mapping = [];
        $skipped = [];
        if ($selected !== []) {
            $mapping = $this->mapping($primary, $selected, false);
            [$mapping, $skipped] = $this->withoutMissingDevices($primary, $mapping);
            if ($skipped !== []) {
                $skip = array_fill_keys($skipped, true);
                $identities = array_diff_key($identities, $skip);
                $records = array_values(array_filter($records, static function (string $item) use ($skip): bool {
                    return preg_match('/\A\s*\(\s*([0-9]+)\s*,/', $item, $match) === 1 && !isset($skip[(int) $match[1]]);
                }));
                $selected = array_values(array_filter(
                    array_unique(array_merge($ids, array_keys($identities))),
                    static fn(int $id): bool => !isset($skip[$id])
                ));
                sort($selected, SORT_NUMERIC);
            }
        }
        if ($skipped !== []) {
            $missingDevice($skipped);
        }
        if ($selected === []) {
            if ($cleanupIds === []) {
                /** @var ?int */
                return $this->transactions->run($primary, fn(): int => $this->changed($primary), ['settings']);
            }
            /** @var ?int */
            return $this->transactions->run($primary, function () use ($primary, $cleanupIds, $poller, $prefix, $suffix, $connect, $unavailable): int {
                $this->runCleanup($primary, $cleanupIds, [], $poller, $prefix, $suffix, $connect, $unavailable);
                return $this->changed($primary);
            }, ['poller_item', 'settings']);
        }
        /** @var ?int */
        return $this->transactions->run($primary, function () use ($primary, $cleanupIds, $selected, $identities, $records, $mapping, $poller, $prefix, $suffix, $connect, $unavailable): int {
            $hosts = array_values(array_unique(array_filter(array_values($mapping), static fn(int $id): bool => $id > 0)));
            sort($hosts, SORT_NUMERIC);
            $this->lockHosts($primary, $hosts, $poller);
            // Host-first ordering: a changed mapping refuses instead of taking
            // an additional host lock after data-source locks are acquired.
            if ($this->mapping($primary, $selected, true) !== $mapping) {
                throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
            }
            foreach ($mapping as $id => $host) {
                if ($host === 0 && $poller !== 1 || isset($identities[$id]) && $identities[$id] !== $host) {
                    throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
                }
            }
            $this->runCleanup($primary, $cleanupIds, $records, $poller, $prefix, $suffix, $connect, $unavailable, $selected, $mapping, $identities);
            return $this->changed($primary);
        }, ['host', 'data_local', 'poller_item', 'settings']);
    }

    /**
     * @param list<int> $cleanupIds
     * @param list<string> $records
     * @param list<int>|null $selected
     * @param array<int, int>|null $mapping
     * @param array<int, int>|null $identities
     */
    private function runCleanup(PDO $primary, array $cleanupIds, array $records, int $poller, string $prefix, string $suffix, Closure $connect, Closure $unavailable, ?array $selected = null, ?array $mapping = null, ?array $identities = null): void
    {
        $statements = $this->statements($cleanupIds, $records, $poller, $prefix, $suffix);
        $apply = function (PDO $connection) use ($statements, $selected, $cleanupIds, $mapping, $identities, $poller): void {
            foreach ($statements as [$sql, $parameters]) {
                $this->execute($connection, $sql, $parameters);
            }
            if ($selected !== null && $mapping !== null && $identities !== null) {
                $this->confirmCache($connection, $selected, $cleanupIds, $mapping, $identities, $poller);
            }
        };
        $remote = $poller > 1 ? $connect() : null;
        if ($remote !== null && $remote !== false && !$remote instanceof PDO) {
            throw new RuntimeException('Polling cache update connection could not be confirmed.');
        }
        if ($remote instanceof PDO && $remote !== $primary) {
            $hosts = $mapping === null ? [] : array_values(array_unique(array_filter(array_values($mapping), static fn(int $id): bool => $id > 0)));
            sort($hosts, SORT_NUMERIC);
            $this->transactions->run($remote, function () use ($primary, $remote, $hosts, $poller, $apply): bool {
                if ($hosts !== []) {
                    $this->lockHosts($remote, $hosts, $poller);
                }
                $apply($primary);
                $apply($remote);
                return true;
            }, ['host', 'poller_item']);
        } else {
            if ($poller > 1 && !$remote instanceof PDO) {
                $unavailable();
            }
            $apply($primary);
        }
    }

    /**
     * Records the current time as the last polling cache change and confirms the stored value.
     *
     * @return int The timestamp that was stored.
     * @throws RuntimeException When the stored value cannot be confirmed.
     */
    private function changed(PDO $primary): int
    {
        $changed = time();
        $this->execute($primary, 'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', ['time_last_change_poller_item', $changed]);
        $stored = $this->rows($primary, 'SELECT value FROM settings WHERE name = ? FOR UPDATE', ['time_last_change_poller_item']);
        if (count($stored) !== 1 || !is_scalar($stored[0]['value'] ?? null) || (string) $stored[0]['value'] !== (string) $changed) {
            throw new RuntimeException('Polling cache timestamp could not be confirmed.');
        }
        return $changed;
    }

    /**
     * @param list<int> $selected
     * @param list<int> $cleanup
     * @param array<int, int> $mapping
     * @param array<int, int> $identities
     */
    private function confirmCache(PDO $database, array $selected, array $cleanup, array $mapping, array $identities, int $poller): void
    {
        $found = [];
        $cleaned = array_fill_keys($cleanup, true);
        foreach (array_chunk($selected, 500) as $chunk) {
            $rows = $this->rows($database, 'SELECT local_data_id, host_id, present FROM poller_item WHERE poller_id = ? AND local_data_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY local_data_id, rrd_name FOR UPDATE', array_merge([$poller], $chunk));
            foreach ($rows as $row) {
                $id = is_scalar($row['local_data_id'] ?? null) ? (int) $row['local_data_id'] : 0;
                $hostId = is_scalar($row['host_id'] ?? null) ? (string) $row['host_id'] : '';
                $present = is_scalar($row['present'] ?? null) ? (string) $row['present'] : '';
                if (!in_array($id, $chunk, true) || $hostId !== (string) $mapping[$id]
                    || isset($cleaned[$id]) && (!isset($identities[$id]) || $present !== '1')) {
                    throw new RuntimeException('Polling cache stored ownership could not be confirmed.');
                }
                if (isset($identities[$id]) && $present === '1') {
                    $found[$id] = true;
                }
            }
        }
        foreach ($identities as $id => $host) {
            if (!isset($found[$id])) {
                throw new RuntimeException('Polling cache stored ownership could not be confirmed.');
            }
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    private function mapping(PDO $database, array $ids, bool $lock): array
    {
        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->rows($database, 'SELECT id, host_id FROM data_local WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id' . ($lock ? ' FOR UPDATE' : ''), $chunk);
            foreach ($rows as $row) {
                $id = is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0;
                $hostRaw = is_scalar($row['host_id'] ?? null) ? (string) $row['host_id'] : '';
                if (!in_array($id, $chunk, true) || isset($result[$id]) || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $hostRaw) !== 1 || (int) $hostRaw > 16777215) {
                    throw new RuntimeException('Polling cache source identity could not be confirmed.');
                }
                $result[$id] = (int) $hostRaw;
            }
        }
        ksort($result, SORT_NUMERIC);
        if (array_keys($result) !== $ids) {
            throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
        }
        return $result;
    }

    /**
     * @param array<int, int> $mapping
     * @return array{array<int, int>, list<int>}
     */
    private function withoutMissingDevices(PDO $database, array $mapping): array
    {
        $hosts = array_values(array_unique(array_filter(array_values($mapping), static fn(int $id): bool => $id > 0)));
        if ($hosts === []) {
            return [$mapping, []];
        }
        $present = [];
        foreach (array_chunk($hosts, 500) as $chunk) {
            foreach ($this->rows($database, 'SELECT id FROM host WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id', $chunk) as $row) {
                $id = is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0;
                if (in_array($id, $chunk, true)) {
                    $present[$id] = true;
                }
            }
        }
        $kept = [];
        $skipped = [];
        foreach ($mapping as $localDataId => $hostId) {
            if ($hostId > 0 && !isset($present[$hostId])) {
                $skipped[] = $localDataId;
                continue;
            }
            $kept[$localDataId] = $hostId;
        }
        sort($skipped, SORT_NUMERIC);
        return [$kept, $skipped];
    }

    /** @param list<int> $hosts */
    private function lockHosts(PDO $database, array $hosts, int $poller): void
    {
        foreach (array_chunk($hosts, 500) as $chunk) {
            $rows = $this->rows($database, 'SELECT id, poller_id, deleted FROM host WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id FOR UPDATE', $chunk);
            $found = [];
            foreach ($rows as $row) {
                $id = is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0;
                $pollerId = is_scalar($row['poller_id'] ?? null) ? (string) $row['poller_id'] : '';
                if (!in_array($id, $chunk, true) || isset($found[$id]) || $pollerId !== (string) $poller || ($row['deleted'] ?? null) !== '') {
                    throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
                }
                $found[$id] = true;
            }
            if (array_keys($found) !== $chunk) {
                throw new RuntimeException('Polling cache update could not be confirmed. Rebuild the cache.');
            }
        }
    }

    /**
     * @param list<int> $ids
     * @param list<string> $records
     * @return list<array{string, list<int>}>
     */
    private function statements(array $ids, array $records, int $poller, string $prefix, string $suffix): array
    {
        $statements = [];
        $selection = implode(', ', $ids);
        if ($selection !== '') {
            $statements[] = ["UPDATE poller_item SET present = 0 WHERE poller_id = ? AND local_data_id IN ($selection)", [$poller]];
        }
        $buffer = '';
        $length = 0;
        foreach ($records as $record) {
            $buffer .= ($buffer === '' ? ' ' : ', ') . $record;
            $length += strlen($record);
            if (strlen($prefix) + strlen($suffix) + $length > 256000 - 1024) {
                $statements[] = [$prefix . $buffer . $suffix, []];
                $buffer = '';
                $length = 0;
            }
        }
        if ($buffer !== '') {
            $statements[] = [$prefix . $buffer . $suffix, []];
        }
        if ($selection !== '') {
            $statements[] = ["DELETE FROM poller_item WHERE present = 0 AND poller_id = ? AND local_data_id IN ($selection)", [$poller]];
        }
        return $statements;
    }

    /**
     * Prepares and runs a statement, and fails when any step cannot be confirmed.
     *
     * @param array<int|string, mixed> $parameters Map from int|string to mixed.
     * @throws RuntimeException When preparing or running the statement fails.
     */
    private function execute(PDO $database, string $sql, array $parameters): PDOStatement
    {
        $query = $database->prepare($sql);
        if (!$query instanceof PDOStatement || $database->errorCode() !== '00000' || !$query->execute($parameters) || $query->errorCode() !== '00000') {
            throw new RuntimeException('Polling cache database operation could not be confirmed.');
        }
        return $query;
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    private function rows(PDO $database, string $sql, array $parameters): array
    {
        return ConfirmedRows::of($this->execute($database, $sql, $parameters), 'Polling cache database read could not be confirmed.');
    }
}