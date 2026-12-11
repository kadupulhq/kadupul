<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing reads input or loads Cacti before bin/legacy-console-handoff.php,
// which answers a non-CLI request with 404 first.

// clog.php and clog_user.php admitted the guest account, so the worker keeps
// an established guest session. about.php has no realm; the runtime rechecks
// Log Administration or Log Viewing. Only text and the escaped, linked line
// markup return; the caller reduces each line to text and links.
$guest_account = true;
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'about.php',
    'path' => 'page_path',
    'suffix' => '/about.php',
    'keys' => ['administrator', 'filters', 'clear'],
    'valid' => static fn(array $command): bool => is_bool($command['administrator'] ?? null) && is_bool($command['clear'] ?? null)
        && is_array($command['filters'] ?? null) && count($command['filters']) <= 8
        && array_all($command['filters'], static fn(mixed $value, mixed $key): bool => is_string($key) && is_string($value)),
    'realm' => null,
    'run' => static fn(array $command): array => (new \Kadupul\Platform\Infrastructure\Legacy\LogViewRuntime())
        ->view($command['administrator'], $command['filters'], $command['clear']),
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
];
require __DIR__ . '/legacy-console-handoff.php';
