<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/** Collects what trusted System Utilities plugins print, inside the browser worker only. */
final class UtilityFragments
{
    /** The most a single fragment may hold; the worker transport caps the whole reply at 8 MiB. */
    public const int LIMIT = 1048576;

    /** Runs $render and returns what it printed, leaving the caller's output buffers as they were. */
    public static function capture(\Closure $render): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $render();
            if (ob_get_level() <= $level) {
                throw new \RuntimeException('A utilities plugin closed its output boundary.');
            }
            while (ob_get_level() > $level + 1) {
                if (!ob_end_flush()) {
                    throw new \RuntimeException('Utilities plugin output could not be collected.');
                }
            }
            $output = (string) ob_get_contents();
            if (strlen($output) > self::LIMIT) {
                throw new \RuntimeException('Utilities plugin output exceeds its limit.');
            }

            return $output;
        } finally {
            while (ob_get_level() > $level) {
                if (!ob_end_clean()) {
                    break;
                }
            }
        }
    }
}
