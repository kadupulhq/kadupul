<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\GraphTemplateItemEdit;

/**
 * Reads and saves individual items of a Graph Template on the primary database
 * in a single audited transaction that propagates changes to template graphs.
 */
interface GraphTemplateItemEditorGateway
{
    /**
     * Reads the snapshot for creating ($itemId = 0) or editing ($itemId > 0) an item of $templateId.
     *
     * @return array<mixed>
     * @throws \Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     */
    public function findItem(int $actorId, int $templateId, int $itemId, ?int $dataTemplateId = null): array;

    /**
     * Saves a new ($itemId = 0) or existing ($itemId > 0) item of $templateId, updates any
     * task_item_id Graph Item Inputs, and pushes changes out to template graphs.
     *
     * @return int the saved item ID (or the first created item ID for a legend expansion)
     * @throws \Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\GraphTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\GraphTemplateConflict
     * @throws \Kadupul\Graphing\Domain\GraphTemplateRejected
     */
    public function saveItem(int $actorId, int $templateId, int $itemId, GraphTemplateItemEdit $edit, string $revision): int;
}
