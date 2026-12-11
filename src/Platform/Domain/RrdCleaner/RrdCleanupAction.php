<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

/**
 * What poller_maintenance.php does with a queued file. The values are the
 * data_source_purge_action.action codes rrdcleaner.php wrote.
 */
enum RrdCleanupAction: int
{
    case Delete = 1;
    case Archive = 3;

    public static function fromOperation(string $operation): self
    {
        return match ($operation) {
            'delete' => self::Delete,
            'archive' => self::Archive,
            default => throw new \InvalidArgumentException('Invalid RRD Cleaner action.'),
        };
    }

    public function operation(): string
    {
        return match ($this) {
            self::Delete => 'delete',
            self::Archive => 'archive',
        };
    }
}
