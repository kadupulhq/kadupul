<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

// Lists the output columns of a data query's XML file for the association
// editor. get_data_query_array() owns the path substitution and the resource
// tree containment, so a path it refuses reads as a missing file.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_query.php';

$status = 'failed';
$result = [];
try {
    $xml = get_data_query_array(\Kadupul\LegacyWorker\read_data_query_id());
    $fields = [];
    // data_queries.php offered the output and input-output columns, labelled "name (description)".
    foreach (\Kadupul\LegacyWorker\data_query_columns($xml, ['output', 'input-output']) as $name => $label) {
        $fields[$name] = $name . ' (' . $label . ')';
    }
    $result = ['xml' => is_array($xml) && $xml !== [] ? 'found' : 'missing', 'fields' => $fields];
    $status = 'ok';
} catch (Throwable $error) {
    cacti_log('ERROR: Data query fields worker failed: ' . get_class($error), false, 'WEBLOG');
}
if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    exit(1);
}
echo 'KADUPUL_DATA_QUERY_FIELDS_RESULT=' . json_encode(['status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
