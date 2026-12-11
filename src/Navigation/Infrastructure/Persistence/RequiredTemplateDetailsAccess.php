<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\TemplateDetailsAccess;
use Kadupul\Navigation\Contract\TemplateView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(TemplateDetailsAccess::class)]
final readonly class RequiredTemplateDetailsAccess implements TemplateDetailsAccess
{
    public function __construct(private AdministrationListAccess $access) {}

    public function authorize(TemplateView $view): void
    {
        foreach ($view->requiredScreens() as $screen) {
            $this->access->authorize($screen);
        }
    }
}
