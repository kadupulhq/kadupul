<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\UsageDetails;
use Kadupul\Navigation\Contract\UsageView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(UsageDetails::class)]
final readonly class DbalUsageDetails implements UsageDetails
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(UsageView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid usage sort.');
        }
        $table = match ($view) {
            UsageView::DeviceTemplateDevices => 'host_template',
            UsageView::DataInstances => 'data_template',
            UsageView::GraphInstances => 'graph_templates',
            UsageView::AggregateInstances => 'aggregate_graph_templates',
            UsageView::QueryDevices => 'snmp_query',
            UsageView::SnmpNetworks => 'automation_snmp',
            UsageView::TreeDestination => 'automation_tree_rules',
            UsageView::TreeItems => 'graph_tree',
            UsageView::CollectorDevices => 'poller',
            UsageView::NetworkDiscoveries => 'automation_networks',
        };
        $name = $this->database->fetchOne("SELECT name FROM `$table` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $source = match ($view) {
            UsageView::DeviceTemplateDevices => 'SELECT id, description AS name, hostname, poller_id AS collector_id, site_id, disabled FROM host WHERE host_template_id = ?',
            // Metadata can be duplicated or absent. Keep one row per local identity,
            // including non-device data and instances whose metadata is missing.
            UsageView::DataInstances => "SELECT local.id, MIN(metadata.name_cache) AS name, local.host_id AS device_id,
                local.snmp_query_id AS query_id, local.snmp_index AS query_index, local.orphan
                FROM data_local local LEFT JOIN data_template_data metadata ON metadata.local_data_id = local.id
                AND metadata.data_template_id = local.data_template_id WHERE local.data_template_id = ?
                GROUP BY local.id, local.host_id, local.snmp_query_id, local.snmp_index, local.orphan",
            UsageView::GraphInstances => "SELECT local.id, MIN(metadata.title_cache) AS name, local.host_id AS device_id,
                local.snmp_query_id AS query_id, local.snmp_index AS query_index, local.snmp_query_graph_id AS mapping_id
                FROM graph_local local LEFT JOIN graph_templates_graph metadata ON metadata.local_graph_id = local.id
                AND metadata.graph_template_id = local.graph_template_id WHERE local.graph_template_id = ?
                GROUP BY local.id, local.host_id, local.snmp_query_id, local.snmp_index, local.snmp_query_graph_id",
            UsageView::AggregateInstances => 'SELECT id, title_format AS name, local_graph_id AS graph_id, graph_template_id, template_propogation AS propagation FROM aggregate_graphs WHERE aggregate_template_id = ?',
            UsageView::QueryDevices => 'SELECT link.host_id AS id, device.description AS name, device.hostname, link.reindex_method,
                link.sort_field, link.title_format, (device.id IS NOT NULL) AS resolved FROM host_snmp_query link
                LEFT JOIN host device ON device.id = link.host_id WHERE link.snmp_query_id = ?',
            UsageView::SnmpNetworks => 'SELECT id, name, enabled, poller_id AS collector_id, site_id, subnet_range FROM automation_networks WHERE snmp_id = ?',
            UsageView::TreeDestination => 'SELECT rule.tree_id AS id, tree.name, rule.tree_item_id AS branch_id, branch.title AS branch,
                (tree.id IS NOT NULL) AS resolved, (rule.tree_item_id = 0 OR branch.id IS NOT NULL) AS branch_resolved,
                rule.leaf_type, rule.host_grouping_type AS grouping_type FROM automation_tree_rules rule
                LEFT JOIN graph_tree tree ON tree.id = rule.tree_id
                LEFT JOIN graph_tree_items branch ON branch.id = rule.tree_item_id AND branch.graph_tree_id = rule.tree_id WHERE rule.id = ?',
            UsageView::TreeItems => 'SELECT id, title AS name, parent AS parent_id, position, local_graph_id AS graph_id, host_id AS device_id,
                site_id, host_grouping_type AS grouping_type, sort_children_type AS sort_type, graph_regex, host_regex FROM graph_tree_items WHERE graph_tree_id = ?',
            UsageView::CollectorDevices => 'SELECT id, description AS name, hostname, host_template_id AS template_id, site_id, disabled FROM host WHERE poller_id = ?',
            UsageView::NetworkDiscoveries => 'SELECT id, hostname AS name, ip, sysName AS system_name, os, up, snmp, known, time AS seen_at FROM automation_devices WHERE network_id = ?',
        };
        // SQL structure and sorting come only from the enum/filter allowlists.
        // A lookahead row supports pagination without a count query.
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC'
            . ' LIMIT ' . ($filters->rows + 1) . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
