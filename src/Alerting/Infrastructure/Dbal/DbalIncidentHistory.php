<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Alerting\Application\HistoryPruneReport;
use Kadupul\Alerting\Application\Port\IncidentHistory;
use Kadupul\Alerting\Domain\HistoryRetention;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Lock only ended incidents, then their notification ranges; active incidents are never locked. */
#[AsAlias(IncidentHistory::class)]
final readonly class DbalIncidentHistory implements IncidentHistory
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
        private LegacyConfiguration $configuration,
    ) {}

    public function prune(HistoryRetention $retention, bool $execute): HistoryPruneReport
    {
        if (($this->configuration->values()['collector_id'] ?? null) !== 1) {
            throw new \RuntimeException('Alert history maintenance requires the primary collector.');
        }
        if ($this->database->isTransactionActive()) {
            throw new \RuntimeException('Alert history maintenance requires its own transaction.');
        }
        $mysql = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if ($mysql) {
            // Next-key locks prevent inserts into the selected notification ranges.
            $this->database->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $this->database->transactional(function () use ($retention, $execute, $mysql): HistoryPruneReport {
            if ($mysql) {
                foreach (['alert_incident', 'alert_notification'] as $table) {
                    // Keep metadata locks until commit so DDL cannot change an engine after this check.
                    $this->database->fetchFirstColumn('SELECT id FROM ' . $this->database->quoteSingleIdentifier($table) . ' LIMIT 0');
                    // SHOW CREATE sees temporary shadows on the actual mutation session.
                    $ddl = $this->database->fetchNumeric('SHOW CREATE TABLE ' . $this->database->quoteSingleIdentifier($table));
                    if ($ddl === false || !is_string($ddl[1] ?? null) || preg_match('/^CREATE TEMPORARY TABLE\b/i', $ddl[1]) === 1
                        || preg_match('/\n\) ENGINE=InnoDB\b/i', $ddl[1]) !== 1) {
                        throw new \RuntimeException('Alert history maintenance requires transactional tables.');
                    }
                }
            }
            $columns = 'SELECT id, status, active_rule_id, opened_at, ended_at, acknowledged_at FROM alert_incident';
            // The page read takes no locks: active incidents are updated by the evaluator in
            // active_rule_id order, so locking them here in id order could deadlock with it.
            $rows = $this->database->fetchAllAssociative(
                $columns . ' WHERE id > ? ORDER BY id LIMIT ?',
                [$retention->afterId, $retention->limit],
                [ParameterType::INTEGER, ParameterType::INTEGER],
            );
            if ($rows === []) {
                return new HistoryPruneReport(0, 0, 0, $retention->afterId);
            }
            $ids = array_map(static fn(array $row): int => StoredValue::int($row['id'], 'alert_incident', 'id'), $rows);
            $eligible = $this->eligibleIncidents($rows, $retention);
            $lock = '';
            $locked = false;
            if ($execute && $eligible !== []) {
                $locked = true;
                $lock = RowLock::forUpdate($this->database);
                // Every incident writer filters on a non-null active_rule_id, so locking only ended
                // rows conflicts with no writer. Recheck them under the lock, then lock their
                // notification ranges; no writer adds a notification to an ended incident.
                $eligible = $this->eligibleIncidents($this->database->fetchAllAssociative(
                    // PRIMARY keeps the locks on the candidate rows, never on an active_rule_id range.
                    $columns . ($mysql ? ' FORCE INDEX (PRIMARY)' : '') . ' WHERE id IN (?) AND status IN (?) AND active_rule_id IS NULL ORDER BY id' . $lock,
                    [array_keys($eligible), [IncidentStatus::Closed->value, IncidentStatus::Orphaned->value]],
                    [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
                ), $retention);
            }
            // An execute with no candidates deletes nothing, so it needs no notification read.
            $targets = match (true) {
                $locked => array_keys($eligible),
                $execute => [],
                default => $ids,
            };
            $notifications = $targets === [] ? [] : $this->database->fetchAllAssociative(
                'SELECT id, incident_id, status, queued_at, next_attempt_at, sent_at FROM alert_notification'
                . ($mysql ? ' FORCE INDEX (incident_id)' : '')
                . ' WHERE incident_id IN (?) ORDER BY incident_id, id LIMIT ?' . $lock,
                [$targets, HistoryRetention::MAX_NOTIFICATIONS + 1],
                [ArrayParameterType::INTEGER, ParameterType::INTEGER],
            );
            if (count($notifications) > HistoryRetention::MAX_NOTIFICATIONS) {
                throw new \RuntimeException('Alert history page exceeds 1000 notifications; reduce --limit.');
            }
            $counts = [];
            foreach ($notifications as $row) {
                $id = StoredValue::int($row['incident_id'], 'alert_notification', 'incident_id');
                $counts[$id] = ($counts[$id] ?? 0) + 1;
                $queued = StoredValue::int($row['queued_at'], 'alert_notification', 'queued_at');
                $next = StoredValue::int($row['next_attempt_at'], 'alert_notification', 'next_attempt_at');
                $sent = StoredValue::nullableInt($row['sent_at'], 'alert_notification', 'sent_at');
                if (!is_string($row['status']) || !$retention->canRemoveNotification($row['status'], $queued, $next, $sent)) {
                    unset($eligible[$id]);
                }
            }
            $deleteIds = array_keys($eligible);
            $notificationCount = array_sum(array_intersect_key($counts, $eligible));
            if ($execute && $deleteIds !== []) {
                $deletedNotifications = (int) $this->database->executeStatement('DELETE FROM alert_notification WHERE incident_id IN (?)', [$deleteIds], [ArrayParameterType::INTEGER]);
                $deletedIncidents = (int) $this->database->executeStatement('DELETE FROM alert_incident WHERE id IN (?)', [$deleteIds], [ArrayParameterType::INTEGER]);
                if ($deletedNotifications !== $notificationCount || $deletedIncidents !== count($deleteIds)) {
                    throw new \RuntimeException('Alert history changed during cleanup.');
                }
            }

            return new HistoryPruneReport(count($rows), count($deleteIds), $notificationCount, max($ids));
        });
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, true>
     */
    private function eligibleIncidents(array $rows, HistoryRetention $retention): array
    {
        $eligible = [];
        foreach ($rows as $row) {
            $id = StoredValue::int($row['id'], 'alert_incident', 'id');
            $ended = StoredValue::nullableInt($row['ended_at'], 'alert_incident', 'ended_at');
            $opened = StoredValue::int($row['opened_at'], 'alert_incident', 'opened_at');
            $acknowledged = StoredValue::nullableInt($row['acknowledged_at'], 'alert_incident', 'acknowledged_at');
            $active = StoredValue::nullableInt($row['active_rule_id'], 'alert_incident', 'active_rule_id');
            if (is_string($row['status']) && $retention->canRemoveIncident($row['status'], $active, $opened, $ended, $acknowledged)) {
                $eligible[$id] = true;
            }
        }

        return $eligible;
    }
}
