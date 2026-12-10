<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application\Port;

use Kadupul\Inventory\Domain\DeviceTemplateSelection;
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

    /**
     * Reads the templates a bulk confirmation lists, in one snapshot.
     *
     * @param list<int> $ids
     * @return list<array{id: int, name: string, class: string, devices: int, revision: string}> in id order; devices counts the host rows that reference the template
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound when a selected template no longer exists
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function select(int $actorId, array $ids): array;

    /**
     * Deletes the selected templates and their links, refusing the whole selection (DeviceTemplateRejected) when any host row references one of them. Devices are never detached.
     *
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateConflict when a selected template or its device count changed
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateRejected when a selected template is in use
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function delete(int $actorId, DeviceTemplateSelection $selection): void;

    /**
     * Duplicates the selected templates with their links.
     *
     * @return list<int> the new template ids, in the order of the selection
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateRejected when $titleFormat gives an invalid name
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateConflict
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function duplicate(int $actorId, DeviceTemplateSelection $selection, string $titleFormat): array;

    /**
     * Pushes each selected template out to the devices that use it, through the library push-out.
     *
     * @return int the number of collectors the push-out found down; their devices were not reached
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateConflict
     * @throws \Kadupul\Inventory\Domain\DeviceTemplateNotFound
     * @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied
     */
    public function synchronize(int $actorId, DeviceTemplateSelection $selection): int;
}
