<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing runs before bin/legacy-console-handoff.php, which answers a
// non-CLI request with 404 before it reads input or loads Cacti.
// The caller has admitted Plugin Management. The handoff rechecks realm 101
// in this session before the runtime reads plugins/ and plugin_config.
// Refresh native permission caches in place, as the console home worker does.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'about.php',
    'path' => 'page_path',
    'suffix' => '/about.php',
    'keys' => ['filters', 'clear'],
    'valid' => static fn(array $command): bool => is_array($command['filters'] ?? null) && count($command['filters']) <= 6
        && array_diff(array_keys($command['filters']), ['rows', 'page', 'filter', 'sort_column', 'sort_direction', 'state']) === []
        && array_all($command['filters'], static fn(mixed $value): bool => is_string($value) && strlen($value) <= 255)
        && is_bool($command['clear'] ?? null),
    'realm' => 101,
    'run' => static fn(array $command): array => (new \Kadupul\Extensions\Infrastructure\Legacy\PluginManagementRuntime())->catalog($command['filters'], $command['clear']),
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    // A realm revoked since the parent admitted the actor answers as a typed
    // denial, which the parent renders as 403.
    'realm_denial' => true,
];
require __DIR__ . '/legacy-console-handoff.php';
