<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataSourceDebug;

/** Where a data source check stands, as debug_process_status() reported it. */
enum DebugStatus: string
{
    /** No check row exists. */
    case NotStarted = 'notset';
    /** The poller has not analysed the check yet. */
    case Waiting = 'waiting';
    /** Analysed, waiting for a second RRDfile update. */
    case Analysis = 'analysis';
    case Complete = 'complete';

    public static function of(?bool $done, ?string $issue): self
    {
        return match (true) {
            $done === null => self::NotStarted,
            $issue === null => self::Waiting,
            $done => self::Complete,
            default => self::Analysis,
        };
    }

    public function refreshes(): bool
    {
        return $this === self::Waiting || $this === self::Analysis;
    }
}
