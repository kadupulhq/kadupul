<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Kadupul\Graphing\Application\Port\DataSourceProfileAccess;
use Kadupul\Graphing\Application\Query\DataSourceProfileAccessDenied;
use Kadupul\Graphing\Contract\ProfileReadAccess;
use Kadupul\Graphing\Contract\ProfileReadDenied;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ProfileReadAccess::class)]
final readonly class DbalProfileReadAccess implements ProfileReadAccess
{
    public function __construct(private DataSourceProfileAccess $access) {}

    public function authorize(): void
    {
        try {
            $this->access->authorize();
        } catch (DataSourceProfileAccessDenied $error) {
            throw new ProfileReadDenied($error->unauthenticated);
        }
    }
}
