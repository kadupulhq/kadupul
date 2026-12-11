<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Infrastructure\Persistence;

use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Query\CdefAccessDenied;
use Kadupul\GraphDefinition\Contract\FunctionReadAccess;
use Kadupul\GraphDefinition\Contract\FunctionReadDenied;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(FunctionReadAccess::class)]
final readonly class DbalFunctionReadAccess implements FunctionReadAccess
{
    public function __construct(private CdefAccess $access) {}

    public function authorize(): void
    {
        try {
            $this->access->authorize();
        } catch (CdefAccessDenied $error) {
            throw new FunctionReadDenied($error->unauthenticated);
        }
    }
}
