<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The batch shape the template bulk actions share: 1 to 100 distinct ids, each with a SHA-256 revision. */
final class TemplateSelectionIds
{
    public const int MAX = 100;

    /**
     * @param array<mixed> $ids
     * @return list<int> ascending and distinct
     * @throws \InvalidArgumentException when there are not 1 to 100 ids, or one is malformed, repeated or beyond the column
     */
    public static function normalize(array $ids, int $idMax, string $cardinalityError, string $identityError): array
    {
        if ($ids === [] || count($ids) > self::MAX) {
            throw new \InvalidArgumentException($cardinalityError);
        }
        if (!array_is_list($ids)) {
            throw new \InvalidArgumentException($identityError);
        }
        $normalized = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $id) !== 1 || (int) $id > $idMax) {
                throw new \InvalidArgumentException($identityError);
            }
            $normalized[] = (int) $id;
        }
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw new \InvalidArgumentException($identityError);
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $revisions each checked to be a SHA-256 hash
     * @return array<int, string> keyed by id, ascending
     * @throws \InvalidArgumentException when a revision is not a SHA-256 hash
     */
    public static function revisions(array $revisions, string $identityError): array
    {
        $typed = [];
        foreach ($revisions as $id => $revision) {
            if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                throw new \InvalidArgumentException($identityError);
            }
            $typed[(int) $id] = $revision;
        }
        ksort($typed, SORT_NUMERIC);

        return $typed;
    }
}
