<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application\Query;

use Kadupul\Alerting\Application\Port\IncidentAccess;
use Kadupul\Alerting\Application\Port\IncidentCatalog;
use Kadupul\Alerting\Application\ReadModel\IncidentView;
use Kadupul\Alerting\Application\ReadModel\ListWindow;

final readonly class ListIncidents
{
    public function __construct(private IncidentAccess $access, private IncidentCatalog $incidents) {}

    /**
     * @param ?bool $active only active incidents, only ended ones, or both when null
     * @return ListWindow<IncidentView>
     * @throws AlertingAccessDenied
     */
    public function __invoke(?bool $active, int $offset, int $limit): ListWindow
    {
        return ListWindow::of($this->incidents->window($this->access->authorize()->id, $active, $offset, $limit + 1), $limit);
    }
}
