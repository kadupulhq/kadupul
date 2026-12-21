<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/** Common batch shape and identity contract; resource-specific bounds stay with callers. */
final class SelectionIds
{
    /**
     * IDs are admitted by the resource-specific caller before revision validation.
     *
     * @param array<int|string, mixed> $revisions
     * @return array<int, string>
     */
    public static function normalizeRevisions(array $revisions, string $identityError): array
    {
        $normalized = [];
        foreach ($revisions as $id => $revision) {
            if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                throw new \InvalidArgumentException($identityError);
            }
            $normalized[(int) $id] = $revision;
        }
        ksort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    /**
     * Validates a batch of 1 to 100 ids and returns them as a sorted list of unique integers.
     *
     * @param array<int|string, mixed> $ids
     * @param int $digits Maximum number of decimal digits per id.
     * @param int $maximum Largest allowed id.
     * @param string $cardinalityError Message used when the batch size is wrong.
     * @param string $identityError Message used when an id is malformed, repeated or the input is not a list.
     * @return list<int>
     * @throws \InvalidArgumentException
     */
    public static function normalize(array $ids, int $digits, int $maximum, string $cardinalityError, string $identityError): array
    {
        if ($ids === [] || count($ids) > 100) {
            throw new \InvalidArgumentException($cardinalityError);
        }
        if (!array_is_list($ids)) {
            throw new \InvalidArgumentException($identityError);
        }
        $normalized = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]{0,' . ($digits - 1) . '}\z/D', (string) $id) !== 1 || (int) $id > $maximum) {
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
}
