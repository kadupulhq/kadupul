<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSaved;
use Kadupul\Graphing\Domain\GraphTemplateSelection;

/**
 * Reads and changes graph templates through the legacy code that owns them.
 * Every operation runs in one primary-database transaction that rechecks the
 * actor's realms, and reports an unknown outcome as a \RuntimeException. Each
 * change is the legacy library function the old page called (push_out_graph(),
 * api_duplicate_graph(), retemplate_graphs()), never a second implementation.
 *
 * @throws \Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied when the actor lacks the console or Graph Templates realm
 */
interface GraphTemplateEditorGateway
{
    /**
     * Reads what the editor shows in one snapshot. The graph configuration
     * fields are the legacy definitions, with the template's values.
     *
     * @param int $id the template, or 0 for a new one
     * @return array<mixed> `template` (null for a new one), `graph_template_graph_id`, `revision`, `graphs`, `fields`, `items`, `inputs` and `items_revision`
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function find(int $actorId, int $id): array;

    /**
     * Saves the template and its graph configuration and pushes the change out to the
     * graphs that use it, in one transaction.
     *
     * @param int $id the template, or 0 for a new one
     * @param ?string $revision the revision the form was built from; required for an existing template
     * @throws \Kadupul\Graphing\Domain\GraphTemplateRejected including a graph_template_graph_id that is not the template's own row
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict when the template changed since the form was built
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function save(int $actorId, int $id, GraphTemplateEdit $edit, ?string $revision): GraphTemplateSaved;

    /**
     * Reads the templates a bulk confirmation lists, in one snapshot.
     *
     * @param list<int> $ids
     * @return list<array{id: int, name: string, graphs: int, revision: string}> in id order; graphs counts the graphs that use the template
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound when a selected template no longer exists
     */
    public function select(int $actorId, array $ids): array;

    /**
     * Deletes the selected templates with their items, inputs and data query graphs. The graphs that used them are kept and become individual graphs.
     *
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict when a selected template or its graph count changed
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function delete(int $actorId, GraphTemplateSelection $selection): void;

    /**
     * Duplicates each selected template under the title format.
     *
     * @return list<int> the new templates, in the order of the selected ones
     * @throws \Kadupul\Graphing\Domain\GraphTemplateRejected when the format makes no valid name
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function duplicate(int $actorId, GraphTemplateSelection $selection, string $titleFormat): array;

    /**
     * Applies a size and image format to the selected templates and to their graphs.
     *
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function resize(int $actorId, GraphTemplateSelection $selection, GraphTemplateResize $resize): void;

    /**
     * Resynchronizes the graphs of each selected template with it: fully (every graph is rebuilt
     * from the template) or quickly (only graphs whose item count differs are resequenced).
     *
     * @return list<array{id: int, name: string, repairs: int}> the repairs of each template, in the order of the selected ones
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function sync(int $actorId, GraphTemplateSelection $selection, bool $quick): array;

    /**
     * Moves an item of the template one place up, with the legend lines that follow it when it starts a group, as the old
     * page did, and carries the sequence to the graphs that use the template. An item that cannot move stays where it is.
     *
     * @param string $revision the `items_revision` the editor was built from
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound when the template or the item no longer exists, or the item is not one of the template
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict when the items of the template changed since the editor was built
     */
    public function moveItemUp(int $actorId, int $templateId, int $itemId, string $revision): void;

    /**
     * Moves an item of the template one place down; see moveItemUp().
     *
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     */
    public function moveItemDown(int $actorId, int $templateId, int $itemId, string $revision): void;

    /**
     * Removes an item of the template, its copies in the graphs that use it, the graph item inputs that name it alone
     * and its input definitions. The remaining items keep their sequence.
     *
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     */
    public function removeItem(int $actorId, int $templateId, int $itemId, string $revision): void;
}
