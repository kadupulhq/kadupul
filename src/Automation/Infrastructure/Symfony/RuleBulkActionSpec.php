<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\TreeRule;

/**
 * What the bulk actions on one kind of automation rule need from
 * RuleBulkAction. The messages are untranslated keys in $domain.
 */
final readonly class RuleBulkActionSpec
{
    /**
     * @param class-string<\Symfony\Component\Form\FormTypeInterface<array<string, mixed>>> $formType
     * @param bool $duplicate whether the form asks for a name format, which the closure then receives
     * @param \Closure(list<int>): array<int, GraphRule|TreeRule> $find the selected rules that exist, keyed by ID
     * @param \Closure(list<int>, array<int, string>, string): void $apply the selection, the revisions and the submitted name format
     */
    public function __construct(
        public string $domain,
        public string $route,
        public string $returnRoute,
        public string $formType,
        public string $template,
        public bool $duplicate,
        public string $nameFormat,
        public int $maxSelection,
        public \Closure $find,
        public \Closure $apply,
        public string $empty,
        public string $tooMany,
        public string $invalid,
        public string $unexpected,
        public string $missing,
        public string $unavailable,
        public string $uncertain,
    ) {}
}
