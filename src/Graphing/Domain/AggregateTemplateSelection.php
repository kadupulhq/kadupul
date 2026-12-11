<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A batch of 1 to 100 aggregate templates for Delete, each paired with the
 * revision the confirmation page showed. The revision covers the template's
 * columns and the number of aggregate graphs that use it, so a delete
 * confirmed before a graph was created from the template, or detached from it, goes stale.
 */
final readonly class AggregateTemplateSelection
{
    public const int MAX = 100;
    /** aggregate_graph_templates.id is an unsigned int. */
    public const int ID_MAX = 4294967295;
    /** The columns of aggregate_graph_templates the revision covers. */
    public const array REVISION_COLUMNS = ['id', 'name', 'graph_template_id', 'gprint_prefix', 'gprint_format', 'graph_type', 'total', 'total_type', 'total_prefix', 'order_type', 'user_id'];

    /** @var array<int, string> SHA-256 revision tokens keyed by aggregate template id, ascending */
    public array $revisions;

    /**
     * @param array<int|string, mixed> $revisions each checked to be a SHA-256 hash before it is kept
     * @throws \InvalidArgumentException when the ids or revisions are invalid
     */
    public function __construct(array $revisions)
    {
        self::validateIds(array_keys($revisions));
        $typed = [];
        foreach ($revisions as $id => $revision) {
            if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                throw new \InvalidArgumentException('Invalid aggregate template selection.');
            }
            $typed[(int) $id] = $revision;
        }
        ksort($typed, SORT_NUMERIC);
        $this->revisions = $typed;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int> ascending and distinct
     * @throws \InvalidArgumentException when there are not 1 to 100 ids, or one is malformed, repeated or beyond the column
     */
    public static function validateIds(array $ids): array
    {
        if ($ids === [] || count($ids) > self::MAX) {
            throw new \InvalidArgumentException('Select between 1 and 100 aggregate templates.');
        }
        if (!array_is_list($ids)) {
            throw new \InvalidArgumentException('Invalid aggregate template selection.');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $id) !== 1 || (int) $id > self::ID_MAX) {
                throw new \InvalidArgumentException('Invalid aggregate template selection.');
            }
            $normalized[] = (int) $id;
        }
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw new \InvalidArgumentException('Invalid aggregate template selection.');
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->revisions);
    }

    /**
     * The revision of a stored row and the number of aggregate graphs that use it.
     *
     * @param array<string, mixed> $row
     */
    public static function revision(array $row, int $graphs): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[$column] = is_int($value) || is_string($value) ? (string) $value : null;
        }
        $values['graphs'] = (string) $graphs;

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
