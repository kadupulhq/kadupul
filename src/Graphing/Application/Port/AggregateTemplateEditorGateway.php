<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateSaved;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;

/**
 * Reads and changes aggregate templates through the legacy code that owns them.
 * Every operation runs in one primary-database transaction that rechecks the
 * actor's realms, and reports an unknown outcome as a \RuntimeException.
 */
interface AggregateTemplateEditorGateway
{
    /**
     * Reads what the editor shows in one snapshot. The graph configuration
     * fields are the legacy definitions, with the template's values.
     *
     * With no graph template (a new template, first step) only the graph templates to choose from
     * are returned. Otherwise the answer also carries `fields`, `items`, `color_templates`,
     * `choices`, `defaults` and `helpers` for the editor.
     *
     * @param int $id the template, or 0 for a new one
     * @param int $graphTemplateId the graph template a new template is based on, 0 for none yet
     * @return array<mixed> `template` (null for a new one), `graph_template`, `revision`, `graphs` and `graph_templates`, with the rest once a graph template is chosen
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateNotFound
     * @throws \Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied
     */
    public function find(int $actorId, int $id, int $graphTemplateId = 0): array;

    /**
     * Saves the template, its graph parameters and its items, and pushes the
     * change out to the aggregate graphs that use it, in one transaction. A
     * template that no aggregate graph uses has nothing to regenerate and is saved.
     *
     * @param int $id the template, or 0 for a new one
     * @param ?string $revision the revision the form was built from; required for an existing template
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateRejected
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateConflict when the template changed since the form was built
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed when the push-out failed; nothing was saved
     * @throws \Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied
     */
    public function save(int $actorId, int $id, AggregateTemplateEdit $edit, ?string $revision): AggregateTemplateSaved;

    /**
     * Reads the templates a bulk confirmation lists, in one snapshot.
     *
     * @param list<int> $ids
     * @return list<array{id: int, name: string, graphs: int, revision: string}> in id order; graphs counts the aggregate graphs that use the template
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateNotFound when a selected template no longer exists
     * @throws \Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied
     */
    public function select(int $actorId, array $ids): array;

    /**
     * Deletes the selected templates with their items and graph parameters. The
     * aggregate graphs that used them are kept and detached: they no longer follow a template.
     *
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateConflict when a selected template or its graph count changed
     * @throws \Kadupul\Graphing\Domain\AggregateTemplateNotFound
     * @throws \Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied
     */
    public function delete(int $actorId, AggregateTemplateSelection $selection): void;
}
