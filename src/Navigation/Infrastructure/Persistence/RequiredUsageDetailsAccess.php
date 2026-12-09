<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\UsageDetailsAccess;
use Kadupul\Navigation\Contract\UsageView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(UsageDetailsAccess::class)]
final readonly class RequiredUsageDetailsAccess implements UsageDetailsAccess
{
    public function __construct(private AdministrationListAccess $access) {}

    public function authorize(UsageView $view): void
    {
        foreach ($view->requiredScreens() as $screen) {
            $this->access->authorize($screen);
        }
    }
}
