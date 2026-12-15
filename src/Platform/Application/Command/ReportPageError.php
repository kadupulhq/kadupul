<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Command;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\PageErrorReports;

/** The caller has admitted the viewer, a signed-in account or an established guest session. */
final readonly class ReportPageError
{
    public function __construct(private PageErrorReports $reports) {}

    public function __invoke(Actor $viewer, string $page, int $status): void
    {
        $this->reports->report($viewer, $page, $status);
    }
}
