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
use Throwable;

/** Serialize queued cleanup with returning device assignments on both servers. */
final class QueuedCollectorPurge
{
    /**
     * Binds the purge to the transaction runner.
     */
    public function __construct(private readonly ReferenceWriteTransactionRunner $transactions) {}

    /**
     * Returns the connection to the authoritative primary database for the current collector configuration.
     * The primary itself uses its own session; an online collector uses the connection supplied for the primary.
     *
     * @param array<int|string, mixed> $configuration Collector id ("poller_id") and connection state.
     * @param array<int|string, mixed> $sessions Open connections keyed by $key.
     * @throws RuntimeException When no usable connection exists.
     */
    public static function primary(array $configuration, array $sessions, string $key, mixed $onlinePrimary): PDO
    {
        $pollerId = $configuration['poller_id'] ?? null;
        if ($pollerId === 1 || $pollerId === '1') {
            $connection = $sessions[$key] ?? null;
        } elseif ((is_int($pollerId) || (is_string($pollerId) && is_numeric($pollerId))) && (int) $pollerId > 1 && ($configuration['connection'] ?? null) === 'online') {
            $connection = $onlinePrimary;
        } else {
            throw new RuntimeException('Authoritative collector connection unavailable');
        }
        if (!$connection instanceof PDO) {
            throw new RuntimeException('Authoritative collector connection unavailable');
        }
        return $connection;
    }

    /**
     * Runs one queued purge command for a collector, unless it is stale.
     * Returns "changed" when the command is no longer queued as given, "obsolete" when the device has returned to that collector (the command is acknowledged without purging), and "purged" after the collector's data was removed and the command acknowledged. Both servers are locked so a returning device assignment cannot interleave.
     *
     * @param int $collector Collector id, 2 to 65535.
     * @param array<string, mixed> $command The queued command row; its action must be the purge action and its command the device id.
     * @param Closure $connect Returns the collector's connection.
     * @param Closure $purge Removes the device from the collector; must return true.
     * @throws RuntimeException When the command or an identity is invalid, or a step cannot be confirmed.
     */
    public function run(PDO $primary, int $collector, array $command, Closure $connect, Closure $purge): string
    {
        if ($collector < 2 || $collector > 65535 || !is_string($command['command'] ?? null)
            || preg_match('/\A[1-9][0-9]*\z/D', $command['command']) !== 1
            || strlen($command['command']) > 8 || (int) $command['command'] > 16777215) {
            throw new RuntimeException('Invalid queued collector identity');
        }
        $this->command($command);
        $action = $command['action'] ?? null;
        if (!defined('POLLER_COMMAND_PURGE') || !is_scalar($action) || (string) $action !== (string) constant('POLLER_COMMAND_PURGE')) {
            throw new RuntimeException('Queued command is not a purge');
        }
        $id = (int) $command['command'];

        /** @var string */
        return $this->session($primary, function () use ($primary, $collector, $command, $id, $connect, $purge): string {
            /** @var string */
            return $this->transactions->run($primary, function () use ($primary, $collector, $command, $id, $connect, $purge): string {
                $host = $this->rows($primary, 'SELECT id, poller_id, deleted FROM host WHERE id = ? FOR UPDATE', [$id]);
                if (count($host) > 1) {
                    throw new RuntimeException('Primary device identity unavailable');
                }
                $hostPoller = 0;
                if ($host !== []) {
                    $hostId = is_scalar($host[0]['id'] ?? null) ? (string) $host[0]['id'] : '';
                    $hostPollerRaw = is_scalar($host[0]['poller_id'] ?? null) ? (string) $host[0]['poller_id'] : '';
                    if ($hostId !== (string) $id || !is_string($host[0]['deleted'] ?? null)
                        || preg_match('/\A[1-9][0-9]*\z/D', $hostPollerRaw) !== 1 || (int) $hostPollerRaw > 65535) {
                        throw new RuntimeException('Primary collector identity unavailable');
                    }
                    $hostPoller = (int) $hostPollerRaw;
                }
                $queued = $this->rows($primary, 'SELECT action, command, time, last_updated FROM poller_command WHERE poller_id = ? AND action = ? AND BINARY command = BINARY ? FOR UPDATE', [$collector, $command['action'], $command['command']]);
                if ($queued === [] || count($queued) === 1 && !$this->sameCommand($queued[0], $command)) {
                    return 'changed';
                }
                if (count($queued) !== 1) {
                    throw new RuntimeException('Queued collector identity unavailable');
                }
                if ($host !== [] && $host[0]['deleted'] === '' && $hostPoller === $collector) {
                    $this->acknowledge($primary, $collector, $command);
                    return 'obsolete';
                }
                $remote = $connect();
                if (!$remote instanceof PDO || $remote === $primary) {
                    throw new RuntimeException('Collector connection unavailable');
                }
                $this->session($remote, function () use ($remote, $id, $purge): void {
                    $this->transactions->run($remote, function () use ($remote, $id, $purge): bool {
                        // The missing-row next-key lock also serializes a returning INSERT.
                        $this->rows($remote, 'SELECT id FROM host WHERE id = ? FOR UPDATE', [$id]);
                        if ($purge($remote, $id) !== true || !$remote->inTransaction()) {
                            throw new RuntimeException('Collector purge could not be confirmed');
                        }
                        return true;
                    }, ['host', 'host_graph', 'host_snmp_query', 'host_snmp_cache', 'poller_item', 'poller_reindex', 'graph_tree_items', 'reports_items', 'poller_command', 'data_local', 'graph_local', 'data_input_data', 'data_template_rrd', 'data_template_data', 'graph_templates_item']);
                });
                if (!$primary->inTransaction()) {
                    throw new RuntimeException('Primary cleanup ownership lost');
                }
                $this->acknowledge($primary, $collector, $command);
                return 'purged';
            }, ['host', 'poller_command']);
        });
    }

