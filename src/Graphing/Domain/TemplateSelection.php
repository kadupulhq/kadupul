<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A batch of 1 to 100 templates for a bulk action, each paired with the
 * revision the confirmation page showed. Each kind of template supplies its
 * id bound, the columns its revision covers and its two error messages.
 */
abstract readonly class TemplateSelection
{
    public const int MAX = TemplateSelectionIds::MAX;
    /** The largest id the template table's key column holds. */
    public const int ID_MAX = 0;
    /** @var list<string> The template columns the revision covers. */
    public const array REVISION_COLUMNS = [];
    protected const string CARDINALITY_ERROR = 'Select between 1 and 100 templates.';
    protected const string IDENTITY_ERROR = 'Invalid template selection.';

    /** @var array<int, string> SHA-256 revision tokens keyed by template id, ascending */
    public array $revisions;

    /**
     * @param array<int|string, mixed> $revisions each checked to be a SHA-256 hash before it is kept
     * @throws \InvalidArgumentException when the ids or revisions are invalid
     */
    final public function __construct(array $revisions)
    {
        static::validateIds(array_keys($revisions));
        $this->revisions = TemplateSelectionIds::revisions($revisions, static::IDENTITY_ERROR);
    }

    /**
     * @param array<mixed> $ids
     * @return list<int> ascending and distinct
     * @throws \InvalidArgumentException when there are not 1 to 100 ids, or one is malformed, repeated or beyond the column
     */
    final public static function validateIds(array $ids): array
    {
        return TemplateSelectionIds::normalize($ids, static::ID_MAX, static::CARDINALITY_ERROR, static::IDENTITY_ERROR);
    }

    /** @return list<int> */
    final public function ids(): array
    {
        return array_keys($this->revisions);
    }

    /**
     * The revision of a stored row and the number of graphs that use it.
     *
     * @param array<string, mixed> $row
     */
    final public static function revision(array $row, int $graphs): string
    {
        $values = [];
        foreach (static::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[$column] = is_int($value) || is_string($value) ? (string) $value : null;
        }
        $values['graphs'] = (string) $graphs;

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
