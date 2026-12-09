<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Application\Port\ManagementCatalogAccess;
use Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess;
use Kadupul\Navigation\Contract\ReportPluginView;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ReportPluginDetailsAccess::class)]
final readonly class RequiredReportPluginDetailsAccess implements ReportPluginDetailsAccess
{
    public function __construct(private ManagementCatalogAccess $access) {}

    public function authorize(ReportPluginView $view): Actor
    {
        return $this->access->authorize($view->parentScreen());
    }
}
