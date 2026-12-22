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

// Isolate procedural globals, plugin hooks and session messages from Symfony.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once $config['base_path'] . '/lib/api_tree.php';

$status = 'failed';
$id = 0;
require_once __DIR__ . '/worker-io.php';
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 4096, 4);
    $count = static fn(mixed $value, int $minimum): bool => is_int($value) && $value >= $minimum;
    $valid = is_array($command) && in_array($command['database'] ?? null, ['local', 'main'], true);
    if ($valid && ($command['kind'] ?? null) === 'tree') {
        $valid = array_diff(array_keys($command), ['database', 'kind', 'name', 'sort_type']) === []
            && is_string($command['name'] ?? null) && $command['name'] !== '' && $count($command['sort_type'] ?? null, 1);
    } elseif ($valid && ($command['kind'] ?? null) === 'node') {
        $valid = array_diff(array_keys($command), ['database', 'kind', 'tree_id', 'item_type', 'parent_id', 'title', 'graph_id', 'host_id', 'site_id', 'grouping_type', 'sort_type']) === []
            && $count($command['tree_id'] ?? null, 1) && $count($command['item_type'] ?? null, 1) && $count($command['parent_id'] ?? null, 0)
            && is_string($command['title'] ?? null) && $count($command['graph_id'] ?? null, 0) && $count($command['host_id'] ?? null, 0)
            && $count($command['site_id'] ?? null, 0) && $count($command["grouping_type"] ?? null, 0) && $count($command['sort_type'] ?? null, 0);
    } elseif ($valid && ($command['kind'] ?? null) === 'resort') {
        $valid = array_diff(array_keys($command), ['database', 'kind', 'tree_id']) === [] && $count($command['tree_id'] ?? null, 1);
    } else {
        $valid = false;
    }
    if (!$valid) {
        throw new RuntimeException('Invalid command');
    }
    // The cli/ scripts worked on the main database from a remote collector; --local keeps the local one.
    if ($command['database'] === 'main' && (int) ($config['poller_id'] ?? 1) > 1) {
        db_switch_remote_to_main();
    }
    if ($command['kind'] === 'resort') {
        // The tree editor saved a new sorting type; sort the branches the way tree.php did after its save.
        $saved = db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ?', [$command['tree_id']]);
        if ($saved !== false && (int) $saved > 0) {
            // db_error() is never cleared and the retry paths do not always set it, so
            // let any SQL failure during the sort throw to the catch below instead.
            \Kadupul\Platform\Infrastructure\Legacy\LegacyDatabaseFailureScope::run(static fn() => api_tree_sort_recursive(0, (int) $saved));
        }
    } elseif ($command['kind'] === 'tree') {
        // Zero means create a new tree rather than save over an existing one.
        $nextSequence = (int) db_fetch_cell('SELECT COALESCE(MAX(sequence), 0) + 1 FROM graph_tree');
        $saved = sql_save(['id' => 0, 'name' => $command['name'], 'sort_type' => $command['sort_type'], 'sequence' => $nextSequence], 'graph_tree');
        if ($saved) {
            api_tree_sort_branch(0, $saved);
        }
    } else {
        $saved = api_tree_item_save(0, $command['tree_id'], $command['item_type'], $command['parent_id'], $command['title'], $command['graph_id'], $command['host_id'], $command['site_id'], $command['grouping_type'], $command['sort_type'], false);
    }
    if ($saved !== false && (int) $saved > 0) {
        $id = (int) $saved;
        $status = 'ok';
    }
} catch (Throwable $error) {
    cacti_log('ERROR: Tree save worker failed: ' . get_class($error), false, 'WEBLOG');
}
ob_end_clean();
echo 'KADUPUL_TREE_SAVE_RESULT=' . json_encode(['status' => $status, 'id' => $id], JSON_THROW_ON_ERROR) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
