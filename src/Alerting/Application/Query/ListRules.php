<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application\Query;

use Kadupul\Alerting\Application\Port\RuleAccess;
use Kadupul\Alerting\Application\Port\RuleCatalog;
use Kadupul\Alerting\Application\ReadModel\ListWindow;
use Kadupul\Alerting\Application\ReadModel\RuleView;

final readonly class ListRules
{
    public function __construct(private RuleAccess $access, private RuleCatalog $rules) {}

    /**
     * @return ListWindow<RuleView>
     * @throws AlertingAccessDenied
     */
    public function __invoke(int $offset, int $limit): ListWindow
    {
        return ListWindow::of($this->rules->window($this->access->authorize()->id, $offset, $limit + 1), $limit);
    }
}
