<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract\Administration;

/**
 * The rows an administration list sends to a bulk action, and the revision of
 * each one that the confirmation page sends back.
 */
final class ListSelection
{
    /**
     * The rows as ids[] in the query or the form, or a single id.
     *
     * @return list<int>|null null when an entry is not a decimal id of at most $max
     */
    public static function ids(mixed $raw, int $max): ?array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : ($raw === null ? [] : [$raw]) as $id) {
            if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $id) !== 1 || (int) $id > $max) {
                return null;
            }
            $ids[(int) $id] = (int) $id;
        }

        return array_values($ids);
    }

    /**
     * The rows as ids[], or as the comma-separated value of a hidden field.
     *
     * @return list<int>|null null when the value is neither, or an entry is not a decimal id of at most $max
     */
    public static function idsFromText(mixed $raw, int $max): ?array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            return self::ids(explode(',', $raw), $max);
        }

        return is_array($raw) && array_is_list($raw) ? self::ids($raw, $max) : null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>|null null unless $raw holds one revision for each of $ids and nothing else
     */
    public static function revisions(mixed $raw, array $ids): ?array
    {
        if (!is_array($raw) || count($raw) !== count($ids)) {
            return null;
        }
        $revisions = [];
        foreach ($ids as $id) {
            $revision = $raw[$id] ?? null;
            if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                return null;
            }
            $revisions[$id] = $revision;
        }

        return $revisions;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>|null null unless $raw is a JSON object holding one revision for each of $ids and nothing else
     */
    public static function revisionsFromJson(mixed $raw, array $ids): ?array
    {
        if (!is_string($raw)) {
            return null;
        }
        try {
            return self::revisions(json_decode($raw, true, 4, JSON_THROW_ON_ERROR), $ids);
        } catch (\JsonException) {
            return null;
        }
    }
}
