<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\AggregateTemplateSelection;

/**
 * Reads and changes aggregate templates through the legacy code that owns them.
 * Every operation runs in one primary-database transaction that rechecks the
 * actor's realms, and reports an unknown outcome as a \RuntimeException.
 */
interface AggregateTemplateEditorGateway
{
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
