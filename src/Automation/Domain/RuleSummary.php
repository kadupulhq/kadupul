<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** The rule a list of criteria belongs to: what the page needs to name it and to choose the fields it offers. */
final readonly class RuleSummary
{
    /** @param ?int $leafType a tree rule's leaf type (TREE_ITEM_TYPE_GRAPH or TREE_ITEM_TYPE_HOST), null for a graph rule */
    public function __construct(public int $id, public string $name, public ?int $leafType = null, public int $queryId = 0) {}
}
