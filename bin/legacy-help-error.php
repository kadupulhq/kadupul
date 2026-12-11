<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing reads input or loads Cacti before bin/legacy-console-handoff.php,
// which answers a non-CLI request with 404 first.

// help.php admitted the guest account, so the worker does too. include/auth.php
// would otherwise end an established guest session for a non-guest page.
// The caller has already admitted the viewer; the handoff rebinds the session.
$guest_account = true;
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'help.php',
    'path' => 'page_path',
    'suffix' => '/help.php',
    'keys' => ['report_page', 'report_status'],
    'valid' => static fn(array $command): bool => is_string($command['report_page'] ?? null) && strlen($command['report_page']) <= 16384
        && is_int($command['report_status'] ?? null),
    'realm' => null,
    'run' => static fn(array $command): array => (new \Kadupul\Platform\Infrastructure\Legacy\HelpErrorRuntime())
        ->report($command['report_page'], $command['report_status'], (string) $GLOBALS['config']['base_path']),
    'json' => 0,
];
require __DIR__ . '/legacy-console-handoff.php';
