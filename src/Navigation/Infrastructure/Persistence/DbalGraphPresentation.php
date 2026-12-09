<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\GraphPresentation;
use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(GraphPresentation::class)]
final readonly class DbalGraphPresentation implements GraphPresentation
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(GraphPresentationView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid graph presentation sort.');
        }
        $aggregate = $view->isAggregate();
        $parentTable = $aggregate ? 'aggregate_graph_templates' : 'graph_templates';
        $name = $this->database->fetchOne("SELECT name FROM `$parentTable` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $table = $aggregate ? 'aggregate_graph_templates_graph' : 'graph_templates_graph';
        $identity = $aggregate ? 'aggregate_template_id' : 'id';
        $scope = $aggregate ? 'metadata.aggregate_template_id = ?' : 'metadata.graph_template_id = ? AND metadata.local_graph_id = 0';
        $names = [];
        $values = [];
        $flags = [];
        // Field names are owned by the enum, never request parameters.
        foreach (array_keys($view->fields()) as $field) {
            $names[] = "SELECT '$field' AS name";
            $values[] = "WHEN '$field' THEN CAST(metadata.`$field` AS CHAR)";
            $flags[] = "WHEN '$field' THEN metadata.`t_$field`";
        }
        $source = "SELECT CONCAT(metadata.`$identity`, ':', setting.name) AS id, setting.name,
            metadata.`$identity` AS definition_id, CASE setting.name " . implode(' ', $values) . ' END AS value,
            CASE setting.name ' . implode(' ', $flags) . " END AS override_flag FROM `$table` metadata
            CROSS JOIN (" . implode(' UNION ALL ', $names) . ') setting WHERE ' . $scope;
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE listing.name LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC LIMIT ' . ($filters->rows + 1)
            . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
