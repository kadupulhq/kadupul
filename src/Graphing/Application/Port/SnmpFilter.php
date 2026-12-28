<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** One --snmp-field with the value or expression its indexes must have. */
final readonly class SnmpFilter
{
    public function __construct(public string $field, public ?string $value, public ?string $expression) {}

    /** Keep the raw expression for the database. Interface names often contain slashes. */
    public static function pattern(string $expression): ?string
    {
        if ($expression === '' || strlen($expression) > 50 || str_contains($expression, ';')) {
            return null;
        }

        // The legacy input rules exclude semicolons, so this delimiter cannot occur in the pattern.
        $pattern = ';' . $expression . ';i';

        return @preg_match($pattern, '') === false ? null : $pattern;
    }
}
