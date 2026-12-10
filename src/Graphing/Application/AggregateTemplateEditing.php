<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;

/** Aggregate template use cases; each authorizes before the worker reads or writes. */
final readonly class AggregateTemplateEditing
{
    public function __construct(private AggregateTemplateEditorAccess $access, private AggregateTemplateEditorGateway $gateway) {}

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
