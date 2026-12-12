<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony;

use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Domain\CollectorId;

/** Parses the ids[] a list submits and the selection and revisions its confirmation form posts back. */
final class CollectorSelection
{
    public const string INVALID = 'Invalid Data Collector selection.';

    /**
     * @return non-empty-list<int> ascending and distinct
     * @throws \InvalidArgumentException naming why the selection is refused
     */
    public static function ids(mixed $raw): array
    {
        if ($raw === null || $raw === [] || $raw === '') {
            throw new \InvalidArgumentException('Select at least one Data Collector.');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if (count($raw) > CollectorEditor::MAX_SELECTION) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $ids = [];
        foreach ($raw as $id) {
            // poller.id is an unsigned smallint.
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $id) !== 1 || (int) $id > CollectorId::MAX_ID) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * The posted selection must be the one in the URL, with one revision per collector.
     *
     * @param non-empty-list<int> $ids
     * @return array<int, string>
     */
    public static function revisions(array $ids, mixed $selection, mixed $revisions): array
    {
        try {
            $submitted = json_decode(is_string($selection) ? $selection : '', false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode(is_string($revisions) ? $revisions : '', true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $expected[(int) $id] = $revision;
        }
        return $expected;
    }
}
