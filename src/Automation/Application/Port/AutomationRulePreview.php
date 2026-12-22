<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

use Kadupul\Automation\Domain\RulePreviewFilters;

interface AutomationRulePreview
{
    /** @return null|array{columns: list<string>, rows: list<list<string>>, total: int, per_page: int, links: list<array{device: int, graph: int}>, choices: array<string, array<int, string>>} null if the rule or requested header no longer exists */
    public function read(int $actor, string $family, int $rule, string $panel, RulePreviewFilters $filters): ?array;
}
