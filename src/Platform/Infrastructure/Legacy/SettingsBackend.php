<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Domain\Settings\SettingsChange;

/**
 * The procedural calls the settings worker makes, so SettingsRuntime holds the
 * page's rules and the worker script only binds them to lib/ functions.
 */
interface SettingsBackend
{
    /** The stored value, or null when the setting was never saved; local reads this collector's own database. */
    public function stored(string $name, bool $local): ?string;

    /**
     * Rows of a query a settings declaration names. The SQL comes from the
     * declaration (core or plugin code), never from the request.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql): array;

    /** @return array<string, string> installed locale => language name, as form_droplanguage() lists them */
    public function languages(): array;

    /** @return array<int, string> color id => hex, as form_color_dropdown() lists them */
    public function colors(): array;

    /** @return array<int, string> branch id => title of one tree's branches, as grow_dropdown_tree() lists them */
    public function treeBranches(int $treeId): array;

    /** is_usable_regex($expression, ''): whether an expression a 'regex' field holds can be applied as written. */
    public function usableRegex(string $expression): bool;

    /** Number of enabled data collectors. */
    public function collectors(): int;

    /**
     * Writes the change: settings rows in one transaction on the main
     * database, local rows on this collector's own, then the template account
     * and the login cache.
     */
    public function save(SettingsChange $change): void;

    /** snmpagent_global_settings_update(), then the global_settings_update plugin hook. */
    public function afterSave(): void;

    /**
     * Copies the rows to every enabled remote collector, as settings.php did.
     *
     * @param list<array{name: string, value: string}> $rows
     * @return array<int, string> collector id => 'replicated', 'skipped' (heartbeat too old) or 'failed'
     */
    public function replicate(array $rows): array;

    /** Clears the session's cached settings so the next page reads the new values. */
    public function forgetCachedSettings(): void;

    /**
     * The page's own phrases in the session language: title (for the tab
     * label given), save, test_email, test_email_results, local_paths and interval.
     *
     * @return array<string, string>
     */
    public function phrases(string $tabLabel): array;

    /** The legacy gettext translation of a message, formatted like __(). */
    public function translate(string $message, int|string ...$arguments): string;
}
