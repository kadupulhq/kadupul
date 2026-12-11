<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing runs before bin/legacy-console-handoff.php, which answers a
// non-CLI request with 404 before it reads input or loads Cacti.
// Reads and saves one Configuration > Settings tab. The worker presents
// settings.php (realm 15) to include/auth.php, so $settings and $tabs hold every
// config_settings plugin addition and labels use the session's language. Only
// data crosses back: never HTML, and never a stored password or secret.
// After an administrator changes this account's permissions, refresh the
// native permission caches in place, as the console home worker does.
// Otherwise is_realm_allowed() prints the legacy reload marker and exits.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'settings.php',
    'path' => 'page_path',
    'suffix' => '/settings.php',
    'keys' => ['operation', 'tab', 'fields'],
    'valid' => static fn(array $command): bool => in_array($command['operation'] ?? null, ['page', 'save', 'test_mail'], true)
        && array_key_exists('tab', $command)
        // The autoloader is not loaded yet; this is SettingsPage::isTab().
        && ($command['tab'] === null && $command['operation'] !== 'save' || is_string($command['tab']) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $command['tab']) === 1)
        && is_array($command['fields'] ?? null) && ($command['operation'] === 'save' || $command['fields'] === []),
    'realm' => 15,
    'run' => static function (array $command): array {
        require_once dirname(__DIR__) . '/lib/settings_worker.php';

        return settings_worker_run($command);
    },
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    'input_limit' => 1048576,
];
require __DIR__ . '/legacy-console-handoff.php';
