<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing reads input or loads Cacti before bin/legacy-console-handoff.php,
// which answers a non-CLI request with 404 first.

// link.php served guest sessions, so the worker keeps an established guest
// session. about.php has no realm; the runtime rechecks the link's own realm.
$guest_account = true;
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'about.php',
    'path' => 'page_path',
    'suffix' => '/about.php',
    'keys' => ['link_id'],
    'valid' => static fn(array $command): bool => is_int($command['link_id'] ?? null) && $command['link_id'] > 0 && $command['link_id'] <= 16777215,
    'realm' => null,
    'run' => static fn(array $command): array => (new \Kadupul\Navigation\Infrastructure\Legacy\ExternalLinkContentRuntime())
        ->render($command['link_id'], (string) $GLOBALS['config']['base_path'], $GLOBALS['config']),
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
];
require __DIR__ . '/legacy-console-handoff.php';
