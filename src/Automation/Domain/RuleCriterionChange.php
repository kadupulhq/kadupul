<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** A validated criterion, ready for the columns of its kind. */
final readonly class RuleCriterionChange
{
    /** The width of the field, pattern, search_pattern and replace_pattern columns in cacti.sql. */
    public const int TEXT_LENGTH = 255;
    /** automation_*_items.sequence is an unsigned smallint. */
    public const int SEQUENCE_MAX = 65535;
    /** TREE_ORDERING_* in include/global_constants.php. */
    public const array SORT_TYPES = [0, 1, 2, 3, 4];

    /** @param array<string, int|string> $columns */
    private function __construct(public RuleCriteriaKind $kind, private array $columns) {}

    /**
     * A Device Selection, Graph Creation or Object Selection criterion. A right
     * bracket closes a group and carries no field, operator or pattern.
     */
    public static function selection(RuleCriteriaKind $kind, RuleOperation $operation, string $field, RuleOperator $operator, string $pattern): self
    {
        if (!$kind->isSelection()) {
            throw new \LogicException('A Tree Creation criterion has its own shape.');
        }
        if ($operation === RuleOperation::RightBracket) {
            return new self($kind, ['operation' => $operation->value, 'field' => '', 'operator' => RuleOperator::None->value, 'pattern' => '']);
        }
        return new self($kind, [
            'operation' => $operation->value,
            'field' => self::text($field, 'field', required: false),
            'operator' => $operator->value,
            'pattern' => self::text($pattern, 'pattern', required: false),
        ]);
    }

    /** A Tree Creation criterion; field 0 is a fixed string and has no replacement pattern. */
    public static function treeCreation(string $field, int $sortType, bool $propagate, string $search, string $replace): self
    {
        if (!in_array($sortType, self::SORT_TYPES, true)) {
            throw new RuleCriterionRejected('Choose a Sorting Type.', [], 'sort_type');
        }
        $fixed = $field === '0';
        return new self(RuleCriteriaKind::TreeCreation, [
            'field' => self::text($field, 'field', required: false),
            'sort_type' => $sortType,
            'propagate_changes' => $propagate ? 'on' : '',
            'search_pattern' => self::text($search, 'search_pattern', required: true),
            'replace_pattern' => $fixed ? '' : self::text($replace, 'replace_pattern', required: false),
        ]);
    }

    /** @return array<string, int|string> */
    public function columns(): array
    {
        return $this->columns;
    }

    /** An empty field only has meaning as a standalone grouping token. */
    public function requireField(): void
    {
        if (!$this->kind->permitsField($this->field()) || ($this->field() === '' && !in_array(
            $this->columns['operation'] ?? null,
            [RuleOperation::LeftBracket->value, RuleOperation::RightBracket->value],
            true,
        ))) {
            throw new RuleCriterionRejected('Enter a value.', [], 'field');
        }
    }

    public function field(): string
    {
        return (string) $this->columns['field'];
    }

    private static function text(string $value, string $field, bool $required): string
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new RuleCriterionRejected('Enter single-line text.', [], $field);
        }
        if ($required && $value === '') {
            throw new RuleCriterionRejected('Enter a value.', [], $field);
        }
        if (mb_strlen($value) > self::TEXT_LENGTH) {
            throw new RuleCriterionRejected('Enter at most %count% characters.', ['%count%' => (string) self::TEXT_LENGTH], $field);
        }
        return $value;
    }
}
