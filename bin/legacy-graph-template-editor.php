<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\GraphParameterField;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;

use function Kadupul\LegacyWorker\graph_parameter_fields;
use function Kadupul\LegacyWorker\same_value;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reads and changes graph templates of graph_templates.php on the primary
// database: the editor's form (find) and save, the templates a bulk
// confirmation lists (select) and the page's Delete, Duplicate, Change Settings
// and the two Sync actions on a selection. A save validates with
// graph_template_validate_graph_params(), the function graph_form_save() now
// shares, and pushes out with push_out_graph(); Duplicate runs
// api_duplicate_graph() and the syncs run retemplate_graphs(), so each library
// function has one implementation. The delete cascade and the Change Settings
// statements are those of the page, in its order. The form's graph configuration
// fields are the legacy $struct_graph definitions, returned by find so that no
// caller keeps a copy. Every operation runs in one transaction that rechecks the
// actor's console and Graph Templates realms under locks. The answer is a framed
// result line; the exit status is 0 only for "ok", so any other status is a
// failure to the caller. Nothing here reaches a remote collector, so there is no
// partial outcome: a change and its push-out commit together or not at all. The
// old page ran the push-out after the template was saved and did not undo it.
//
// Intentional differences from graph_templates.php:
// - A posted graph_template_graph_id (the graph_templates_graph row to write) that is
//   not the template's own row is refused. The page wrote any row it was given.
// - A selection that names a template that does not exist is refused whole.
// - Delete refuses the whole selection when a graph uses any template in it, as the page's list did by
//   leaving such a template unselectable; the page did not enforce it on the posted form. The graphs are
//   counted under the lock that the revision compare holds, so a graph created meanwhile cannot slip past.
// - A sync reports the repairs of each template; the page reported the last count it
//   had seen, so one template could show the repairs of another.
// - A size below one pixel is refused by Change Settings, and so is a value an installed
//   column cannot hold.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';
require_once __DIR__ . '/worker-graph-parameters.php';
// The libraries graph_templates.php included, and the title cache its push-out updates.
foreach (['api_graph', 'api_data_source', 'api_tree', 'html_tree', 'poller', 'template', 'utility', 'variables'] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const GRAPH_TEMPLATE_MARKER = 'KADUPUL_GRAPH_TEMPLATE_RESULT';

/** @return array<string, string>|null the graph_templates columns a revision covers */
function graphTemplateWorkerTemplate(PDO $db, int $id, bool $lock): ?array
{
    $query = $db->prepare('SELECT ' . implode(', ', GraphTemplateEdit::REVISION_COLUMNS) . ' FROM graph_templates WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? array_map('strval', $row) : null;
}

/** @return array<string, string|null> the template's own graph_templates_graph row, empty when it has none */
function graphTemplateWorkerGraph(PDO $db, int $id, bool $lock): array
{
    $query = $db->prepare('SELECT * FROM graph_templates_graph WHERE graph_template_id = ? AND local_graph_id = 0 ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : [];
}

/** The graphs that use the template; a write counts them under a shared lock, so the count a revision covers is the set a push-out or delete reaches. */
function graphTemplateWorkerGraphs(PDO $db, int $id, bool $lock): int
{
    $query = $db->prepare('SELECT COUNT(*) FROM graph_local WHERE graph_template_id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $query->execute([$id]);

    return (int) $query->fetchColumn();
}

/**
 * The selected templates with the graphs that use each.
 *
 * @param list<int> $ids
 * @return array<int, array{row: array<string, string>, graphs: int}> keyed by id
 */
function graphTemplateWorkerRows(PDO $db, array $ids, bool $lock): array
{
    $in = implode(',', array_fill(0, count($ids), '?'));
    $query = $db->prepare('SELECT ' . implode(', ', GraphTemplateSelection::REVISION_COLUMNS) . " FROM graph_templates WHERE id IN ($in) ORDER BY id" . ($lock ? ' FOR UPDATE' : ''));
    $query->execute($ids);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int) $row['id']] = ['row' => array_map('strval', $row), 'graphs' => 0];
    }
    $count = $db->prepare("SELECT graph_template_id, COUNT(*) FROM graph_local WHERE graph_template_id IN ($in) GROUP BY graph_template_id" . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $count->execute($ids);
    foreach ($count->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $graphs) {
        if (isset($rows[(int) $id])) {
            $rows[(int) $id]['graphs'] = (int) $graphs;
        }
    }

    return $rows;
}

/**
 * The graph template items the editor lists, with the names the legacy list resolved for each.
 *
 * @param array<int, string> $types the legacy names of the graph item types
 * @param array<int, string> $functions the legacy names of the consolidation functions
 * @return list<array<string, mixed>>
 */
function graphTemplateWorkerItems(PDO $db, int $id, array $types, array $functions): array
{
    $query = $db->prepare("SELECT gti.id, gti.sequence, gti.text_format, gti.alpha, gti.value, gti.hard_return, gti.graph_type_id, gti.consolidation_function_id, gti.textalign,
        CONCAT(IFNULL(dt.name, ''), ' (', dtr.data_source_name, ')') AS data_source, cdef.name AS cdef, vdef.name AS vdef, colors.hex, gtgp.name AS gprint
        FROM graph_templates_item AS gti
        LEFT JOIN data_template_rrd AS dtr ON gti.task_item_id = dtr.id
        LEFT JOIN data_template AS dt ON dt.id = dtr.data_template_id
        LEFT JOIN graph_templates_gprint AS gtgp ON gtgp.id = gti.gprint_id
        LEFT JOIN cdef ON gti.cdef_id = cdef.id
        LEFT JOIN vdef ON gti.vdef_id = vdef.id
        LEFT JOIN colors ON gti.color_id = colors.id
        WHERE gti.graph_template_id = ? AND gti.local_graph_id = 0 ORDER BY gti.sequence, gti.id");
    $query->execute([$id]);

    return array_map(static fn(array $item): array => ['id' => (int) $item['id'], 'sequence' => (int) $item['sequence'], 'type' => (string) ($types[$item['graph_type_id']] ?? ''),
        'consolidation' => (string) ($functions[$item['consolidation_function_id']] ?? ''), 'data_source' => $item['data_source'], 'text_format' => (string) $item['text_format'],
        'value' => (string) $item['value'], 'textalign' => (string) $item['textalign'], 'hard_return' => $item['hard_return'] === 'on', 'gprint' => $item['gprint'], 'cdef' => $item['cdef'],
        'vdef' => $item['vdef'], 'alpha' => (string) $item['alpha'], 'color' => $item['hex']], $query->fetchAll(PDO::FETCH_ASSOC));
}

/** @return list<array{id: int, name: string}> the graph item inputs of the template */
function graphTemplateWorkerInputs(PDO $db, int $id): array
{
    $query = $db->prepare('SELECT id, name FROM graph_template_input WHERE graph_template_id = ? ORDER BY name, id');
    $query->execute([$id]);

    return array_map(static fn(array $input): array => ['id' => (int) $input['id'], 'name' => (string) $input['name']], $query->fetchAll(PDO::FETCH_ASSOC));
}

/** The number of rows of a table that match a condition on the selected ids; a delete reads each back as zero. */
function graphTemplateWorkerCount(PDO $db, string $table, string $condition, array $ids): int
{
    $check = $db->prepare("SELECT COUNT(*) FROM $table WHERE $condition");
    $check->execute($ids);

    return (int) $check->fetchColumn();
}

/**
 * Deletes the selected templates and everything that hangs off them, with the statements of
 * graph_form_actions() in its order. A template no graph uses is all that reaches it; the detach statements remain
 * as the page ran them, for a graph row that still names a template its graph_local row no longer does.
 *
 * @param list<int> $ids
 */
function graphTemplateWorkerDelete(PDO $db, array $ids): void
{
    $in = implode(',', array_fill(0, count($ids), '?'));
    $run = static function (string $sql, array $parameters) use ($db): int {
        $write = $db->prepare($sql);
        $write->execute($parameters);

        return $write->rowCount();
    };
    $column = static function (string $sql, array $parameters) use ($db): array {
        $read = $db->prepare($sql);
        $read->execute($parameters);

        return $read->fetchAll(PDO::FETCH_COLUMN);
    };
    // The rows are locked by the caller, so a different count means the locks did not hold.
    $run("DELETE FROM graph_templates WHERE id IN ($in)", $ids) === count($ids) || throw new GraphTemplateConflict();
    // Locked, so that no data query graph or input is added to a template between this read and the delete that removes its children.
    $queryGraphs = array_map('intval', $column("SELECT id FROM snmp_query_graph WHERE graph_template_id IN ($in) FOR UPDATE", $ids));
    $queryIn = implode(',', array_fill(0, count($queryGraphs), '?'));
    if ($queryGraphs !== []) {
        $run("DELETE FROM snmp_query_graph WHERE graph_template_id IN ($in)", $ids);
        foreach (['snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'] as $table) {
            $run("DELETE FROM $table WHERE snmp_query_graph_id IN ($queryIn)", $queryGraphs);
        }
    }
    $inputs = array_map('intval', $column("SELECT id FROM graph_template_input WHERE graph_template_id IN ($in) FOR UPDATE", $ids));
    $inputIn = implode(',', array_fill(0, count($inputs), '?'));
    foreach ($inputs as $input) {
        $run('DELETE FROM graph_template_input_defs WHERE graph_template_input_id = ?', [$input]);
    }
    foreach (["DELETE FROM graph_template_input WHERE graph_template_id IN ($in)", "DELETE FROM graph_templates_graph WHERE graph_template_id IN ($in) AND local_graph_id = 0",
        "DELETE FROM graph_templates_item WHERE graph_template_id IN ($in) AND local_graph_id = 0", "DELETE FROM host_template_graph WHERE graph_template_id IN ($in)",
        // Any graph that still uses the template becomes an individual graph.
        "UPDATE graph_templates_graph SET local_graph_template_graph_id = 0, graph_template_id = 0 WHERE graph_template_id IN ($in)",
        "UPDATE graph_templates_item SET local_graph_template_item_id = 0, graph_template_id = 0 WHERE graph_template_id IN ($in)",
        "UPDATE graph_local SET graph_template_id = 0 WHERE graph_template_id IN ($in)"] as $sql) {
        $run($sql, $ids);
    }
    $unread = graphTemplateWorkerCount($db, 'graph_templates', "id IN ($in)", $ids);
    foreach (['snmp_query_graph', 'graph_template_input', 'graph_templates_graph', 'graph_templates_item', 'host_template_graph', 'graph_local'] as $table) {
        $unread += graphTemplateWorkerCount($db, $table, "graph_template_id IN ($in)", $ids);
    }
    $queryGraphs === [] || $unread += graphTemplateWorkerCount($db, 'snmp_query_graph_rrd', "snmp_query_graph_id IN ($queryIn)", $queryGraphs)
        + graphTemplateWorkerCount($db, 'snmp_query_graph_rrd_sv', "snmp_query_graph_id IN ($queryIn)", $queryGraphs)
        + graphTemplateWorkerCount($db, 'snmp_query_graph_sv', "snmp_query_graph_id IN ($queryIn)", $queryGraphs);
    $inputs === [] || $unread += graphTemplateWorkerCount($db, 'graph_template_input_defs', "graph_template_input_id IN ($inputIn)", $inputs);
    $unread === 0 || throw new RuntimeException('Delete was not confirmed.');
}

/**
 * The fields of the form that failed legacy validation, in the order they were checked.
 *
 * @return array<string, string>
 */
function graphTemplateWorkerErrors(): array
{
    return is_array($_SESSION['sess_error_fields'] ?? null) ? $_SESSION['sess_error_fields'] : [];
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > GraphTemplateSelection::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['find', 'save', 'select', 'delete', 'duplicate', 'resize', 'sync'], true) || !is_array($command['payload'] ?? null)
        // A selection has no single template id; the nonce binds the answer to this call.
        || ($command['id'] !== 0 && !in_array($command['action'], ['find', 'save'], true))) {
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
    dataInputWorkerAuthorize($db, $command['actor'], [8, 10]);
    $payload = $command['payload'];
    $id = $command['id'];
    // The legacy validators and the library functions report through the session, as they did for the page.
    $_SESSION = ['sess_user_id' => $command['actor'], 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];

    if ($command['action'] === 'find') {
        $row = $id === 0 ? null : graphTemplateWorkerTemplate($db, $id, false);
        if ($id > 0 && $row === null) {
            throw new GraphTemplateNotFound('Graph template not found.');
        }
        $graph = $row === null ? [] : graphTemplateWorkerGraph($db, $id, false);
        $fields = [];
        foreach (graph_parameter_fields($db, $struct_graph, 'graph_templates_graph') as $name => $field) {
            // A new template starts from the defaults of the definitions; a stored one shows its own values.
            $value = $row === null ? $field['default'] : (string) ($graph[$name] ?? '');
            $fields[] = ['override' => ($graph['t_' . $name] ?? '') === 'on', 'value' => $field['method'] === 'checkbox' ? $value === 'on' : $value] + $field;
        }
        $result = ['template' => $row === null ? null : ['id' => $id, 'name' => $row['name'], 'multiple' => $row['multiple'] === 'on', 'test_source' => $row['test_source'] === 'on'],
            'graph_template_graph_id' => (int) ($graph['id'] ?? 0), 'revision' => $row === null ? '' : GraphTemplateEdit::revision($row, $graph),
            'graphs' => $row === null ? 0 : graphTemplateWorkerGraphs($db, $id, false), 'fields' => $fields,
            'items' => $row === null ? [] : graphTemplateWorkerItems($db, $id, $graph_item_types, $consolidation_functions),
            'inputs' => $row === null ? [] : graphTemplateWorkerInputs($db, $id)];
        // Nothing was written; end the snapshot without a commit.
        $db->rollBack();
        $status = 'ok';
    } elseif ($command['action'] === 'save') {
        $edit = GraphTemplateEdit::fromArray(is_array($payload['settings'] ?? null) ? $payload['settings'] : []);
        $previous = null;
        $graph = [];
        $graphs = 0;
        if ($id > 0) {
            $previous = graphTemplateWorkerTemplate($db, $id, true);
            if ($previous === null) {
                throw new GraphTemplateNotFound('Graph template not found.');
            }
            $graph = graphTemplateWorkerGraph($db, $id, true);
            if (!is_string($payload['revision'] ?? null) || !hash_equals(GraphTemplateEdit::revision($previous, $graph), $payload['revision'])) {
                throw new GraphTemplateConflict();
            }
            // Locking reads do not start the snapshot the push-out reads from; this one also keeps new graphs of the template out until the commit.
            $graphs = graphTemplateWorkerGraphs($db, $id, true);
        }
        // Client-supplied row ids are not trusted: the row to write is the template's own, or none for a new template.
        if ($edit->graphTemplateGraphId !== (int) ($graph['id'] ?? 0)) {
            throw new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id');
        }
        // The first plain reads of the save, after every lock above.
        $fields = graph_parameter_fields($db, $struct_graph, 'graph_templates_graph');
        $lengths = $db->query("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'graph_templates_graph' AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
        // Every field of the form is posted with its value; a field left out would be saved as empty, so a partial form is refused.
        $missing = array_diff_key($fields, $edit->parameters);
        if ($missing !== []) {
            throw new GraphTemplateRejected('Invalid command.', [], (string) array_key_first($missing));
        }
        $_POST = ['save_component_template' => '1', 'graph_template_id' => (string) $id, 'graph_template_graph_id' => (string) $edit->graphTemplateGraphId, 'name' => $edit->name];
        $edit->multiple && $_POST['multiple'] = 'on';
        $edit->testSource && $_POST['test_source'] = 'on';
        foreach ($edit->parameters as $name => $parameter) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                throw new GraphTemplateRejected('Invalid command.', [], $name);
            }
            $value = $parameter['value'];
            if (($field['method'] === 'checkbox') !== is_bool($value)) {
                throw new GraphTemplateRejected('Invalid command.', [], $name);
            }
            // The column limit and the range of a number apply to what the installation stores, whether or not the template leaves it to the graph.
            if (is_string($value)) {
                if (mb_strlen($value) > (int) ($lengths[$name] ?? PHP_INT_MAX)) {
                    throw new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $lengths[$name]], $name);
                }
                if ($field['range'] !== null && GraphParameterField::outOfRange($value, $field['range'])) {
                    [$message, $messageParameters] = GraphParameterField::rangeMessage($field['range']);
                    throw new GraphTemplateRejected($message, $messageParameters, $name);
                }
                $offered = $field['options'] === null ? null : array_column($field['options'], 'value');
                // A value the stored template already holds is kept even when the installation no longer offers it.
                if ($offered !== null && $value !== '' && $value !== '0' && !in_array($value, $offered, true) && ($graph[$name] ?? null) !== $value) {
                    throw new GraphTemplateRejected('Choose one of the offered values.', [], $name);
                }
            }
            $parameter['override'] && $_POST['t_' . $name] = 'on';
            $value === false || $_POST[$name] = $value === true ? 'on' : $value;
        }
        $_REQUEST = $_POST;
        // Same fields, in the same order, as graph_form_save() validated them.
        $save1 = ['id' => $id, 'hash' => get_hash_graph_template($id), 'name' => form_input_validate($edit->name, 'name', '', false, 3), 'multiple' => $edit->multiple ? 'on' : '', 'test_source' => $edit->testSource ? 'on' : ''];
        $save2 = ['id' => $edit->graphTemplateGraphId, 'local_graph_template_graph_id' => 0, 'local_graph_id' => 0] + graph_template_validate_graph_params();
        if (is_error_message()) {
            throw new GraphTemplateRejected('Enter a valid value.', [], (string) array_key_first(graphTemplateWorkerErrors()));
        }
        // The page's own rule: an unchanged title is pushed out but does not rebuild the title cache of every graph.
        $pushTitle = $previous === null || (string) ($graph['title'] ?? '') !== (string) $save2['title'];
        $saved = (int) sql_save($save1, 'graph_templates');
        $saved < 1 || ($id > 0 && $saved !== $id) and throw new RuntimeException('Save was not confirmed.');
        $save2['graph_template_id'] = $saved;
        $savedGraph = (int) sql_save($save2, 'graph_templates_graph');
        $savedGraph < 1 || ($edit->graphTemplateGraphId > 0 && $savedGraph !== $edit->graphTemplateGraphId) and throw new RuntimeException('Save was not confirmed.');
        push_out_graph($savedGraph, $pushTitle);
        // Read back what the next editor will show: the columns the form validated are what the rows hold now, even where the database coerced them.
        $row = graphTemplateWorkerTemplate($db, $saved, true);
        $stored = graphTemplateWorkerGraph($db, $saved, true);
        $mismatch = $row === null || $row['name'] !== $edit->name || ($row['multiple'] === 'on') !== $edit->multiple || ($row['test_source'] === 'on') !== $edit->testSource || (int) ($stored['id'] ?? 0) !== $savedGraph;
        foreach (array_diff_key($save2, ['id' => true]) as $column => $posted) {
            // An empty value may be stored as an empty string, a zero or null, depending on the column.
            $mismatch = $mismatch || !array_key_exists($column, $stored) || ($posted === '' ? !in_array($stored[$column], [null, '', '0', 0], true) : !same_value($stored[$column], $posted));
        }
        $mismatch && throw new RuntimeException('Save was not confirmed.');
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['id' => $saved, 'graphs' => $graphs];
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
        $ids = GraphTemplateSelection::validateIds(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
        $rows = graphTemplateWorkerRows($db, $ids, false);
        if (count($rows) !== count($ids)) {
            throw new GraphTemplateNotFound('One or more selected graph templates no longer exist.');
        }
        $result = ['templates' => array_map(static fn(array $found): array => ['id' => (int) $found['row']['id'], 'name' => $found['row']['name'], 'graphs' => $found['graphs'],
            'revision' => GraphTemplateSelection::revision($found['row'], $found['graphs'])], array_values($rows))];
        // Nothing was written; end the snapshot without a commit.
        $db->rollBack();
        $status = 'ok';
    } else {
        $selection = new GraphTemplateSelection(is_array($payload['revisions'] ?? null) ? $payload['revisions'] : []);
        $ids = $selection->ids();
        // What an action needs from its own payload is checked before any lock or write.
        $format = $command['action'] === 'duplicate' ? $payload['title_format'] ?? null : '';
        if ($command['action'] === 'sync' && !is_bool($payload['quick'] ?? null)) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        if (!is_string($format)) {
            throw new GraphTemplateRejected('Enter single-line text.', [], 'title_format');
        }
        // The library receives the format as the names were checked against it; whether it makes valid names is checked once the stored names are read.
        $format = GraphTemplateSelection::titleFormat($format);
        $resize = $command['action'] === 'resize' ? GraphTemplateResize::fromArray(is_array($payload['resize'] ?? null) ? $payload['resize'] : []) : null;
        if ($resize !== null && !array_key_exists($resize->imageFormat, $image_types)) {
            throw new GraphTemplateRejected('Choose one of the offered values.', [], 'image_format_id');
        }
        $rows = graphTemplateWorkerRows($db, $ids, true);
        if (count($rows) !== count($ids)) {
            throw new GraphTemplateNotFound('One or more selected graph templates no longer exist.');
        }
        foreach ($rows as $found) {
            if (!hash_equals(GraphTemplateSelection::revision($found['row'], $found['graphs']), $selection->revisions[(int) $found['row']['id']])) {
                throw new GraphTemplateConflict();
            }
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        if ($command['action'] === 'delete') {
            foreach ($rows as $found) {
                $found['graphs'] === 0 || throw new GraphTemplateRejected('Graph Templates that are in use cannot be Deleted.  In use is defined as being referenced by a Graph.');
            }
            graphTemplateWorkerDelete($db, $ids);
        } elseif ($command['action'] === 'duplicate') {
            $titles = [];
            foreach ($rows as $source => $found) {
                $titles[$source] = GraphTemplateSelection::duplicateName($format, $found['row']['name']);
            }
            $created = [];
            foreach ($ids as $source) {
                // The shipped duplicate: the template, its graph row, items, inputs and data query graphs.
                $new = api_duplicate_graph(0, $source, $format);
                $new = is_int($new) || (is_string($new) && ctype_digit($new)) ? (int) $new : 0;
                $copy = $new > 0 ? graphTemplateWorkerRows($db, [$new], true)[$new] ?? null : null;
                $copy !== null && $copy['row']['name'] === $titles[$source] && $copy['row']['multiple'] === $rows[$source]['row']['multiple']
                    && graphTemplateWorkerCount($db, 'graph_templates_item', 'graph_template_id = ? AND local_graph_id = 0', [$new]) === graphTemplateWorkerCount($db, 'graph_templates_item', 'graph_template_id = ? AND local_graph_id = 0', [$source])
                    && graphTemplateWorkerCount($db, 'graph_template_input', 'graph_template_id = ?', [$new]) === graphTemplateWorkerCount($db, 'graph_template_input', 'graph_template_id = ?', [$source])
                    && graphTemplateWorkerCount($db, 'graph_templates_graph', 'graph_template_id = ? AND local_graph_id = 0', [$new]) === 1 || throw new RuntimeException('Duplicate was not confirmed.');
                $created[] = $new;
            }
            $result = ['ids' => $created];
        } elseif ($command['action'] === 'resize') {
            // The page's statement: it resizes the template's own row and every graph row of the template.
            foreach ($ids as $source) {
                $write = $db->prepare('UPDATE graph_templates_graph SET width = ?, height = ?, image_format_id = ? WHERE graph_template_id = ?');
                $write->execute([$resize->width, $resize->height, $resize->imageFormat, $source]);
            }
            graphTemplateWorkerCount($db, 'graph_templates_graph', "graph_template_id IN ($in) AND (width <> ? OR height <> ? OR image_format_id <> ?)", [...$ids, ...array_values($resize->toArray())]) === 0
                || throw new RuntimeException('Resize was not confirmed.');
        } else {
            $synced = [];
            foreach ($ids as $source) {
                // Each template reports its own repairs, not the count left by the one before.
                unset($_SESSION['sess_gt_repairs']);
                retemplate_graphs($source, 0, $payload['quick']);
                $synced[] = ['id' => $source, 'name' => $rows[$source]['row']['name'], 'repairs' => (int) ($_SESSION['sess_gt_repairs'] ?? 0)];
            }
            $result = ['templates' => $synced];
        }
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    $status = 'denied';
} catch (GraphTemplateConflict) {
    $status = 'conflict';
} catch (GraphTemplateNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (GraphTemplateRejected $error) {
    $status = 'invalid';
    $result = ['message' => $error->getMessage(), 'parameters' => $error->parameters, 'field' => $error->field];
} catch (InvalidArgumentException|JsonException) {
    $status = 'invalid';
    $result = ['message' => 'Invalid command.', 'parameters' => [], 'field' => null];
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('Graph template operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'GRAPHTEMPLATE');
} finally {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
echo GRAPH_TEMPLATE_MARKER . '=' . json_encode(['actor' => $command['actor'] ?? 0, 'action' => $command['action'] ?? '', 'request_id' => $command['id'] ?? 0,
    'nonce' => $command['nonce'] ?? '', 'status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
