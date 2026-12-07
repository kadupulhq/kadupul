<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Command;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\LogFiles;

/** The caller has admitted Log Administration and checked the form's CSRF token. */
final readonly class PurgeLog
{
    public const array OUTCOMES = ['clog_remove', 'clog_purged', 'clog_permissions', 'clog_missing', 'clog_invalid'];

    public function __construct(private LogFiles $files) {}

    public function __invoke(Actor $administrator, string $filename): string
    {
        $outcome = $this->files->purge($administrator, $filename);
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw new \RuntimeException('The log purge outcome could not be confirmed.');
        }

        return $outcome;
    }
}
