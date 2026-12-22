<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony;

use Symfony\Component\HttpFoundation\Request;

/** Reads one submitted form value, which a client may send in any shape. */
final class SubmittedValue
{
    public static function string(mixed $value, string $default = ''): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : $default;
    }

    public static function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /** The page token of a legacy or plugin form: the header, then its field, then the deprecated field. */
    public static function pageToken(Request $request): ?string
    {
        $post = $request->request->all();
        foreach ([$request->headers->get('X-CSRF-Token'), $post['_csrf_token'] ?? null, $post['__csrf_magic'] ?? null] as $candidate) {
            if ($candidate !== null) {
                return is_string($candidate) && $candidate !== '' ? $candidate : null;
            }
        }

        return null;
    }

    /**
     * Whether every submitted one of $fields is a single value.
     *
     * @param array<mixed> $post
     * @param list<string> $fields
     */
    public static function areScalar(array $post, array $fields): bool
    {
        foreach ($fields as $field) {
            if (isset($post[$field]) && !is_scalar($post[$field])) {
                return false;
            }
        }

        return true;
    }
}
