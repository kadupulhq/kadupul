<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Domain\TemplateSelectionIds;

/**
 * What the template bulk action pages do the same way: read the selection the list put in the
 * query string, and check the selection and revisions a confirmation posted against it.
 */
final class TemplateSelectionForm
{
    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused.
     *
     * @param callable(array<mixed>): list<int> $validate the selection's own id check, which throws \InvalidArgumentException
     * @return list<int> ascending and distinct
     * @throws \InvalidArgumentException with $none or $tooMany for an empty or oversized selection, and $invalid for a malformed one
     */
    public static function ids(mixed $raw, string $none, string $tooMany, string $invalid, callable $validate): array
    {
        if ($raw === null || $raw === []) {
            throw new \InvalidArgumentException($none);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException($invalid);
        }
        if (count($raw) > TemplateSelectionIds::MAX) {
            throw new \InvalidArgumentException($tooMany);
        }
        foreach ($raw as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException($invalid);
            }
        }
        try {
            // A repeated checkbox is one template.
            return $validate(array_values(array_unique($raw)));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException($invalid);
        }
    }

    /**
     * The posted selection must be the one in the URL, with one revision per selected template.
     *
     * @param list<int> $ids
     * @return array<int, string>
     * @throws \InvalidArgumentException
     */
    public static function revisions(array $ids, string $selection, string $revisions, string $invalid): array
    {
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException($invalid);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException($invalid);
        }

        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException($invalid);
            }
            $expected[(int) $id] = $revision;
        }

        return $expected;
    }

    /** @param array<mixed> $data */
    public static function field(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        // A choice whose values are numbers hands back the number, not its text.
        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }
}
