<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reads and changes a host_templates.php device template on the primary
// database: its name and class, its graph template and data query links, and
// the Delete, Duplicate and Sync Devices actions on a selection of templates.
// Duplicate and Sync run the library functions the page ran
// (api_duplicate_device_template, api_device_template_sync_template), so the
// push-out has one implementation.
// Every operation runs in one transaction that rechecks the actor's console
// and Device Templates realms under locks. The answer is a framed result line;
// the exit status is 0 only for "ok", so any other status is a failure to the
// caller. Saving, linking, deleting and duplicating reach no remote collector, so
// they have no partial outcome. A sync commits its revision checks first and then
// runs the library push-out, which reaches collectors and discovers devices; a
// failure there can leave earlier devices synchronized, and a repeat is safe.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';

const DEVICE_TEMPLATE_MARKER = 'KADUPUL_DEVICE_TEMPLATE_RESULT';
const DEVICE_TEMPLATE_KINDS = ['graph-template' => ['host_template_graph', 'graph_template_id', 'graph_templates'], 'data-query' => ['host_template_snmp_query', 'snmp_query_id', 'snmp_query']];

/** @return array{id: int, hash: string, name: string, class: string}|null */
function deviceTemplateWorkerRow(PDO $db, int $id, bool $lock): ?array
{
    $query = $db->prepare('SELECT id, hash, name, class FROM host_template WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? ['id' => (int) $row['id'], 'hash' => (string) $row['hash'], 'name' => (string) $row['name'], 'class' => (string) $row['class']] : null;
}

/**
 * @param array<int|string, mixed> $parameters
 * @return list<array{id: int, name: string}>
 */
function deviceTemplateWorkerList(PDO $db, string $sql, array $parameters): array
{
    $query = $db->prepare($sql);
    $query->execute($parameters);

    return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $query->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * @param list<int> $ids
 * @return array<int, array{id: int, hash: string, name: string, class: string}> keyed by id
 */
function deviceTemplateWorkerRows(PDO $db, array $ids, bool $lock): array
{
    $query = $db->prepare('SELECT id, hash, name, class FROM host_template WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute($ids);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int) $row['id']] = ['id' => (int) $row['id'], 'hash' => (string) $row['hash'], 'name' => (string) $row['name'], 'class' => (string) $row['class']];
    }

    return $rows;
}

/**
 * The devices that reference each template, as host_templates.php counted them
 * for its "Devices Using" column and its in-use rule: every host row, including
 * one already marked deleted that has not been purged yet.
 *
 * @param list<int> $ids
 * @return array<int, int> keyed by template id
 */
function deviceTemplateWorkerDevices(PDO $db, array $ids): array
{
    $query = $db->prepare("SELECT host_template_id, COUNT(*) FROM host WHERE host_template_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY host_template_id');
    $query->execute($ids);

    return array_map('intval', $query->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** The links of one template, as the pair of counts a copy must reproduce. */
function deviceTemplateWorkerLinks(PDO $db, int $id): array
{
    $counts = [];
    foreach (['host_template_graph', 'host_template_snmp_query'] as $table) {
        $query = $db->prepare("SELECT COUNT(*) FROM $table WHERE host_template_id = ?");
        $query->execute([$id]);
        $counts[] = (int) $query->fetchColumn();
    }

    return $counts;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 16384, 4, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > DeviceTemplateSettings::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['find', 'save', 'link', 'unlink', 'select', 'delete', 'duplicate', 'sync'], true) || !is_array($command['payload'] ?? null)) {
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
    dataInputWorkerAuthorize($db, $command['actor'], [8, 12]);
    $_SESSION = ['sess_user_id' => $command['actor']];
    $id = $command['id'];
    $payload = $command['payload'];

    if ($command['action'] === 'find') {
        $row = $id === 0 ? null : deviceTemplateWorkerRow($db, $id, false);
        if ($id > 0 && $row === null) {
            throw new DeviceTemplateNotFound('Device template not found.');
        }
        $classes = [];
        foreach ($device_classes as $key => $label) {
            $classes[(string) $key] = (string) $label;
        }
        $linked = $available = ['graph' => [], 'query' => []];
        if ($row !== null) {
            $linked['graph'] = deviceTemplateWorkerList($db, 'SELECT gt.id, gt.name FROM graph_templates AS gt INNER JOIN host_template_graph AS htg ON htg.graph_template_id = gt.id WHERE htg.host_template_id = ? ORDER BY gt.name, gt.id', [$id]);
            $linked['query'] = deviceTemplateWorkerList($db, 'SELECT q.id, q.name FROM snmp_query AS q INNER JOIN host_template_snmp_query AS htq ON htq.snmp_query_id = q.id WHERE htq.host_template_id = ? ORDER BY q.name, q.id', [$id]);
            // The same candidates host_templates.php offered: graph templates that belong to a data query are not offered.
            $available['graph'] = deviceTemplateWorkerList($db, 'SELECT gt.id, gt.name FROM graph_templates AS gt LEFT JOIN host_template_graph AS htg ON gt.id = htg.graph_template_id AND htg.host_template_id = ? WHERE htg.host_template_id IS NULL AND gt.id NOT IN (SELECT graph_template_id FROM snmp_query_graph) ORDER BY gt.name, gt.id', [$id]);
            $available['query'] = deviceTemplateWorkerList($db, 'SELECT q.id, q.name FROM snmp_query AS q LEFT JOIN host_template_snmp_query AS htq ON q.id = htq.snmp_query_id AND htq.host_template_id = ? WHERE htq.host_template_id IS NULL ORDER BY q.name, q.id', [$id]);
        }
        $result = ['template' => $row === null ? null : array_diff_key($row, ['hash' => true]), 'revision' => $row === null ? '' : DeviceTemplateSettings::revision($row), 'classes' => $classes,
            'graph_templates' => $linked['graph'], 'data_queries' => $linked['query'], 'available_graph_templates' => $available['graph'], 'available_data_queries' => $available['query']];
        // Nothing was written; end the snapshot without a commit.
        $db->rollBack();
        $status = 'ok';
    } elseif ($command['action'] === 'save') {
        $settings = DeviceTemplateSettings::fromArray(is_array($payload['settings'] ?? null) ? $payload['settings'] : []);
        if (!array_key_exists($settings->class, $device_classes)) {
            throw new DeviceTemplateRejected('Choose a valid device class.', [], 'class');
        }
        if ($id > 0) {
            $previous = deviceTemplateWorkerRow($db, $id, true);
            if ($previous === null) {
                throw new DeviceTemplateNotFound('Device template not found.');
            }
            if (!is_string($payload['revision'] ?? null) || !hash_equals(DeviceTemplateSettings::revision($previous), $payload['revision'])) {
                throw new DeviceTemplateConflict();
            }
        }
        $saved = (int) sql_save(['id' => $id, 'hash' => get_hash_host_template($id)] + $settings->columns(), 'host_template');
        if ($saved < 1 || ($id > 0 && $saved !== $id)) {
            throw new RuntimeException('Save was not confirmed.');
        }
        $stored = deviceTemplateWorkerRow($db, $saved, true);
        if ($stored === null || $stored['name'] !== $settings->name || $stored['class'] !== $settings->class) {
            throw new RuntimeException('Save was not confirmed.');
        }
        if (!$db->commit()) {
            throw new RuntimeException('Commit was not confirmed.');
        }
        $result = ['id' => $saved];
        $status = 'ok';
    } elseif (in_array($command['action'], ['select', 'delete', 'duplicate', 'sync'], true)) {
        // A selection has no single template id; the nonce binds the answer to this call.
        if ($id !== 0) {
            throw new InvalidArgumentException('Invalid command.');
        }
        if ($command['action'] === 'select') {
            $ids = DeviceTemplateSelection::validateIds(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
            $rows = deviceTemplateWorkerRows($db, $ids, false);
            if (count($rows) !== count($ids)) {
                throw new DeviceTemplateNotFound('One or more selected device templates no longer exist.');
            }
            $devices = deviceTemplateWorkerDevices($db, $ids);
            $result = ['templates' => array_map(static fn(array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'class' => $row['class'],
                'devices' => $devices[$row['id']] ?? 0, 'revision' => DeviceTemplateSettings::revision($row, $devices[$row['id']] ?? 0)], array_values($rows))];
            // Nothing was written; end the snapshot without a commit.
            $db->rollBack();
            $status = 'ok';
        } else {
            $selection = new DeviceTemplateSelection(is_array($payload['revisions'] ?? null) ? $payload['revisions'] : []);
            $ids = $selection->ids();
            // Validate the format before any lock or write.
            $format = $command['action'] === 'duplicate' ? $payload['title_format'] ?? null : '';
            if (!is_string($format)) {
                throw new DeviceTemplateRejected('Enter single-line text.', [], 'title_format');
            }
            $format = trim($format);
            $rows = deviceTemplateWorkerRows($db, $ids, true);
            if (count($rows) !== count($ids)) {
                throw new DeviceTemplateNotFound('One or more selected device templates no longer exist.');
            }
            $devices = deviceTemplateWorkerDevices($db, $ids);
            foreach ($rows as $row) {
                if (!hash_equals(DeviceTemplateSettings::revision($row, $devices[$row['id']] ?? 0), $selection->revisions[$row['id']])) {
                    throw new DeviceTemplateConflict();
                }
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            if ($command['action'] === 'delete') {
                // The page's rule: a template that a device references is not deleted, and one in use
                // anywhere in the selection keeps the whole selection. Devices are never detached.
                if (array_sum($devices) > 0) {
                    throw new DeviceTemplateRejected('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.');
                }
                // The statements and their order are those of host_templates.php.
                foreach (["DELETE FROM host_template WHERE id IN ($in)", "DELETE FROM host_template_snmp_query WHERE host_template_id IN ($in)", "DELETE FROM host_template_graph WHERE host_template_id IN ($in)"] as $index => $sql) {
                    $write = $db->prepare($sql);
                    $write->execute($ids);
                    // The rows are locked above, so a different count means the locks did not hold.
                    $index === 0 && $write->rowCount() !== count($ids) && throw new DeviceTemplateConflict();
                }
                foreach (["SELECT COUNT(*) FROM host_template WHERE id IN ($in)", "SELECT COUNT(*) FROM host_template_snmp_query WHERE host_template_id IN ($in)", "SELECT COUNT(*) FROM host_template_graph WHERE host_template_id IN ($in)"] as $sql) {
                    $check = $db->prepare($sql);
                    $check->execute($ids);
                    (int) $check->fetchColumn() === 0 || throw new RuntimeException('Delete was not confirmed.');
                }
                $result = [];
            } else {
                // The library functions the page called; they reach the caller's session and the legacy helpers.
                foreach (['api_data_source', 'api_device', 'api_graph', 'api_tree', 'data_query', 'poller', 'snmp', 'template', 'utility'] as $library) {
                    require_once __DIR__ . "/../lib/$library.php";
                }
                if ($command['action'] === 'duplicate') {
                    $titles = [];
                    foreach ($rows as $row) {
                        $titles[$row['id']] = DeviceTemplateSelection::duplicateName($format, $row['name']);
                    }
                    $created = [];
                    foreach ($ids as $source) {
                        $new = api_duplicate_device_template($source, $format);
                        $new = is_int($new) || (is_string($new) && ctype_digit($new)) ? (int) $new : 0;
                        $stored = $new > 0 ? deviceTemplateWorkerRows($db, [$new], true)[$new] ?? null : null;
                        $stored !== null && $stored['name'] === $titles[$source] && $stored['class'] === $rows[$source]['class']
                            && deviceTemplateWorkerLinks($db, $new) === deviceTemplateWorkerLinks($db, $source) || throw new RuntimeException('Duplicate was not confirmed.');
                        $created[] = $new;
                    }
                    $result = ['ids' => $created];
                } else {
                    $_SESSION['sess_messages'] = [];
                    // The revisions are confirmed; release the template locks before the push-out. It runs
                    // as the old page ran it, step by step: the discovery and collector calls it makes
                    // must not hold the poller's device rows for as long as they take.
                    $db->commit() || throw new RuntimeException('Commit was not confirmed.');
                    foreach ($ids as $source) {
                        api_device_template_sync_template($source);
                    }
                    $result = ['warnings' => count(array_filter(array_keys($_SESSION['sess_messages']), static fn($key): bool => str_starts_with((string) $key, 'poller_down_')))];
                }
            }
            // A sync committed before its push-out.
            !$db->inTransaction() || $db->commit() || throw new RuntimeException('Commit was not confirmed.');
            $status = 'ok';
        }
    } else {
        $kind = $payload['kind'] ?? null;
        $itemId = $payload['item'] ?? null;
        if (!is_string($kind) || !isset(DEVICE_TEMPLATE_KINDS[$kind]) || !is_int($itemId) || $itemId < 1 || $itemId > DeviceTemplateSettings::ID_MAX || $id < 1) {
            throw new InvalidArgumentException('Invalid command.');
        }
        [$table, $column, $parent] = DEVICE_TEMPLATE_KINDS[$kind];
        if (deviceTemplateWorkerRow($db, $id, true) === null) {
            throw new DeviceTemplateNotFound('Device template not found.');
        }
        if ($command['action'] === 'link') {
            $exists = $db->prepare("SELECT id FROM $parent WHERE id = ? LOCK IN SHARE MODE");
            $exists->execute([$itemId]);
            if ($exists->fetchColumn() === false) {
                throw new DeviceTemplateNotFound('The graph template or data query does not exist.');
            }
            // REPLACE keeps linking an already linked item a no-op, as host_templates.php did.
            $write = $db->prepare("REPLACE INTO $table (host_template_id, $column) VALUES (?, ?)");
            $write->execute([$id, $itemId]);
        } else {
            $write = $db->prepare("DELETE FROM $table WHERE host_template_id = ? AND $column = ?");
            $write->execute([$id, $itemId]);
            if ($write->rowCount() !== 1) {
                throw new DeviceTemplateConflict();
            }
        }
        $check = $db->prepare("SELECT COUNT(*) FROM $table WHERE host_template_id = ? AND $column = ?");
        $check->execute([$id, $itemId]);
        if ((int) $check->fetchColumn() !== ($command['action'] === 'link' ? 1 : 0)) {
            throw new RuntimeException('Change was not confirmed.');
        }
        if (!$db->commit()) {
            throw new RuntimeException('Commit was not confirmed.');
        }
        $result = [];
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    $status = 'denied';
} catch (DeviceTemplateConflict) {
    $status = 'conflict';
} catch (DeviceTemplateNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (DeviceTemplateRejected $error) {
    $status = 'invalid';
    $result = ['message' => $error->getMessage(), 'parameters' => $error->parameters, 'field' => $error->field];
} catch (InvalidArgumentException|JsonException) {
    $status = 'invalid';
    $result = ['message' => 'Invalid command.', 'parameters' => [], 'field' => null];
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('Device template operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'DEVICETEMPLATE');
} finally {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
echo DEVICE_TEMPLATE_MARKER . '=' . json_encode(['actor' => $command['actor'] ?? 0, 'action' => $command['action'] ?? '', 'request_id' => $command['id'] ?? 0,
    'nonce' => $command['nonce'] ?? '', 'status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
