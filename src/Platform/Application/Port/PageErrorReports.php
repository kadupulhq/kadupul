<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** The browser's report that a page request failed: logged, and mailed to the administrator at most as often as allowed. */
interface PageErrorReports
{
    /**
     * @param string $page the reported page as the browser sent it
     * @throws \RuntimeException when the report could not be confirmed
     */
    public function report(Actor $viewer, string $page, int $status): void;
}
