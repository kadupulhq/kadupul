<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateSaved;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;

/** Aggregate template use cases; each authorizes before the worker reads or writes. */
final readonly class AggregateTemplateEditing
{
    public function __construct(private AggregateTemplateEditorAccess $access, private AggregateTemplateEditorGateway $gateway) {}

    /** @return array<mixed> what the editor shows; see AggregateTemplateEditorGateway::find() */
    public function find(int $id, int $graphTemplateId = 0): array
    {
        return $this->gateway->find($this->access->authorize()->id, $id, $graphTemplateId);
    }

    public function save(int $id, AggregateTemplateEdit $edit, ?string $revision): AggregateTemplateSaved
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

    public function delete(AggregateTemplateSelection $selection): void
    {
        $this->gateway->delete($this->access->authorize()->id, $selection);
    }
}
