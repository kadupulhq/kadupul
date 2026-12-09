<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Lists the RRD files an RRDtool proxy stores, the read rrdcleaner.php's
// rescan made. Nothing is written here; the caller records the listing.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once $config['base_path'] . '/lib/rrd.php';

$status = 'failed';
$listing = '';
require_once __DIR__ . '/worker-io.php';
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 64, 2);
    if ($command !== []) {
        throw new RuntimeException('Invalid command');
    }
    if (!rrdtool_uses_proxy()) {
        // config.php forces local storage; the caller scans the RRA directory.
        $status = 'local';
    } else {
        $pipe = rrd_init();
        if ($pipe !== false) {
            rrdtool_execute('setcnn timeout off', false, RRDTOOL_OUTPUT_NULL, $pipe, 'POLLER');
            $scan = rrdtool_execute('rrd-list', false, RRDTOOL_OUTPUT_STDOUT, $pipe, 'POLLER');
            rrd_close($pipe);
            if (is_string($scan)) {
                $listing = $scan;
                $status = 'ok';
            }
        }
    }
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('ERROR: RRD file listing worker failed: ' . get_class($error), false, 'WEBLOG');
}
ob_end_clean();
echo 'KADUPUL_RRD_FILE_LIST_RESULT=' . json_encode(['status' => $status, 'listing' => $listing], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($status === 'failed' ? 1 : 0);
