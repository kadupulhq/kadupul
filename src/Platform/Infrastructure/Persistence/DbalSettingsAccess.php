<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\SettingsAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * settings.php and the RRD check share realm 15 ("Configuration" grants both
 * settings.php and utilities.php), so settings reuse that reviewed policy:
 * an enabled, unlocked console account with realm 15 directly or through an
 * enabled group.
 */
#[AsAlias(SettingsAccess::class)]
final readonly class DbalSettingsAccess implements SettingsAccess
{
    public function __construct(private RrdCheckAccess $configuration) {}

    #[\Override]
    public function authorize(): Actor
    {
        try {
            return $this->configuration->authorize();
        } catch (RrdCheckAccessDenied $error) {
            throw new SettingsAccessDenied($error->unauthenticated);
        }
    }
}
