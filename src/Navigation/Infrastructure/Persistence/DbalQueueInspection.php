<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\QueueInspection;
use Kadupul\Navigation\Contract\QueueInspectionView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(QueueInspection::class)]
final readonly class DbalQueueInspection implements QueueInspection
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(QueueInspectionView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid queue inspection sort.');
        }
        $collector = $view->collectorScope();
        $parentTable = $collector ? 'poller' : 'data_template';
        $name = $this->database->fetchOne("SELECT name FROM `$parentTable` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        if (in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::TemplateCache,
            QueueInspectionView::CollectorSchedule, QueueInspectionView::TemplateSchedule], true)) {
            $scope = $collector ? 'FROM poller_item item WHERE item.poller_id = ?'
                : 'FROM poller_item item INNER JOIN data_local local ON local.id = item.local_data_id WHERE local.data_template_id = ?';
            $source = in_array($view, [QueueInspectionView::CollectorCache, QueueInspectionView::TemplateCache], true)
                ? "SELECT CONCAT(item.local_data_id, ':', item.rrd_name) AS id, item.rrd_name AS name,
                    item.local_data_id AS source_id, item.host_id AS device_id, item.poller_id AS collector_id,
                    item.action AS action_id, item.present, item.rrd_step AS step, item.rrd_next_step AS next_step,
                    item.last_updated AS updated " . $scope
                : "SELECT CONCAT(item.rrd_step, ':', item.rrd_next_step) AS id,
                    CONCAT(item.rrd_step, ':', item.rrd_next_step) AS name, item.rrd_step AS step,
                    item.rrd_next_step AS next_step, COUNT(*) AS record_count, COUNT(DISTINCT item.local_data_id) AS source_count "
                    . $scope . ' GROUP BY item.rrd_step, item.rrd_next_step';
        } else {
            $table = match ($view) {
                QueueInspectionView::CollectorPending, QueueInspectionView::TemplatePending => 'poller_output',
                QueueInspectionView::CollectorRejected, QueueInspectionView::TemplateRejected => 'poller_output_rejected',
                QueueInspectionView::CollectorBoost, QueueInspectionView::TemplateBoost => 'poller_output_boost',
            };
            $rejections = $table === 'poller_output_rejected'
                ? ', MIN(sample.first_rejected) AS first_rejected, MAX(sample.last_rejected) AS last_rejected' : '';
            $scope = $collector ? 'device.poller_id = ?' : 'local.data_template_id = ?';
            // Queue rows have no collector ID: attribution follows the currently recorded device.
            $source = 'SELECT sample.local_data_id AS id, device.description AS name, local.host_id AS device_id,
                device.poller_id AS collector_id, COUNT(*) AS record_count, COUNT(DISTINCT sample.rrd_name) AS field_count,
                MIN(sample.time) AS first_sample, MAX(sample.time) AS last_sample' . $rejections . " FROM `$table` sample
                INNER JOIN data_local local ON local.id = sample.local_data_id LEFT JOIN host device ON device.id = local.host_id
                WHERE " . $scope . ' GROUP BY sample.local_data_id, device.description, local.host_id, device.poller_id';
        }
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC LIMIT ' . ($filters->rows + 1)
            . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
