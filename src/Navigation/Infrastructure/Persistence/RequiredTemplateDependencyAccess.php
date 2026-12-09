<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\TemplateDependencyAccess;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Graphing\Contract\ProfileReadAccess;
use Kadupul\Graphing\Contract\ProfileReadDenied;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(TemplateDependencyAccess::class)]
final readonly class RequiredTemplateDependencyAccess implements TemplateDependencyAccess
{
    public function __construct(private AdministrationListAccess $access, private ProfileReadAccess $profiles) {}

    public function authorize(TemplateDependencyView $view): void
    {
        foreach ($view->requiredScreens() as $screen) {
            $this->access->authorize($screen);
        }
        if ($view->requiresProfileAccess()) {
            try {
                $this->profiles->authorize();
            } catch (ProfileReadDenied $error) {
                throw new AdministrationListDenied($error->unauthenticated);
            }
        }
    }
}
