<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\OperationalStatus;
use Kadupul\Navigation\Contract\OperationalView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(OperationalStatus::class)]
final readonly class DbalOperationalStatus implements OperationalStatus
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(OperationalView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid operational sort.');
        }
        $table = $view->parentScreen() === ListScreen::Networks ? 'automation_networks' : 'poller';
        $name = $this->database->fetchOne("SELECT name FROM `$table` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $source = match ($view) {
            OperationalView::NetworkNotifications => 'SELECT id, name, notification_enabled AS enabled, notification_email AS email,
                notification_fromname AS sender_name, notification_fromemail AS sender_email FROM automation_networks WHERE id = ?',
            OperationalView::NetworkResult => 'SELECT id, name, enabled, total_ips, up_hosts, snmp_hosts, last_runtime, last_started, last_status FROM automation_networks WHERE id = ?',
            OperationalView::NetworkQueue => "SELECT ip_address AS id, COALESCE(NULLIF(hostname, ''), ip_address) AS name,
                pid AS process_id, thread AS thread_id, status FROM automation_ips WHERE network_id = ?",
            OperationalView::NetworkProcesses => 'SELECT pid AS id, task AS name, poller_id AS collector_id, network_id, status,
                up_hosts, snmp_hosts, heartbeat FROM automation_processes WHERE network_id = ?',
            OperationalView::CollectorTimings => 'SELECT id, start_time AS name, pid AS process_id, end_time AS ended FROM poller_time WHERE poller_id = ?',
            OperationalView::CollectorNetworks => 'SELECT id, name, enabled, site_id, subnet_range, sched_type AS schedule_type FROM automation_networks WHERE poller_id = ?',
            OperationalView::CollectorDiscovery => 'SELECT pid AS id, task AS name, poller_id AS collector_id, network_id, status,
                up_hosts, snmp_hosts, heartbeat FROM automation_processes WHERE poller_id = ?',
            // Command contents can contain credentials. Aggregate only action codes
            // and timestamps; contents do not participate in search or ordering.
            OperationalView::CollectorCommands => 'SELECT action AS id, CAST(action AS CHAR) AS name, COUNT(*) AS queued_rows,
                MIN(time) AS first_queued, MAX(last_updated) AS last_updated FROM poller_command WHERE poller_id = ? GROUP BY action',
            OperationalView::CollectorStats => 'SELECT id, name, disabled, status, total_time, max_time, min_time, avg_time,
                total_polls, snmp, script, server, last_update, last_status FROM poller WHERE id = ?',
            OperationalView::CollectorSync => 'SELECT id, name, disabled, requires_sync, sync_interval, last_sync, last_update, last_status FROM poller WHERE id = ?',
        };
        // A PID can appear in several networks. Retain the composite identity in
        // collector-wide ordering so pages cannot repeat or lose equal-PID rows.
        $tie = $view === OperationalView::CollectorDiscovery ? ', listing.network_id ASC' : '';
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC' . $tie
            . ' LIMIT ' . ($filters->rows + 1) . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
