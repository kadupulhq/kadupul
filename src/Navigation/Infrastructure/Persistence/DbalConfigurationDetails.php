<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\ConfigurationDetails;
use Kadupul\Navigation\Contract\ConfigurationView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(ConfigurationDetails::class)]
final readonly class DbalConfigurationDetails implements ConfigurationDetails
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(ConfigurationView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid configuration sort.');
        }
        $table = match ($view) {
            ConfigurationView::DeviceTemplate => 'host_template',
            ConfigurationView::DataQuery => 'snmp_query',
            ConfigurationView::GraphRule => 'automation_graph_rules',
            ConfigurationView::TreeRule => 'automation_tree_rules',
            ConfigurationView::Network, ConfigurationView::Schedule => 'automation_networks',
            ConfigurationView::Collector => 'poller',
            ConfigurationView::Tree => 'graph_tree',
            ConfigurationView::Domain => 'user_domains',
            ConfigurationView::Receiver => 'snmpagent_managers',
        };
        $key = $view === ConfigurationView::Domain ? 'domain_id' : 'id';
        $name = match ($view) {
            ConfigurationView::Domain => 'domain_name',
            ConfigurationView::Receiver => 'description',
            default => 'name',
        };
        $columns = implode(', ', array_map(static fn(string $field): string => '`' . $field . '`', array_keys($view->fields())));
        $row = $this->database->fetchAssociative("SELECT $columns FROM `$table` WHERE `$key` = ?", [$parentId]);
        if ($row === false) {
            throw new CatalogParentNotFound();
        }
        $records = [];
        foreach (CatalogPage::fromRows([$row], $row[$name])->records[0] as $field => $value) {
            // Search stored keys/values, independent of the current UI language.
            if ($filters->filter !== '' && mb_stripos($field . ' ' . $value, $filters->filter) === false) {
                continue;
            }
            $records[] = ['name' => $field, 'label' => $view->fields()[$field], 'value' => $value];
        }
        usort($records, static function (array $left, array $right) use ($filters): int {
            $order = strcmp((string) $left[$filters->sortColumn], (string) $right[$filters->sortColumn]);
            if ($order === 0) {
                $order = strcmp($left['name'], $right['name']);
            }
            return $filters->sortDirection === 'ASC' ? $order : -$order;
        });
        return CatalogPage::fromRows(array_slice($records, ($filters->page - 1) * $filters->rows, $filters->rows + 1), $row[$name]);
    }
}
