<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * What utilities.php answered: the page a utilities_action plugin printed, or
 * the menu. Fragments are trusted plugin output, served as printed; the menu
 * loads include/csrf.js, which adds the page token to their local forms. The
 * policies are the legacy page's own.
 */
final readonly class UtilityPage
{
    /**
     * @param list<UtilityMenuSection> $sections
     * @param list<array{text: string, error: bool}> $messages messages earlier requests raised, now consumed
     * @param string $csrfName the legacy CSRF field a plugin's POST entry carries, with $csrfToken, the page token
     * @param array<string, string> $policies
     * @param string $nonce the script nonce of those policies, for include/csrf.js
     */
    public function __construct(
        public ?string $document,
        public string $heading = '',
        public array $sections = [],
        public array $messages = [],
        public string $before = '',
        public string $after = '',
        public string $csrfName = '',
        public string $csrfToken = '',
        public array $policies = [],
        public string $nonce = '',
    ) {}

    /** Plugin markup that needs the legacy security policy to behave as before. */
    public function hasPluginMarkup(): bool
    {
        return $this->document !== null || $this->before !== '' || $this->after !== '';
    }
}
