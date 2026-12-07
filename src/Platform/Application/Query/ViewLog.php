<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Query;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\LogFiles;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Domain\Log\LogFilters;

/** The caller has admitted Log Administration or Log Viewing; administrators skip the exclusion filter. */
final readonly class ViewLog
{
    public function __construct(private LogFiles $files) {}

    public function __invoke(Actor $viewer, bool $administrator, LogFilters $filters): LogView
    {
        return $this->files->view($viewer, $administrator, $filters);
    }
}
