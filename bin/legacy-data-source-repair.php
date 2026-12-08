<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

// Applies one Data Source Troubleshooter repair. The Symfony route has
// authorized the data source; this worker only runs dsdebug_apply_repair(),
// which keeps the RRA containment and the stored-command checks.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/rrd.php';
require_once __DIR__ . '/../lib/dsdebug.php';

$status = 'failed';
$repaired = false;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 200, 2);
    if (!is_array($command) || array_keys($command) !== ['data_source'] || !is_int($command['data_source']) || $command['data_source'] < 1) {
        throw new RuntimeException('Invalid command');
    }
    $repaired = dsdebug_apply_repair($command['data_source']) === true;
    $status = 'ok';
} catch (Throwable $error) {
    cacti_log('ERROR: Data Source repair worker failed: ' . get_class($error), false, 'DSDEBUG');
}
ob_end_clean();
echo 'KADUPUL_DATA_SOURCE_REPAIR_RESULT=' . json_encode(['status' => $status, 'repaired' => $repaired], JSON_THROW_ON_ERROR) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
