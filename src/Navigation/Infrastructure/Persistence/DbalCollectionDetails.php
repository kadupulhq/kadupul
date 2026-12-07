<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\CollectionDetails;
use Kadupul\Navigation\Contract\CollectionView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(CollectionDetails::class)]
final readonly class DbalCollectionDetails implements CollectionDetails
{
    /** The table that holds each owner screen's record. */
    private const array OWNERS = [
        ListScreen::Collectors->value => 'poller',
        ListScreen::DataQueries->value => 'snmp_query',
        ListScreen::Trees->value => 'graph_tree',
        ListScreen::GraphTemplates->value => 'graph_templates',
    ];

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(CollectionView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid collection sort.');
        }
        $table = self::OWNERS[$view->parentScreen()->value] ?? throw new \LogicException('Unsupported collection owner.');
        $name = $this->database->fetchOne("SELECT name FROM `$table` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $reindex = "SELECT CONCAT(record.host_id, ':', record.data_query_id) AS id, device.description AS name,
            record.host_id AS device_id, record.data_query_id AS query_id, query.name AS query_name, device.poller_id AS collector_id,
            COUNT(*) AS record_count, SUM(CASE WHEN record.present = 1 THEN 1 ELSE 0 END) AS present_count,
            COUNT(DISTINCT record.action) AS action_count, (device.id IS NOT NULL) AS device_found,
            (query.id IS NOT NULL) AS query_found FROM poller_reindex record
            LEFT JOIN host device ON device.id = record.host_id LEFT JOIN snmp_query query ON query.id = record.data_query_id WHERE ";
        $reindexGrouping = ' GROUP BY record.host_id, record.data_query_id, device.description, device.poller_id, device.id, query.name, query.id';
        $rules = 'SELECT rule.id, rule.name, rule.enabled, rule.snmp_query_id AS query_id, query.name AS query_name,
            rule.graph_type_id AS mapping_id, mapping.name AS mapping_name, mapping.graph_template_id,
            graph.name AS graph_name, (mapping.id IS NOT NULL) AS mapping_found, (graph.id IS NOT NULL) AS graph_found
            FROM automation_graph_rules rule LEFT JOIN snmp_query query ON query.id = rule.snmp_query_id
            LEFT JOIN snmp_query_graph mapping ON mapping.id = rule.graph_type_id AND mapping.snmp_query_id = rule.snmp_query_id
            LEFT JOIN graph_templates graph ON graph.id = mapping.graph_template_id WHERE ';
        $source = match ($view) {
            CollectionView::CollectorSites => "SELECT device.site_id AS id, site.name, COUNT(*) AS device_count,
                SUM(CASE WHEN device.disabled = 'on' THEN 1 ELSE 0 END) AS disabled_count, (site.id IS NOT NULL) AS resolved
                FROM host device LEFT JOIN sites site ON site.id = device.site_id WHERE device.poller_id = ?
                GROUP BY device.site_id, site.name, site.id",
            CollectionView::CollectorTemplates => "SELECT device.host_template_id AS id, template.name, COUNT(*) AS device_count,
                SUM(CASE WHEN device.disabled = 'on' THEN 1 ELSE 0 END) AS disabled_count, (template.id IS NOT NULL) AS resolved
                FROM host device LEFT JOIN host_template template ON template.id = device.host_template_id WHERE device.poller_id = ?
                GROUP BY device.host_template_id, template.name, template.id",
            CollectionView::CollectorQueries => "SELECT CONCAT(link.host_id, ':', link.snmp_query_id) AS id, device.description AS name,
                link.host_id AS device_id, link.snmp_query_id AS query_id, query.name AS query_name,
                link.reindex_method, (query.id IS NOT NULL) AS resolved FROM host_snmp_query link
                INNER JOIN host device ON device.id = link.host_id LEFT JOIN snmp_query query ON query.id = link.snmp_query_id
                WHERE device.poller_id = ?",
            CollectionView::CollectorData => 'SELECT instance.data_template_id AS id, template.name, COUNT(*) AS instance_count,
                (template.id IS NOT NULL) AS resolved FROM data_local instance INNER JOIN host device ON device.id = instance.host_id
                LEFT JOIN data_template template ON template.id = instance.data_template_id WHERE device.poller_id = ?
                GROUP BY instance.data_template_id, template.name, template.id',
            CollectionView::CollectorGraphs => 'SELECT instance.graph_template_id AS id, template.name, COUNT(*) AS instance_count,
                (template.id IS NOT NULL) AS resolved FROM graph_local instance INNER JOIN host device ON device.id = instance.host_id
                LEFT JOIN graph_templates template ON template.id = instance.graph_template_id WHERE device.poller_id = ?
                GROUP BY instance.graph_template_id, template.name, template.id',
            CollectionView::CollectorReindex => $reindex . 'device.poller_id = ?' . $reindexGrouping,
            CollectionView::QueryReindex => $reindex . 'record.data_query_id = ?' . $reindexGrouping,
            CollectionView::TreeRules => 'SELECT rule.id, rule.name, rule.enabled, rule.tree_item_id AS branch_id, branch.title AS branch_name,
                (rule.tree_item_id = 0 OR branch.id IS NOT NULL) AS branch_found, rule.leaf_type, rule.host_grouping_type AS grouping_type
                FROM automation_tree_rules rule LEFT JOIN graph_tree_items branch ON branch.id = rule.tree_item_id AND branch.graph_tree_id = rule.tree_id
                WHERE rule.tree_id = ?',
            CollectionView::GraphRules => $rules . 'mapping.graph_template_id = ?',
            CollectionView::QueryRules => $rules . 'rule.snmp_query_id = ?',
        };
        // SQL structure and sorting come only from the enum/filter allowlists.
        // A lookahead row supports pagination without a count query.
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC'
            . ' LIMIT ' . ($filters->rows + 1) . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
