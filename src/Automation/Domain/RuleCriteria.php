<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** The criteria of one kind of one rule in list order, with the order digest a move must match. */
final readonly class RuleCriteria
{
    /** @param list<RuleCriterion> $items */
    public function __construct(public array $items, public string $order) {}

    public function first(): ?int
    {
        return $this->items === [] ? null : $this->items[0]->id;
    }

    public function last(): ?int
    {
        return $this->items === [] ? null : $this->items[count($this->items) - 1]->id;
    }
}
