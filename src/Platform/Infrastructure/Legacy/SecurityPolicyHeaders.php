<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/** The policy headers a legacy worker may hand back to the response. */
final class SecurityPolicyHeaders
{
    /**
     * @param array<mixed> $headers
     * @return array<string, string>
     * @throws \RuntimeException With $error for any other header name, or a value unfit for one header line.
     */
    public static function accepted(array $headers, string $error): array
    {
        $policies = [];
        foreach ($headers as $name => $value) {
            if (!in_array($name, ['Content-Security-Policy', 'Content-Security-Policy-Report-Only'], true)
                || !is_string($value) || strlen($value) > 16384 || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0) {
                throw new \RuntimeException($error);
            }
            $policies[$name] = $value;
        }

        return $policies;
    }
}
