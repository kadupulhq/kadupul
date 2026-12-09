<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

/** Automatic cleanup cannot run here, so nothing may be queued for it. */
final class RrdCleanupUnsupported extends \RuntimeException
{
    public const string MESSAGE = 'Automatic local RRD cleanup is unavailable on Windows. Stop all RRD writers before manual cleanup.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
