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
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 200, 2);
    if (!is_array($command) || array_keys($command) !== ['snmp_query_id'] || !is_int($command['snmp_query_id']) || $command['snmp_query_id'] < 1) {
        throw new RuntimeException('Invalid command');
    }
    $xml = get_data_query_array($command['snmp_query_id']);
    $fields = [];
    foreach (is_array($xml['fields'] ?? null) ? $xml['fields'] : [] as $name => $field) {
        // Graph creation rules can match only input and bidirectional fields.
        if (is_array($field) && in_array($field['direction'] ?? null, ['input', 'input-output'], true)) {
            $fields[(string) $name] = (string) $name . ' - ' . (is_scalar($field['name'] ?? null) ? (string) $field['name'] : '');
        }
    }
    $result = ['query_id' => $command['snmp_query_id'], 'fields' => $fields];
    $status = 'ok';
} catch (Throwable $error) {
    cacti_log('ERROR: Data query fields worker failed: ' . get_class($error), false, 'WEBLOG');
}
if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    exit(1);
}
echo 'KADUPUL_AUTOMATION_RULE_FIELDS_RESULT=' . json_encode(['status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
