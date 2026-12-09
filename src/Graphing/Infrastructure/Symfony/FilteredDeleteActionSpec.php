<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Graphing\Domain\GprintPreset;
use Kadupul\Graphing\Domain\PaletteColor;

/**
 * What the delete confirmation of one filtered Graphing list needs from
 * FilteredDeleteAction. The messages are untranslated keys in $domain.
 */
final readonly class FilteredDeleteActionSpec
{
    /**
     * @param class-string<\Symfony\Component\Form\FormTypeInterface<array<string, mixed>>> $formType
     * @param \Closure(\Throwable): ?int $denial the 401 or 403 an access-denied exception of the feature answers with; null for any other error
     * @param \Closure(array<string, mixed>): array<int|string, mixed> $filters the list filters carried in the query, as route parameters
     * @param \Closure(list<int>): array<GprintPreset|PaletteColor> $find the selected rows that exist
     * @param \Closure(int, list<int>, array<int|string, mixed>): void $delete the actor, the selection and the revisions the form showed
     */
    public function __construct(
        public string $domain,
        public string $route,
        public string $listRoute,
        public string $formType,
        public string $template,
        public int $maxSelection,
        public \Closure $denial,
        public \Closure $filters,
        public \Closure $find,
        public \Closure $delete,
        public string $invalid,
        public string $unavailable,
        public string $missing,
        public string $unexpected,
        public string $changed,
        public string $inUse,
        public string $uncertain,
    ) {}
}
