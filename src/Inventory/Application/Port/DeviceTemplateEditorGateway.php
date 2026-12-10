<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application\Port;

use Kadupul\Inventory\Domain\DeviceTemplateSettings;

/**
 * Reads and changes a device template through the legacy code that owns it.
 * Every operation runs in one primary-database transaction that rechecks the
 * actor's realms, and reports an unknown outcome as a \RuntimeException.
 */
interface DeviceTemplateEditorGateway
{
    public const string GRAPH_TEMPLATE = 'graph-template';
    public const string DATA_QUERY = 'data-query';

    /**
     * @return array{template: ?array{id: int, name: string, class: string}, revision: string, classes: array<string, string>, graph_templates: list<array{id: int, name: string}>, data_queries: list<array{id: int, name: string}>, available_graph_templates: list<array{id: int, name: string}>, available_data_queries: list<array{id: int, name: string}>}
     *     template is null for a new device template
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function find(int $actorId, int $id): array;

    /**
     * @return array{id: int} the saved device template's id
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateConflict when the stored settings no longer match $revision
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateRejected when the worker refuses the settings
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function save(int $actorId, int $id, DeviceTemplateSettings $settings, string $revision): array;

    /**
     * Links a graph template or data query. Linking one that is already linked changes nothing.
     *
     * @param string $kind self::GRAPH_TEMPLATE or self::DATA_QUERY
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound when the device template or the linked record is missing
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function link(int $actorId, int $id, string $kind, int $itemId): void;

    /**
     * Unlinks a graph template or data query.
     *
     * @param string $kind self::GRAPH_TEMPLATE or self::DATA_QUERY
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateConflict when the item is no longer linked
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function unlink(int $actorId, int $id, string $kind, int $itemId): void;
}
