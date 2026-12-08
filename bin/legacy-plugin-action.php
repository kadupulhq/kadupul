<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing runs before bin/legacy-console-handoff.php, which answers a
// non-CLI request with 404 before it reads input or loads Cacti.
// The caller has admitted Plugin Management and checked the form's CSRF token
// on a POST. The handoff rechecks realm 101 in this session; the runtime then
// runs the plugin's own setup.php code in this process, as plugins.php did.
// Refresh native permission caches in place, as the console home worker does.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'about.php',
    'path' => 'page_path',
    'suffix' => '/about.php',
    'keys' => ['action', 'directory'],
    'valid' => static fn(array $command): bool => in_array($command['action'] ?? null, ['install', 'uninstall', 'enable', 'disable', 'moveup', 'movedown', 'remote_enable', 'remote_disable'], true)
        && is_string($command['directory'] ?? null) && preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $command['directory']) === 1,
    'realm' => 101,
    'run' => static fn(array $command): array => (new \Kadupul\Extensions\Infrastructure\Legacy\PluginManagementRuntime())->apply($command['action'], $command['directory']),
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    // A realm revoked since the parent admitted the actor answers as a typed
    // denial, which the parent renders as 403.
    'realm_denial' => true,
];
require __DIR__ . '/legacy-console-handoff.php';
