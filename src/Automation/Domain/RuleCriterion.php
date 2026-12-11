<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/**
 * One stored criterion. The values are the columns of its kind
 * (RuleCriteriaKind::valueColumns()) as text, as the legacy list printed them.
 */
final readonly class RuleCriterion
{
    /** @param array<string, string> $values */
    public function __construct(
        public int $id,
        public int $ruleId,
        public int $sequence,
        public array $values,
        public string $revision,
    ) {}

    public function value(string $column): string
    {
        return $this->values[$column] ?? '';
    }

    /**
     * Digest of what an editor shows. The sequence is left out, so reordering
     * does not invalidate an open editor.
     *
     * @param array<string, mixed> $row the item row
     */
    public static function revisionOf(RuleCriteriaKind $kind, array $row): string
    {
        $values = [];
        foreach (['id', 'rule_id', ...$kind->valueColumns()] as $column) {
            $value = $row[$column] ?? null;
            $values[] = $value === null ? null : (is_scalar($value) ? (string) $value : '');
        }
        return hash('sha256', json_encode([$kind->value, $values], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Digest of the order a move was shown against.
     *
     * @param list<array<string, mixed>> $rows id and sequence of every criterion of the list, in list order
     */
    public static function orderOf(array $rows): string
    {
        return hash('sha256', json_encode(array_map(
            static fn(array $row): array => [is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0, is_numeric($row['sequence'] ?? null) ? (int) $row['sequence'] : 0],
            $rows,
        ), JSON_THROW_ON_ERROR));
    }
}
