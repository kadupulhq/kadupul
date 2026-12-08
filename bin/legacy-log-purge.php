<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing reads input or loads Cacti before bin/legacy-console-handoff.php,
// which answers a non-CLI request with 404 first.

// The caller has admitted Log Administration and checked the form's CSRF
// token on a POST. The runtime rechecks realm 18 in this session.
$guest_account = true;
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'about.php',
    'path' => 'page_path',
    'suffix' => '/about.php',
    'keys' => ['filename'],
    'valid' => static fn(array $command): bool => is_string($command['filename'] ?? null) && $command['filename'] !== ''
        && strlen($command['filename']) <= 255 && $command['filename'] === basename($command['filename']),
    'realm' => null,
    'run' => static fn(array $command): array => (new \Kadupul\Platform\Infrastructure\Legacy\LogPurgeRuntime())->purge($command['filename']),
    'json' => 0,
];
require __DIR__ . '/legacy-console-handoff.php';
