<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

/**
 * What an old graphing list link carries to its Symfony list. A value the list would not
 * accept is left out, so the list's own default applies.
 */
final class LegacyListParams
{
    /**
     * The id filters the link narrows the list by; -1 (any) is the default and is left out.
     *
     * @param array<mixed> $query
     * @param list<string> $keys
     * @return array<string, string>
     */
    public static function ids(array $query, array $keys, ?int $max): array
    {
        return array_filter(self::filters($query, $keys, $max ?? PHP_INT_MAX), static fn(string $value): bool => $value !== '-1');
    }

    /**
     * The numeric filters the link carries, -1 (any) included.
     *
     * @param array<mixed> $query
     * @param list<string> $keys
     * @return array<string, string>
     */
    public static function filters(array $query, array $keys, int $max): array
    {
        $params = [];
        foreach ($keys as $key) {
            $value = $query[$key] ?? null;
            if (is_string($value) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $value) === 1 && (int) $value <= $max) {
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /**
     * What an old "new record" link preselects.
     *
     * @param array<mixed> $query
     * @return array<string, string>
     */
    public static function newRecord(array $query, int $max): array
    {
        $host = $query['host_id'] ?? null;

        return (is_string($host) && preg_match('/\A[1-9][0-9]{0,9}\z/', $host) === 1 && (int) $host <= $max ? ['host_id' => $host] : [])
            + (in_array($query['new'] ?? null, ['1', 1], true) ? ['untemplated' => '1'] : []);
    }

    /**
     * @param array<mixed> $query
     * @return array<string, string>
     */
    public static function orphans(array $query): array
    {
        return in_array($query['orphans'] ?? null, ['1', 'true', 'on'], true) ? ['orphans' => '1'] : [];
    }

    /**
     * @param array<mixed> $query
     * @param list<string> $allowed
     * @return array<string, string>
     */
    public static function oneOf(array $query, string $key, array $allowed): array
    {
        $value = $query[$key] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? [$key => $value] : [];
    }

    /**
     * @param array<mixed> $query
     * @return array<string, string>
     */
    public static function search(array $query, string $key): array
    {
        $value = $query[$key] ?? null;

        return is_string($value) && $value !== '' && !str_contains($value, "\0") && mb_strlen($value, 'UTF-8') <= 255 ? [$key => $value] : [];
    }

    /**
     * A search that the list reads as a regular expression.
     *
     * @param array<mixed> $query
     * @return array<string, string>
     */
    public static function pattern(array $query, string $key): array
    {
        $value = $query[$key] ?? null;
        $value = ListQuery::pattern(is_string($value) ? self::decodedSearch($value) : null);

        return $value === null || $value === '' ? [] : [$key => $value];
    }

    /** The old filter scripts sent the search in base64; a plain value passes through. */
    public static function decodedSearch(string $search): string
    {
        if (preg_match('/\A[a-zA-Z0-9\/+]*={0,2}\z/', $search) !== 1) {
            return $search;
        }
        $decoded = base64_decode($search, true);

        return $decoded !== false && base64_encode($decoded) === $search && mb_check_encoding($decoded, 'UTF-8') ? $decoded : $search;
    }

    /**
     * The paging and sorting.
     *
     * @param array<mixed> $query
     * @param list<string> $sorts
     * @return array<string, string>
     */
    public static function view(array $query, array $sorts): array
    {
        $page = $query['page'] ?? null;

        return self::oneOf($query, 'rows', ['10', '25', '50', '100'])
            + (is_string($page) && preg_match('/\A[1-9][0-9]{0,4}\z/', $page) === 1 && $page !== '1' ? ['page' => $page] : [])
            + self::oneOf($query, 'sort_column', $sorts)
            + self::oneOf($query, 'sort_direction', ['ASC', 'DESC']);
    }
}
