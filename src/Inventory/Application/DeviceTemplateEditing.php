<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application;

use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;

/** Device template editor use cases; each authorizes before the worker reads or writes. */
final readonly class DeviceTemplateEditing
{
    public function __construct(private DeviceTemplateEditorAccess $access, private DeviceTemplateEditorGateway $gateway) {}

    /** @return array{template: ?array{id: int, name: string, class: string}, revision: string, classes: array<string, string>, graph_templates: list<array{id: int, name: string}>, data_queries: list<array{id: int, name: string}>, available_graph_templates: list<array{id: int, name: string}>, available_data_queries: list<array{id: int, name: string}>} */
    public function find(int $id): array
    {
        return $this->gateway->find($this->access->authorize()->id, $id);
    }

    /** @return array{id: int} */
    public function save(int $id, DeviceTemplateSettings $settings, string $revision): array
    {
        return $this->gateway->save($this->access->authorize()->id, $id, $settings, $revision);
    }

    public function link(int $id, string $kind, int $itemId): void
    {
        $this->gateway->link($this->access->authorize()->id, $id, $kind, $itemId);
    }

    public function unlink(int $id, string $kind, int $itemId): void
    {
        $this->gateway->unlink($this->access->authorize()->id, $id, $kind, $itemId);
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, name: string, class: string, devices: int, revision: string}>
     */
    public function select(array $ids): array
    {
        return $this->gateway->select($this->access->authorize()->id, $ids);
    }

    public function delete(DeviceTemplateSelection $selection): void
    {
        $this->gateway->delete($this->access->authorize()->id, $selection);
    }

    /** @return list<int> */
    public function duplicate(DeviceTemplateSelection $selection, string $titleFormat): array
    {
        return $this->gateway->duplicate($this->access->authorize()->id, $selection, $titleFormat);
    }

    public function synchronize(DeviceTemplateSelection $selection): int
    {
        return $this->gateway->synchronize($this->access->authorize()->id, $selection);
    }
}
