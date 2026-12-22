<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Lists the input columns of a data query's XML file for the graph rule
// editor. get_data_query_array() owns the path substitution and the resource
// tree containment, so a path it refuses reads as a missing file.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_query.php';
require_once __DIR__ . '/worker-io.php';

$status = 'failed';
$result = [];
try {
    $query = \Kadupul\LegacyWorker\read_data_query_id();
    $fields = [];
    // Graph creation rules can match only input and bidirectional fields.
    foreach (\Kadupul\LegacyWorker\data_query_columns(get_data_query_array($query), ['input', 'input-output']) as $name => $label) {
        $fields[$name] = $name . ' - ' . $label;
    }
    $result = ['query_id' => $query, 'fields' => $fields];
    $status = 'ok';
} catch (Throwable $error) {
    cacti_log('ERROR: Data query fields worker failed: ' . get_class($error), false, 'WEBLOG');
}
if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    exit(1);
}
echo 'KADUPUL_AUTOMATION_RULE_FIELDS_RESULT=' . json_encode(['status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
