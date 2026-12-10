<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\IdentityAccess\Contract\Actor;

/** An authorized actor, the kind of criteria a request names and the rule it belongs to. */
final readonly class RuleCriteriaContext
{
    public function __construct(public Actor $actor, public RuleCriteriaKind $kind, public RuleSummary $rule) {}
}
