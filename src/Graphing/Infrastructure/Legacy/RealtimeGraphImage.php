<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

/** The image the realtime poller renders for one session and graph inside the configured cache directory. */
final class RealtimeGraphImage
{
    private const string SESSION_HASH = '/\A[a-zA-Z0-9_-]{1,64}\z/';

    public static function path(string $directory, string $hash, int $graphId): string
    {
        if ($graphId < 1 || preg_match(self::SESSION_HASH, $hash) !== 1) {
            throw new \InvalidArgumentException('Invalid realtime graph image identity.');
        }

        // The generated name is a single entry of the cache directory, never a path below or above it.
        return $directory . '/' . basename('user_' . $hash . '_lgi_' . $graphId . '.png');
    }

    /** Only a regular file is read: a link placed in the cache directory could name any file the web server can read. */
    public static function read(string $path): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);

        return is_string($contents) ? $contents : null;
    }
}
