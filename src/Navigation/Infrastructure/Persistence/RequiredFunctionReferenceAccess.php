<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\Navigation\Application\Port\FunctionReferenceAccess;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\GraphDefinition\Contract\FunctionReadAccess;
use Kadupul\GraphDefinition\Contract\FunctionReadDenied;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(FunctionReferenceAccess::class)]
final readonly class RequiredFunctionReferenceAccess implements FunctionReferenceAccess
{
    public function __construct(private AdministrationListAccess $access, private FunctionReadAccess $functions) {}

    public function authorize(FunctionReferenceView $view): void
    {
        foreach ($view->requiredScreens() as $screen) {
            $this->access->authorize($screen);
        }
        try {
            $this->functions->authorize();
        } catch (FunctionReadDenied $error) {
            throw new AdministrationListDenied($error->unauthenticated);
        }
    }
}