    /**
     * Preserve non-PURGE behavior without deleting newer or failed commands.
     *
     * @param array<string, mixed> $command
     */
    public function acknowledge(PDO $connection, int $collector, array $command): void
    {
        $this->command($command);
        $query = $this->execute($connection, 'DELETE FROM poller_command WHERE poller_id = ? AND action = ? AND BINARY command = BINARY ? AND time = ? AND last_updated = ?', [$collector, $command['action'] ?? null, $command['command'] ?? null, $command['time'] ?? null, $command['last_updated'] ?? null]);
        if ($query->rowCount() !== 1) {
            throw new RuntimeException('Queued command acknowledgement changed');
        }
        if ($this->rows($connection, 'SELECT command FROM poller_command WHERE poller_id = ? AND action = ? AND BINARY command = BINARY ? AND time = ? AND last_updated = ?', [$collector, $command['action'] ?? null, $command['command'] ?? null, $command['time'] ?? null, $command['last_updated'] ?? null]) !== []) {
            throw new RuntimeException('Queued command acknowledgement could not be confirmed');
        }
    }

    /**
     * Checks that a queued command row has a valid action and valid timestamps.
     *
     * @param array<string, mixed> $command Map from string to mixed.
     * @throws RuntimeException When it does not.
     */
    private function command(array $command): void
    {
        if (!is_string($command['command'] ?? null) || !(is_int($command['action'] ?? null) || is_string($command['action'] ?? null))
            || preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/D', (string) $command['action']) !== 1 || (int) $command['action'] > 255) {
            throw new RuntimeException('Queued command invalid');
        }
        foreach (['time', 'last_updated'] as $key) {
            if (!is_string($command[$key] ?? null) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $command[$key]) !== 1) {
                throw new RuntimeException('Queued command timestamp invalid');
            }
        }
    }

    /**
     * Returns whether the current queued row matches the expected command in action, command and both timestamps.
     *
     * @param array<string, mixed> $current Map from string to mixed.
     * @param array<string, mixed> $expected Map from string to mixed.
     */
    private function sameCommand(array $current, array $expected): bool
    {
        $currentAction = is_scalar($current['action'] ?? null) ? (string) $current['action'] : '';
        $expectedAction = is_scalar($expected['action'] ?? null) ? (string) $expected['action'] : '';
        return $currentAction === $expectedAction && ($current['command'] ?? null) === ($expected['command'] ?? null)
            && ($current['time'] ?? null) === ($expected['time'] ?? null) && ($current['last_updated'] ?? null) === ($expected['last_updated'] ?? null);
    }

    /**
     * Runs the operation with repeatable-read isolation and 30-second lock waits on the connection, then restores the previous settings.
     * The connection must be MySQL with no open transaction.
     *
     * @return mixed The operation's result.
     * @throws RuntimeException When the session options cannot be set, confirmed or restored.
     */
    private function session(PDO $connection, Closure $operation): mixed
    {
        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $connection->inTransaction()) {
            throw new RuntimeException('Owned collector transaction unavailable');
        }
        $variables = $this->rows($connection, "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation', 'innodb_lock_wait_timeout', 'lock_wait_timeout')", []);
        $options = [];
        foreach ($variables as $row) {
            if (!is_string($row['Variable_name'] ?? null) || !is_string($row['Value'] ?? null)) {
                throw new RuntimeException('Collector session options unavailable');
            }
            $options[strtolower($row['Variable_name'])] = $row['Value'];
        }
        $isolation = $options['transaction_isolation'] ?? $options['tx_isolation'] ?? null;
        $levels = ['READ-UNCOMMITTED', 'READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE'];
        if (!in_array($isolation, $levels, true) || !isset($options['innodb_lock_wait_timeout'], $options['lock_wait_timeout'])
            || !ctype_digit($options['innodb_lock_wait_timeout']) || !ctype_digit($options['lock_wait_timeout'])) {
            throw new RuntimeException('Collector session options unavailable');
        }
        $failure = null;
        try {
            $this->execute($connection, 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ', []);
            $this->execute($connection, 'SET SESSION innodb_lock_wait_timeout = 30', []);
            $this->execute($connection, 'SET SESSION lock_wait_timeout = 30', []);
            $confirmed = $this->rows($connection, "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation', 'innodb_lock_wait_timeout', 'lock_wait_timeout')", []);
            foreach ($confirmed as $row) {
                if (!is_string($row['Variable_name'] ?? null) || !is_string($row['Value'] ?? null)
                    || (in_array(strtolower($row['Variable_name']), ['transaction_isolation', 'tx_isolation'], true) ? $row['Value'] !== 'REPEATABLE-READ' : $row['Value'] !== '30')) {
                    throw new RuntimeException('Collector session options could not be confirmed');
                }
            }
            if (count($confirmed) !== count($variables)) {
                throw new RuntimeException('Collector session options could not be confirmed');
            }
            return $operation();
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $restoreFailure = null;
            foreach (['SET SESSION TRANSACTION ISOLATION LEVEL ' . str_replace('-', ' ', $isolation), 'SET SESSION innodb_lock_wait_timeout = ' . $options['innodb_lock_wait_timeout'], 'SET SESSION lock_wait_timeout = ' . $options['lock_wait_timeout']] as $sql) {
                try {
                    $this->execute($connection, $sql, []);
                } catch (Throwable $error) {
                    $restoreFailure ??= $error;
                }
            }
            try {
                $restored = $this->rows($connection, "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation', 'innodb_lock_wait_timeout', 'lock_wait_timeout')", []);
                $restoredOptions = [];
                foreach ($restored as $row) {
                    if (!is_string($row['Variable_name'] ?? null) || !is_string($row['Value'] ?? null)) {
                        throw new RuntimeException('Collector session restoration could not be confirmed');
                    }
                    $restoredOptions[strtolower($row['Variable_name'])] = $row['Value'];
                }
                if ($restoredOptions !== $options) {
                    throw new RuntimeException('Collector session restoration could not be confirmed');
                }
            } catch (Throwable $error) {
                $restoreFailure ??= $error;
            }
            if ($failure === null && $restoreFailure !== null) {
                throw new RuntimeException('Collector session restoration failed', 0, $restoreFailure);
            }
        }
    }

    /**
     * Prepares and runs a statement, and fails when any step cannot be confirmed.
     *
     * @param array<int|string, mixed> $parameters Map from int|string to mixed.
     * @throws RuntimeException When preparing or running the statement fails.
     */
    private function execute(PDO $connection, string $sql, array $parameters): PDOStatement
    {
        $query = $connection->prepare($sql);
        if ($query === false || !$query->execute($parameters) || $query->errorCode() !== '00000') {
            throw new RuntimeException('Collector command query unavailable');
        }
        return $query;
    }

    /**
     * Runs a query and returns all rows, failing when the read cannot be confirmed.
     *
     * @param array<int|string, mixed> $parameters Map from int|string to mixed.
     * @return list<array<string, mixed>> The rows, each an array keyed by column name.
     * @throws RuntimeException When the query fails.
     */
    private function rows(PDO $connection, string $sql, array $parameters): array
    {
        $query = $this->execute($connection, $sql, $parameters);
        $fetched = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($query->errorCode() !== '00000' || !$this->closeConfirmed($query)) {
            throw new RuntimeException('Collector command read unavailable');
        }
        $rows = [];
        foreach ($fetched as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('Collector command read unavailable');
            }
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }
        return $rows;
    }

    private function closeConfirmed(PDOStatement $query): bool
    {
        return $query->closeCursor() && $query->errorCode() === '00000';
    }
}
