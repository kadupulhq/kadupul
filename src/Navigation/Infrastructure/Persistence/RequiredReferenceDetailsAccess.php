<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\ReferenceDetailsAccess;
use Kadupul\Navigation\Contract\ReferenceView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Port\ManagementCatalogAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ReferenceDetailsAccess::class)]
final readonly class RequiredReferenceDetailsAccess implements ReferenceDetailsAccess
{
    public function __construct(private AdministrationListAccess $access, private ManagementCatalogAccess $catalogs) {}

    public function authorize(ReferenceView $view): void
    {
        foreach ($view->requiredScreens() as $screen) {
            $this->access->authorize($screen);
        }
        foreach ($view->requiredCatalogs() as $screen) {
            $this->catalogs->authorize($screen);
        }
    }
}
