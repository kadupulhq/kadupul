<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\ConfigurationDetailsAccess;
use Kadupul\Navigation\Contract\ConfigurationView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ConfigurationDetailsAccess::class)]
final readonly class RequiredConfigurationDetailsAccess implements ConfigurationDetailsAccess
{
    public function __construct(private AdministrationListAccess $access) {}

    public function authorize(ConfigurationView $view): void
    {
        $this->access->authorize($view->parentScreen());
    }
}
