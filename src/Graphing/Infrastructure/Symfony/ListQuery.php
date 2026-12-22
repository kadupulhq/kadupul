<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

/**
 * The query values the graphing lists and editors accept. Each reader returns null for a
 * value it refuses, so the page can answer with its own message.
 */
final class ListQuery
{
    /** The longest regular expression validate_is_regex() accepts. */
    private const int MAX_PATTERN_BYTES = 50;

    /** A search string the list columns can hold. */
    public static function search(mixed $raw): ?string
    {
        return is_string($raw) && !str_contains($raw, "\0") && mb_check_encoding($raw, 'UTF-8') && mb_strlen($raw, 'UTF-8') <= 255 ? $raw : null;
    }

    /**
     * A search string that the database reads as a regular expression, or empty. It is not
     * compiled here: the list's worker does that, under the match limits of
     * validate_is_regex(), and refuses the list when it is not an expression.
     */
    public static function pattern(mixed $raw): ?string
    {
        $search = self::search($raw);

        return $search !== null && strlen($search) <= self::MAX_PATTERN_BYTES && !str_contains($search, ';') ? $search : null;
    }

    /** -1 (any), 0 (none) or an id. */
    public static function filterId(mixed $raw, int $max): ?int
    {
        return self::integer($raw, '/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $max);
    }

    /** 0 (none) or an id. */
    public static function optionalId(mixed $raw, int $max): ?int
    {
        return self::integer($raw, '/\A(?:0|[1-9][0-9]{0,9})\z/', $max);
    }

    public static function positive(mixed $raw, int $max): ?int
    {
        return self::integer($raw, '/\A[1-9][0-9]{0,5}\z/', $max);
    }

    /** An on/off filter as a list form submits it. */
    public static function flag(mixed $raw): ?bool
    {
        return in_array($raw, ['', '0', '1', 'true', 'false', 'on'], true) ? in_array($raw, ['1', 'true', 'on'], true) : null;
    }

    /**
     * The paging and sorting of a list.
     *
     * @param array<mixed> $query
     * @param list<string> $sorts
     * @return array{rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    public static function view(array $query, array $sorts, string $defaultSort): ?array
    {
        $rows = self::positive($query['rows'] ?? '25', 100);
        $page = self::positive($query['page'] ?? '1', 99999);
        $column = $query['sort_column'] ?? $defaultSort;
        $direction = $query['sort_direction'] ?? 'ASC';
        if (!in_array($rows, [10, 25, 50, 100], true) || $page === null
            || !is_string($column) || !in_array($column, $sorts, true)
            || !is_string($direction) || !in_array($direction, ['ASC', 'DESC'], true)) {
            return null;
        }

        return ['rows' => $rows, 'page' => $page, 'sort_column' => $column, 'sort_direction' => $direction];
    }

    private static function integer(mixed $raw, string $pattern, int $max): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }

        return is_string($raw) && preg_match($pattern, $raw) === 1 && (int) $raw <= $max ? (int) $raw : null;
    }
}
