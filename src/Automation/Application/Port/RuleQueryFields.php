<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

/** Input and bidirectional XML fields of the data query selected by the graph rule. */
interface RuleQueryFields
{
    /** @return array<string, string> XML field name => display label */
    public function inputs(int $queryId): array;
}
