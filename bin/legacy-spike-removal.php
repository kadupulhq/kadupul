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

// spikekill.php's work for one graph, isolated from Symfony. The route has
// checked CSRF, the realm and the graph; both are checked again here against
// the account, because the engine rewrites RRD files.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once $config['base_path'] . '/lib/rrd.php';
require_once $config['base_path'] . '/lib/spikekill.php';

$status = 'failed';
$results = '';
require_once __DIR__ . '/worker-io.php';
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 2048, 2);
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'graph', 'method', 'dryrun', 'avgnan', 'outlier_start', 'outlier_end']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['graph'] ?? null) || $command['graph'] < 1
        || !in_array($command['method'] ?? null, array('', 'stddev', 'float', 'variance', 'fill'), true)
        || !is_bool($command['dryrun'] ?? null)
        || !is_string($command['avgnan'] ?? null) || !is_string($command['outlier_start'] ?? null) || !is_string($command['outlier_end'] ?? null)) {
        throw new RuntimeException('Invalid command');
    }
    if (!is_realm_allowed(1043, $command['actor']) || !is_graph_allowed($command['graph'], $command['actor'])) {
        $status = 'denied';
        throw new RuntimeException('Access denied');
    }
    // lib/spikekill.php reads the account's spikekill_* preferences for every
    // parameter the request leaves empty, as it did under spikekill.php's session.
    $_SESSION = ['sess_user_id' => $command['actor']];
    $local_data_ids = db_fetch_assoc_prepared('SELECT DISTINCT data_template_rrd.local_data_id
        FROM graph_templates_item
        LEFT JOIN data_template_rrd
        ON graph_templates_item.task_item_id = data_template_rrd.id
        WHERE graph_templates_item.local_graph_id = ?', array($command['graph']));
    if (!is_array($local_data_ids)) {
        throw new RuntimeException('Data sources unavailable');
    }
    foreach ($local_data_ids as $local_data_id) {
        if ($local_data_id['local_data_id'] <= 0) {
            continue;
        }
        $data_source_path = get_data_source_path($local_data_id['local_data_id'], true);
        // A path that leaves the RRA directory is never handed to the engine.
        if ($data_source_path == '' || !rrd_check_path($data_source_path, null, 'SPIKEKILL')) {
            continue;
        }
        $spiker = new spikekill($data_source_path, $command['method'], $command['avgnan'], '', $command['outlier_start'], $command['outlier_end']);
        $spiker->dryrun = $command['dryrun'];
        $spiker->html   = true;
        // As spikekill.php did: the last data source's report is the one returned.
        $results = $spiker->remove_spikes() ? $spiker->get_output() : $spiker->get_errors();
    }
    $status = 'ok';
} catch (Throwable $error) {
    if ($status !== 'denied') {
        $status = 'failed';
        cacti_log('ERROR: Spike removal worker failed: ' . get_class($error), false, 'SPIKEKILL');
    }
}
ob_end_clean();
echo 'KADUPUL_SPIKE_REMOVAL_RESULT=' . json_encode(['status' => $status, 'results' => (string) $results], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
