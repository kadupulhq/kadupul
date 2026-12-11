<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application;

use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSaved;
use Kadupul\Graphing\Domain\GraphTemplateSelection;

/**
 * Graph template use cases; each authorizes with the Graph Templates realm check the
 * template pages share (graph_templates.php and graph_templates_inputs.php map to the
 * same realm) before the worker reads or writes.
 */
final readonly class GraphTemplateEditing
{
    public function __construct(private GraphTemplateAccess $access, private GraphTemplateEditorGateway $gateway) {}

    /** @return array<mixed> what the editor shows; see GraphTemplateEditorGateway::find() */
    public function find(int $id): array
    {
        return $this->gateway->find($this->access->authorize()->id, $id);
    }

    public function save(int $id, GraphTemplateEdit $edit, ?string $revision): GraphTemplateSaved
    {
        return $this->gateway->save($this->access->authorize()->id, $id, $edit, $revision);
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, name: string, graphs: int, revision: string}>
     */
    public function select(array $ids): array
    {
        return $this->gateway->select($this->access->authorize()->id, $ids);
    }

    public function delete(GraphTemplateSelection $selection): void
    {
        $this->gateway->delete($this->access->authorize()->id, $selection);
    }

    /** @return list<int> the new templates */
    public function duplicate(GraphTemplateSelection $selection, string $titleFormat): array
    {
        return $this->gateway->duplicate($this->access->authorize()->id, $selection, $titleFormat);
    }

    public function resize(GraphTemplateSelection $selection, GraphTemplateResize $resize): void
    {
        $this->gateway->resize($this->access->authorize()->id, $selection, $resize);
    }

    /** @return list<array{id: int, name: string, repairs: int}> */
    public function sync(GraphTemplateSelection $selection, bool $quick): array
    {
        return $this->gateway->sync($this->access->authorize()->id, $selection, $quick);
    }

    public function moveItemUp(int $templateId, int $itemId, string $revision): void
    {
        $this->gateway->moveItemUp($this->access->authorize()->id, $templateId, $itemId, $revision);
    }

    public function moveItemDown(int $templateId, int $itemId, string $revision): void
    {
        $this->gateway->moveItemDown($this->access->authorize()->id, $templateId, $itemId, $revision);
    }

    public function removeItem(int $templateId, int $itemId, string $revision): void
    {
        $this->gateway->removeItem($this->access->authorize()->id, $templateId, $itemId, $revision);
    }
}
