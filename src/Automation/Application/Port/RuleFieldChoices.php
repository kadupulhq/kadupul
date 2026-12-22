<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleSummary;

/** The fields a criterion of a kind can test, as global_item_edit() offered them. */
interface RuleFieldChoices
{
    /**
     * @return array<0|string, string> zero for a fixed tree header, otherwise the stored field value (for example "h.hostname") => the label shown with its column type
     */
    public function choices(RuleCriteriaKind $kind, RuleSummary $rule): array;
}
