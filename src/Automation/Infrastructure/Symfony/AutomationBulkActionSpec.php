<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Symfony\Component\HttpFoundation\Response;

/**
 * What one bulk action on an automation list needs from AutomationBulkAction.
 * The messages are untranslated keys in the automation domain.
 */
final readonly class AutomationBulkActionSpec
{
    /**
     * @param array<string, mixed> $formOptions AutomationBulkActionType options
     * @param \Closure(non-empty-list<int>): array<string, mixed> $formData the selection's initial values besides its IDs and revisions
     * @param array<string, mixed> $routeParameters
     * @param array<string, mixed> $templateParameters
     * @param \Closure(non-empty-list<int>): array<int, array{name: string, revision: string}> $find the selected rows that exist, by ID
     * @param \Closure(int, non-empty-list<int>, array<int, string>, array<string, mixed>): ?Response $apply
     *     the actor, selection, revisions and submitted data; null returns to $returnRoute
     */
    public function __construct(
        public string $route,
        public array $routeParameters,
        public string $returnRoute,
        public array $formOptions,
        public \Closure $formData,
        public string $template,
        public array $templateParameters,
        public int $maxSelection,
        public int $maxId,
        public \Closure $find,
        public \Closure $apply,
        public string $empty,
        public string $tooMany,
        public string $invalid,
        public string $missing,
        public string $unavailable,
        public string $uncertain,
    ) {}
}
