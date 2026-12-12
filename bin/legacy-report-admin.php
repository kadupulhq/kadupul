<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Nothing reads input or loads Cacti before bin/legacy-console-handoff.php,
// which answers a non-CLI request with 404 first.

// include/auth.php admits reports_admin.php as realm 21, then every report is rechecked.
// After an administrator changes the account, include/auth.php would print a
// reload marker and exit; a worker cannot reload, so refresh the cached grants
// in place, as the console home worker does. The realm check then reads them anew.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'reports_admin.php',
    'path' => 'page_path',
    'suffix' => '/reports_admin.php',
    'keys' => ['operation', 'reports', 'kind', 'term', 'filters'],
    'valid' => static fn(array $command): bool => is_string($command['operation'] ?? null),
    'realm' => 21,
    'run' => static function (array $command): array {
        // lib/html_reports.php ran at global scope on the native page, and its
        // file-scope field arrays read these global_arrays.php values.
        $alignment = $GLOBALS['alignment'];
        $attach_types = $GLOBALS['attach_types'];
        $reports_interval = $GLOBALS['reports_interval'];

        require_once dirname(__DIR__) . '/lib/reports.php';
        require_once dirname(__DIR__) . '/lib/html_reports.php';

        // The runtime class autoloads only after include/auth.php has run.
        if (!\Kadupul\Reporting\Infrastructure\Legacy\ReportWorkerRuntime::valid($command)) {
            throw new InvalidArgumentException('Invalid report command.');
        }

        return (new \Kadupul\Reporting\Infrastructure\Legacy\ReportWorkerRuntime())->run($command, $command['actor']);
    },
    'json' => 0,
];
require __DIR__ . '/legacy-console-handoff.php';
