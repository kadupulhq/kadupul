<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Navigation\Contract\Administration\ListSelection;
use Symfony\Component\HttpFoundation\Request;

/** What the Graph and Data Source bulk actions read from the list, the confirmation and the worker. */
final class BulkSelection
{
    /**
     * The selected ids: the confirmation posts them in its selection field, the list links them as id.
     *
     * @return list<int>|null distinct, [] when nothing is selected, null when malformed
     */
    public static function ids(Request $request, string $form, int $max): ?array
    {
        $posted = $request->request->all()[$form] ?? null;
        $raw = $request->isMethod('POST')
            ? (is_array($posted) ? ($posted['selection'] ?? null) : null)
            : ($request->query->all()['id'] ?? null);

        return ListSelection::idsFromText($raw, $max);
    }

    /**
     * The posted revisions, one for each selected id.
     *
     * @param list<int> $expectedIds
     * @return array<int, string>|null
     */
    public static function revisions(mixed $raw, array $expectedIds): ?array
    {
        return ListSelection::revisionsFromJson($raw, $expectedIds);
    }

    /**
     * The rows the confirmation names, with the revision each had when it was read.
     *
     * @return array{list<array<string, int|string>>, array<int, string>} each row has id and $label
     */
    public static function rows(mixed $raw, string $label): array
    {
        $rows = [];
        $revisions = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (is_array($row) && is_int($row['id'] ?? null) && is_string($row['revision'] ?? null)) {
                $rows[] = ['id' => $row['id'], $label => is_scalar($row[$label] ?? null) ? (string) $row[$label] : ''];
                $revisions[$row['id']] = $row['revision'];
            }
        }

        return [$rows, $revisions];
    }

    /** @return list<string> */
    public static function names(mixed $raw): array
    {
        return array_values(array_map(strval(...), array_filter(is_array($raw) ? $raw : [], is_scalar(...))));
    }

    /** @return array<int, string> */
    public static function choicesById(mixed $raw): array
    {
        $map = [];
        foreach (is_array($raw) ? $raw : [] as $id => $label) {
            if ((is_int($id) || preg_match('/\A-?[0-9]+\z/', $id) === 1) && is_scalar($label)) {
                $map[(int) $id] = (string) $label;
            }
        }

        return $map;
    }

    /** @return array<string, int> the whole numbers of a worker's named values */
    public static function integers(mixed $raw): array
    {
        return array_filter(is_array($raw) ? $raw : [], static fn(mixed $value, int|string $name): bool => is_int($value) && is_string($name), ARRAY_FILTER_USE_BOTH);
    }
}
