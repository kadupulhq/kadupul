<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Domain\Log\LogFilters;

/** The Kadupul and standard-error logs and their archives, as the log viewer reads and purges them. */
interface LogFiles
{
    /**
     * @param bool $administrator whether the viewer holds Log Administration;
     *     others see lines after the administrator's exclusion filter
     * @throws \RuntimeException when the page could not be read
     */
    public function view(Actor $viewer, bool $administrator, LogFilters $filters): LogView;

    /**
     * Removes an archive, or empties the current log with a note.
     *
     * @return string the outcome: clog_remove, clog_purged, clog_permissions, clog_missing or clog_invalid
     * @throws \RuntimeException when the outcome could not be confirmed
     */
    public function purge(Actor $administrator, string $filename): string;
}
