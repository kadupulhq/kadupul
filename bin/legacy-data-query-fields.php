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
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 200, 2);
    if (!is_array($command) || array_keys($command) !== ['snmp_query_id'] || !is_int($command['snmp_query_id']) || $command['snmp_query_id'] < 1) {
        throw new RuntimeException('Invalid command');
    }
    $xml = get_data_query_array($command['snmp_query_id']);
    $fields = [];
    foreach (is_array($xml['fields'] ?? null) ? $xml['fields'] : [] as $name => $field) {
        // data_queries.php offered the output and input-output columns, labelled "name (description)".
        if (is_array($field) && in_array($field['direction'] ?? null, ['output', 'input-output'], true)) {
            $fields[(string) $name] = (string) $name . ' (' . (is_scalar($field['name'] ?? null) ? (string) $field['name'] : '') . ')';
        }
    }
    $result = ['xml' => is_array($xml) && $xml !== [] ? 'found' : 'missing', 'fields' => $fields];
    $status = 'ok';
} catch (Throwable $error) {
    cacti_log('ERROR: Data query fields worker failed: ' . get_class($error), false, 'WEBLOG');
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
echo 'KADUPUL_DATA_QUERY_FIELDS_RESULT=' . json_encode(['status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
