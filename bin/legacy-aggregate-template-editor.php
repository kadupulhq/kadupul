<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reads and changes aggregate templates of aggregate_templates.php on the
// primary database. This version reads the templates a bulk confirmation lists
// and runs the page's Delete action on a selection; the editor and its push-out
// to aggregate graphs are added by a later change.
// Every operation runs in one transaction that rechecks the actor's console
// and Aggregate Templates realms under locks. The answer is a framed result
// line; the exit status is 0 only for "ok", so any other status is a failure to
// the caller. Delete reaches no remote collector, so it has no partial outcome.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';

const AGGREGATE_TEMPLATE_MARKER = 'KADUPUL_AGGREGATE_TEMPLATE_RESULT';

/**
 * The selected templates with the aggregate graphs that use each, as
 * aggregate_templates.php counted them for its Graphs column: every
 * aggregate_graphs row that names the template.
 *
 * @param list<int> $ids
 * @return array<int, array{row: array<string, mixed>, graphs: int}> keyed by id
 */
function aggregateTemplateWorkerRows(PDO $db, array $ids, bool $lock): array
{
    $in = implode(',', array_fill(0, count($ids), '?'));
    $query = $db->prepare("SELECT id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id FROM aggregate_graph_templates WHERE id IN ($in) ORDER BY id" . ($lock ? ' FOR UPDATE' : ''));
    $query->execute($ids);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int) $row['id']] = ['row' => $row, 'graphs' => 0];
    }
    // A write counts the graphs under a shared lock, so the count the revision covers is the set the delete detaches.
    $count = $db->prepare("SELECT aggregate_template_id, COUNT(*) FROM aggregate_graphs WHERE aggregate_template_id IN ($in) GROUP BY aggregate_template_id" . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $count->execute($ids);
    foreach ($count->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $graphs) {
        if (isset($rows[(int) $id])) {
            $rows[(int) $id]['graphs'] = (int) $graphs;
        }
    }

    return $rows;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 16384, 4, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || ($command['id'] ?? null) !== 0
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['select', 'delete'], true) || !is_array($command['payload'] ?? null)) {
        throw new InvalidArgumentException('Invalid command.');
    }
    $db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
    if (!$db instanceof PDO || (int) ($config['poller_id'] ?? 0) !== 1) {
        throw new RuntimeException('Primary database required.');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    if (!$db->beginTransaction()) {
        throw new RuntimeException('Transaction unavailable.');
    }
    // The grant is read with shared locks inside the transaction that writes.
    dataInputWorkerAuthorize($db, $command['actor'], [8, 5]);
    $payload = $command['payload'];

    if ($command['action'] === 'select') {
        $ids = AggregateTemplateSelection::validateIds(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
        $rows = aggregateTemplateWorkerRows($db, $ids, false);
        if (count($rows) !== count($ids)) {
            throw new AggregateTemplateNotFound('One or more selected aggregate templates no longer exist.');
        }
        $result = ['templates' => array_map(static fn(array $found): array => ['id' => (int) $found['row']['id'], 'name' => (string) $found['row']['name'], 'graphs' => $found['graphs'],
            'revision' => AggregateTemplateSelection::revision($found['row'], $found['graphs'])], array_values($rows))];
        // Nothing was written; end the snapshot without a commit.
        $db->rollBack();
        $status = 'ok';
    } else {
        $selection = new AggregateTemplateSelection(is_array($payload['revisions'] ?? null) ? $payload['revisions'] : []);
        $ids = $selection->ids();
        $rows = aggregateTemplateWorkerRows($db, $ids, true);
        if (count($rows) !== count($ids)) {
            throw new AggregateTemplateNotFound('One or more selected aggregate templates no longer exist.');
        }
        foreach ($rows as $id => $found) {
            if (!hash_equals(AggregateTemplateSelection::revision($found['row'], $found['graphs']), $selection->revisions[$id])) {
                throw new AggregateTemplateConflict();
            }
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        // The statements and their order are those of aggregate_templates.php: the template, its items and
        // graph parameters go, and the aggregate graphs that used it are detached rather than deleted.
        foreach (["DELETE FROM aggregate_graph_templates WHERE id IN ($in)", "DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id IN ($in)",
            "DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id IN ($in)",
            "UPDATE aggregate_graphs SET aggregate_template_id = 0, template_propogation = '' WHERE aggregate_template_id IN ($in)"] as $index => $sql) {
            $write = $db->prepare($sql);
            $write->execute($ids);
            // The rows are locked above, so a different count means the locks did not hold.
            $index === 0 && $write->rowCount() !== count($ids) && throw new AggregateTemplateConflict();
        }
        foreach (['aggregate_graph_templates' => 'id', 'aggregate_graph_templates_item' => 'aggregate_template_id', 'aggregate_graph_templates_graph' => 'aggregate_template_id', 'aggregate_graphs' => 'aggregate_template_id'] as $table => $column) {
            $check = $db->prepare("SELECT COUNT(*) FROM $table WHERE $column IN ($in)");
            $check->execute($ids);
            (int) $check->fetchColumn() === 0 || throw new RuntimeException('Delete was not confirmed.');
        }
        if (!$db->commit()) {
            throw new RuntimeException('Commit was not confirmed.');
        }
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    $status = 'denied';
} catch (AggregateTemplateConflict) {
    $status = 'conflict';
} catch (AggregateTemplateNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (InvalidArgumentException|JsonException) {
    $status = 'invalid';
    $result = ['message' => 'Invalid command.'];
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('Aggregate template operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'AGGREGATE');
} finally {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
echo AGGREGATE_TEMPLATE_MARKER . '=' . json_encode(['actor' => $command['actor'] ?? 0, 'action' => $command['action'] ?? '', 'request_id' => $command['id'] ?? 0,
    'nonce' => $command['nonce'] ?? '', 'status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
