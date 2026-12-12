<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Command;

use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\UtilityMaintenance;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;

/** The caller has checked the form's CSRF token; the worker rechecks the realm before it writes. */
final readonly class RunUtilityMaintenance
{
    public function __construct(private RrdCheckAccess $access, private UtilityMaintenance $maintenance) {}

    /**
     * @throws RrdCheckAccessDenied
     * @throws \RuntimeException when the outcome cannot be confirmed
     */
    public function __invoke(UtilityOperation $operation): void
    {
        $this->maintenance->run($this->access->authorize()->id, $operation);
    }
}
