<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Domain\Help;

/** The documentation page a help request names, reduced as help.php reduced it. */
final readonly class HelpPageName
{
    private const array DROP = ['(', ')', '^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*'];
    private const array REPLACE = ['', '', ' ', ' ', ' ', ' ', '', '', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' '];

    /** sanitize_search_string() and then basename(), the reduction help.php applied before any lookup. */
    public static function fromRequest(string $requested): string
    {
        $value = (string) preg_replace('/[\n\r]/is', ' ', $requested);
        $value = (string) preg_replace('/\b&[a-z]+;\b/', ' ', $value);
        $value = (string) preg_replace('/\b[a-z0-9]+:\/\/[a-z0-9\.\-]+(\/[a-z0-9\?\.%_\-\+=&\/]+)?/', ' ', $value);
        foreach (self::DROP as $index => $character) {
            $value = str_replace($character, self::REPLACE[$index], $value);
        }

        return basename($value);
    }
}
