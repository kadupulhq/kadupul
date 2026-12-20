<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\GraphParameterField;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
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
//
// The graph template items of graph_templates_items.php (item_moveup, item_movedown and item_remove, now
// item_move_up, item_move_down and item_remove here) run the library functions the page called (get_graph_group(),
// get_graph_parent(), move_graph_group(), move_item_up(), move_item_down() and resequence_graphs_simple()) in the
// page's order, and the page's removal statements, in its order. Their differences from the page:
// - The item must belong to the template named, and a template whose items changed since the editor was read is
//   refused as stale. The page trusted the ids it was given: with another template's id it removed the item and
//   its definitions but found no input of that template to remove.
// - The items of the template are locked under the template's row, and the graphs that use it under a shared lock,
//   so that no graph is created between the move or removal and its propagation to the graphs' own items.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';
require_once __DIR__ . '/worker-graph-parameters.php';
require_once __DIR__ . '/../lib/graph_item_editor.php';
// The libraries graph_templates.php included, and the title cache its push-out updates.
foreach (['api_graph', 'api_data_source', 'api_tree', 'html_tree', 'poller', 'template', 'utility', 'variables'] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const GRAPH_TEMPLATE_MARKER = 'KADUPUL_GRAPH_TEMPLATE_RESULT';
const GRAPH_TEMPLATE_ITEM_ACTIONS = ['item_move_up', 'item_move_down', 'item_remove'];
const GRAPH_TEMPLATE_ITEM_EDITOR_ACTIONS = ['item_find', 'item_save'];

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

/**
 * The items of a template and the revision of them: every column of every item, so that a move, an edit or a removal by
 * any writer makes an open editor stale.
 *
 * @return array{string, list<int>} the revision and the item ids in id order
 */
function graphTemplateWorkerItemsRevision(PDO $db, int $id, bool $lock): array
{
    $query = $db->prepare('SELECT * FROM graph_templates_item WHERE graph_template_id = ? AND local_graph_id = 0 ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        ksort($row);
        $rows[] = array_map(static fn(mixed $value): ?string => $value === null ? null : (string) $value, $row);
    }

    return [hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), array_map(static fn(array $row): int => (int) $row['id'], $rows)];
}

/** The sequence of each item of the template and of every graph's copy of it, by item id. */
function graphTemplateWorkerSequences(PDO $db, int $id): array
{
    $query = $db->prepare('SELECT id, sequence, local_graph_id, local_graph_template_item_id FROM graph_templates_item WHERE graph_template_id = ?');
    $query->execute([$id]);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Moves one item of a template with the page's own steps: the item with its legend lines when it starts a group,
 * otherwise the item alone, and then the sequence of every graph's copy follows the template.
 */
function graphTemplateWorkerMoveItem(PDO $db, int $template, int $item, string $direction, array $types): void
{
    $group = get_graph_group($item);
    $next = get_graph_parent($item, $direction);
    $type = $db->prepare('SELECT graph_type_id FROM graph_templates_item WHERE id = ?');
    $type->execute([$item]);
    $name = (string) ($types[$type->fetchColumn()] ?? '');
    if (!empty($next) && isset($group[$item])) {
        move_graph_group($item, $group, $next, $direction);
    } elseif (preg_match('/(AREA|STACK|LINE)/', $name) !== 1) {
        $move = $direction === 'next' ? 'move_item_down' : 'move_item_up';
        $move('graph_templates_item', $item, ['graph_template_id' => $template, 'local_graph_id' => 0]);
    }
    resequence_graphs_simple($template);
}

/**
 * Removes one item of a template with the page's statements, in its order: the item, its copies in every graph, each
 * input that names it alone, and the definitions that name it.
 *
 * @return list<int> the inputs that were removed
 */
function graphTemplateWorkerRemoveItem(PDO $db, int $template, int $item): array
{
    $run = static function (string $sql, array $parameters) use ($db): void {
        $write = $db->prepare($sql);
        $write->execute($parameters);
    };
    $column = static function (string $sql, array $parameters) use ($db): array {
        $read = $db->prepare($sql);
        $read->execute($parameters);

        return array_map('intval', $read->fetchAll(PDO::FETCH_COLUMN));
    };
    // Locked, so that no definition is added to an input between this read and the delete that removes the input.
    $inputs = $column('SELECT id FROM graph_template_input WHERE graph_template_id = ? FOR UPDATE', [$template]);
    $run('DELETE FROM graph_templates_item WHERE id = ?', [$item]);
    $run('DELETE FROM graph_templates_item WHERE local_graph_template_item_id = ?', [$item]);
    $named = $inputs === [] ? [] : $column('SELECT graph_template_input_id FROM graph_template_input_defs WHERE graph_template_item_id = ? AND graph_template_input_id IN (' . implode(',', array_fill(0, count($inputs), '?')) . ') GROUP BY graph_template_input_id', [$item, ...$inputs]);
    $removed = [];
    foreach ($named as $input) {
        if (count($column('SELECT graph_template_input_id FROM graph_template_input_defs WHERE graph_template_input_id = ?', [$input])) === 1) {
            $run('DELETE FROM graph_template_input WHERE id = ?', [$input]);
            $removed[] = $input;
        }
    }
    $run('DELETE FROM graph_template_input_defs WHERE graph_template_item_id = ?', [$item]);

    return $removed;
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

/**
 * Checks that a selected foreign-key option exists when non-zero.
 */
function graphTemplateWorkerAssertExists(PDO $db, string $sql, array $params, string $field): void
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetchColumn() === false) {
        throw new GraphTemplateRejected('Choose one of the offered values.', [], $field);
    }
}

/**
 * Builds the snapshot for creating or editing a Graph Template item.
 *
 * @param array<int|string, string> $types
 * @param array<int|string, string> $functions
 * @param array<string, string> $alphas
 * @param array<string, string> $alignments
 * @return array<string, mixed>
 */
function graphTemplateWorkerFindItem(PDO $db, int $templateId, int $itemId, ?int $filter, array $types, array $functions, array $alphas, array $alignments): array
{
    $template = graphTemplateWorkerTemplate($db, $templateId, false);
    if ($template === null) {
        throw new GraphTemplateNotFound('Graph Template not found.');
    }
    $itemRow = null;
    if ($itemId > 0) {
        $stmt = $db->prepare('SELECT * FROM graph_templates_item WHERE id = ? AND graph_template_id = ? AND local_graph_id = 0');
        $stmt->execute([$itemId, $templateId]);
        $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($fetched)) {
            throw new GraphTemplateNotFound('Graph Template item not found.');
        }
        $itemRow = $fetched;
    }
    $resolvedFilter = $filter;
    if ($resolvedFilter === null) {
        if ($itemId > 0) {
            $dtQuery = $db->prepare('SELECT dtr.data_template_id FROM data_template_rrd AS dtr INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE dtr.local_data_id = 0 AND gti.graph_template_id = ? AND gti.id = ? ORDER BY dtr.data_template_id LIMIT 1');
            $dtQuery->execute([$templateId, $itemId]);
        } else {
            $dtQuery = $db->prepare('SELECT DISTINCT dtr.data_template_id FROM data_template_rrd AS dtr INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE dtr.local_data_id = 0 AND gti.graph_template_id = ? ORDER BY dtr.data_template_id LIMIT 1');
            $dtQuery->execute([$templateId]);
        }
        $firstDt = $dtQuery->fetchColumn();
        $resolvedFilter = $firstDt === false ? 0 : (int) $firstDt;
    }
    $lastTaskStmt = $db->prepare('SELECT task_item_id FROM graph_templates_item WHERE graph_template_id = ? AND local_graph_id = 0 ORDER BY sequence DESC, id DESC LIMIT 1');
    $lastTaskStmt->execute([$templateId]);
    $lastTask = $lastTaskStmt->fetchColumn();
    $defaultTaskItemId = $lastTask === false ? 0 : (int) $lastTask;
    $currentTaskId = $itemRow !== null ? (int) ($itemRow['task_item_id'] ?? 0) : $defaultTaskItemId;

    $pairMap = static function (PDOStatement $statement, array $initial = []): array {
        $options = $initial;
        foreach ($statement->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $label) {
            $options[(string) $id] = (string) $label;
        }

        return $options;
    };
    $dtStmt = $db->query('SELECT id, name FROM data_template ORDER BY name, id');
    $dataTemplates = $pairMap($dtStmt, ['0' => __('Any')]);
    if ($resolvedFilter > 0 && !isset($dataTemplates[(string) $resolvedFilter])) {
        $resolvedFilter = 0;
    }
    if ($resolvedFilter > 0) {
        $dsStmt = $db->prepare("SELECT dtr.id, CONCAT_WS('', dt.name, ' - ', ' (', dtr.data_source_name, ')') AS name FROM data_template_rrd AS dtr INNER JOIN data_template AS dt ON dtr.data_template_id = dt.id WHERE dtr.local_data_id = 0 AND (dtr.data_template_id = ? OR dtr.id = ?) ORDER BY dt.name, dtr.data_source_name, dtr.id");
        $dsStmt->execute([$resolvedFilter, $currentTaskId]);
    } else {
        $dsStmt = $db->query("SELECT dtr.id, CONCAT_WS('', dt.name, ' - ', ' (', dtr.data_source_name, ')') AS name FROM data_template_rrd AS dtr INNER JOIN data_template AS dt ON dtr.data_template_id = dt.id WHERE dtr.local_data_id = 0 ORDER BY dt.name, dtr.data_source_name, dtr.id");
    }
    $dataSources = $pairMap($dsStmt, ['0' => __('None')]);
    $colors = $pairMap($db->query("SELECT id, CASE WHEN name IS NOT NULL AND name <> '' THEN CONCAT(name, ' (', UPPER(hex), ')') ELSE UPPER(hex) END AS label FROM colors ORDER BY name, hex, id"), ['0' => __('None')]);
    $cdefs = $pairMap($db->query('SELECT id, name FROM cdef ORDER BY name, id'), ['0' => __('None')]);
    $vdefs = $pairMap($db->query('SELECT id, name FROM vdef ORDER BY name, id'), ['0' => __('None')]);
    $gprints = $pairMap($db->query('SELECT id, name FROM graph_templates_gprint ORDER BY name, id'));

    $stringMap = static function (array $source, array $initial = []): array {
        $mapped = $initial;
        foreach ($source as $key => $value) {
            $mapped[(string) $key] = (string) $value;
        }

        return $mapped;
    };

    $normalizedItem = null;
    if ($itemRow !== null) {
        $normalizedItem = [
            'id' => (int) $itemRow['id'],
            'graph_type_id' => (int) ($itemRow['graph_type_id'] ?? 4),
            'task_item_id' => (int) ($itemRow['task_item_id'] ?? 0),
            'color_id' => (int) ($itemRow['color_id'] ?? 0),
            'alpha' => strtoupper((string) ($itemRow['alpha'] ?? 'FF')),
            'consolidation_function_id' => (int) ($itemRow['consolidation_function_id'] ?? 1),
            'cdef_id' => (int) ($itemRow['cdef_id'] ?? 0),
            'vdef_id' => (int) ($itemRow['vdef_id'] ?? 0),
            'shift' => ($itemRow['shift'] ?? '') === 'on',
            'value' => (string) ($itemRow['value'] ?? ''),
            'gprint_id' => (int) ($itemRow['gprint_id'] ?? 0),
            'textalign' => (string) ($itemRow['textalign'] ?? ''),
            'text_format' => (string) ($itemRow['text_format'] ?? ''),
            'hard_return' => ($itemRow['hard_return'] ?? '') === 'on',
            'line_width' => (string) ($itemRow['line_width'] ?? '1.00'),
            'dashes' => (string) ($itemRow['dashes'] ?? ''),
            'dash_offset' => (string) ($itemRow['dash_offset'] ?? ''),
            'sequence' => (int) ($itemRow['sequence'] ?? 0),
        ];
    }

    return [
        'template' => ['id' => $templateId, 'name' => $template['name']],
        'item' => $normalizedItem,
        'data_template_id' => $resolvedFilter,
        'default_task_item_id' => $defaultTaskItemId,
        'items_revision' => graphTemplateWorkerItemsRevision($db, $templateId, false)[0],
        'choices' => [
            'data_templates' => $dataTemplates,
            'data_sources' => $dataSources,
            'colors' => $colors,
            'alphas' => $stringMap($alphas),
            'graph_types' => $stringMap($types),
            'consolidation_functions' => $stringMap($functions),
            'cdefs' => $cdefs,
            'vdefs' => $vdefs,
            'gprints' => $gprints,
            'textaligns' => $stringMap($alignments, ['' => __('None')]),
        ],
    ];
}

/**
 * Saves a Graph Template item, updates Graph Item Inputs for task_item_id, and pushes out to graphs.
 *
 * @param array<int|string, string> $types
 * @param array<int|string, string> $functions
 * @param array<string, string> $alphas
 * @param array<string, string> $alignments
 */
function graphTemplateWorkerSaveItem(PDO $db, int $templateId, int $itemId, GraphTemplateItemEdit $edit, array $types, array $functions, array $alphas, array $alignments): int
{
    if (!isset($types[$edit->graphTypeId])) {
        throw new GraphTemplateRejected('Choose one of the offered values.', [], 'graph_type_id');
    }
    if ($edit->alpha !== '' && !isset($alphas[$edit->alpha])) {
        throw new GraphTemplateRejected('Choose one of the offered values.', [], 'alpha');
    }
    if ($edit->consolidationFunctionId !== 0 && !isset($functions[$edit->consolidationFunctionId])) {
        throw new GraphTemplateRejected('Choose one of the offered values.', [], 'consolidation_function_id');
    }
    if ($edit->textAlign !== '' && !isset($alignments[$edit->textAlign])) {
        throw new GraphTemplateRejected('Choose one of the offered values.', [], 'textalign');
    }
    if ($edit->taskItemId > 0) {
        graphTemplateWorkerAssertExists($db, 'SELECT id FROM data_template_rrd WHERE id = ? AND local_data_id = 0', [$edit->taskItemId], 'task_item_id');
    }
    if ($edit->colorId > 0) {
        graphTemplateWorkerAssertExists($db, 'SELECT id FROM colors WHERE id = ?', [$edit->colorId], 'color_id');
    }
    if ($edit->cdefId > 0) {
        graphTemplateWorkerAssertExists($db, 'SELECT id FROM cdef WHERE id = ?', [$edit->cdefId], 'cdef_id');
    }
    if ($edit->vdefId > 0) {
        graphTemplateWorkerAssertExists($db, 'SELECT id FROM vdef WHERE id = ?', [$edit->vdefId], 'vdef_id');
    }
    if ($edit->gprintId > 0) {
        graphTemplateWorkerAssertExists($db, 'SELECT id FROM graph_templates_gprint WHERE id = ?', [$edit->gprintId], 'gprint_id');
    }

    $origTaskItemId = 0;
    $sequence = 0;
    if ($itemId > 0) {
        $prevStmt = $db->prepare('SELECT sequence, task_item_id FROM graph_templates_item WHERE id = ? AND graph_template_id = ? AND local_graph_id = 0 FOR UPDATE');
        $prevStmt->execute([$itemId, $templateId]);
        $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($prev)) {
            throw new GraphTemplateNotFound('Graph Template item not found.');
        }
        $sequence = (int) $prev['sequence'];
        $origTaskItemId = (int) $prev['task_item_id'];
    }

    $legendItems = graph_item_editor_legend_items((string) $types[$edit->graphTypeId], true);
    $currentRowId = $itemId;
    $firstSavedId = 0;

    foreach ($legendItems as $legendOverride) {
        if ($sequence === 0) {
            $sequence = (int) get_sequence(0, 'sequence', 'graph_templates_item', ['graph_template_id' => $templateId, 'local_graph_id' => 0]);
        }
        $taskItemChanged = $currentRowId === 0 || $origTaskItemId !== $edit->taskItemId;
        $resolvedType = isset($legendOverride['graph_type_id']) ? (int) $legendOverride['graph_type_id'] : $edit->graphTypeId;
        $resolvedColor = isset($legendOverride['color_id']) ? (int) $legendOverride['color_id'] : $edit->colorId;
        $resolvedAlpha = isset($legendOverride['alpha']) ? (string) $legendOverride['alpha'] : ($edit->alpha !== '' ? $edit->alpha : 'FF');
        $resolvedCf = isset($legendOverride['consolidation_function_id']) ? (int) $legendOverride['consolidation_function_id'] : $edit->consolidationFunctionId;
        $resolvedTextFormat = isset($legendOverride['text_format']) ? (string) $legendOverride['text_format'] : $edit->textFormat;
        $resolvedHardReturn = isset($legendOverride['hard_return']) ? $legendOverride['hard_return'] === 'on' : $edit->hardReturn;
        $resolvedLineWidth = match ($resolvedType) {
            4 => '1.00',
            5 => '2.00',
            6 => '3.00',
            20 => $edit->lineWidth,
            default => '0.00',
        };

        $inputMapStmt = $db->prepare("SELECT gti.task_item_id, MIN(gtin.id) AS input_id
            FROM graph_template_input AS gtin
            INNER JOIN graph_template_input_defs AS gtid ON gtin.id = gtid.graph_template_input_id
            INNER JOIN graph_templates_item AS gti ON gtid.graph_template_item_id = gti.id
            WHERE gtin.graph_template_id = ? AND gtin.column_name = 'task_item_id'
            GROUP BY gti.task_item_id");
        $inputMapStmt->execute([$templateId]);
        $origDataSourceToInput = [];
        foreach ($inputMapStmt->fetchAll(PDO::FETCH_KEY_PAIR) as $dsId => $inId) {
            $origDataSourceToInput[(int) $dsId] = (int) $inId;
        }

        $save = [
            'id' => $currentRowId,
            'hash' => get_hash_graph_template($currentRowId, 'graph_template_item'),
            'graph_template_id' => $templateId,
            'local_graph_id' => 0,
            'task_item_id' => $edit->taskItemId,
            'color_id' => $resolvedColor,
            'alpha' => $resolvedAlpha,
            'graph_type_id' => $resolvedType,
            'cdef_id' => $edit->cdefId,
            'vdef_id' => $edit->vdefId,
            'line_width' => $resolvedLineWidth,
            'dashes' => $edit->dashes,
            'dash_offset' => $edit->dashOffset,
            'shift' => $edit->shift ? 'on' : '',
            'consolidation_function_id' => $resolvedCf,
            'textalign' => $edit->textAlign,
            'text_format' => $resolvedTextFormat,
            'value' => $edit->value,
            'hard_return' => $resolvedHardReturn ? 'on' : '',
            'gprint_id' => $edit->gprintId,
            'sequence' => $sequence,
        ];

        $savedId = (int) sql_save($save, 'graph_templates_item');
        if ($savedId < 1 || ($currentRowId > 0 && $savedId !== $currentRowId)) {
            throw new RuntimeException('Item save was not confirmed.');
        }
        if ($firstSavedId === 0) {
            $firstSavedId = $savedId;
        }

        if ($edit->taskItemId > 0) {
            if ($taskItemChanged) {
                $delDefs = $db->prepare('DELETE FROM graph_template_input_defs WHERE graph_template_item_id = ?');
                $delDefs->execute([$savedId]);
                if (isset($origDataSourceToInput[$edit->taskItemId])) {
                    $repDefs = $db->prepare('REPLACE INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (?, ?)');
                    $repDefs->execute([$origDataSourceToInput[$edit->taskItemId], $savedId]);
                }
            }
            if (!isset($origDataSourceToInput[$edit->taskItemId])) {
                $dsNameStmt = $db->prepare('SELECT data_source_name FROM data_template_rrd WHERE id = ?');
                $dsNameStmt->execute([$edit->taskItemId]);
                $dsName = (string) $dsNameStmt->fetchColumn();

                $insInput = $db->prepare("REPLACE INTO graph_template_input (hash, graph_template_id, name, column_name) VALUES (?, ?, ?, 'task_item_id')");
                $insInput->execute([get_hash_graph_template(0, 'graph_template_input'), $templateId, "Data Source [$dsName]"]);
                $newInputId = (int) $db->lastInsertId();
                if ($newInputId < 1) {
                    throw new RuntimeException('Graph template input save was not confirmed.');
                }

                $itemsStmt = $db->prepare('SELECT id FROM graph_templates_item WHERE graph_template_id = ? AND local_graph_id = 0 AND task_item_id = ?');
                $itemsStmt->execute([$templateId, $edit->taskItemId]);
                $repDefs = $db->prepare('REPLACE INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (?, ?)');
                foreach ($itemsStmt->fetchAll(PDO::FETCH_COLUMN) as $matchingItemId) {
                    $repDefs->execute([$newInputId, (int) $matchingItemId]);
                }
            }
        } elseif ($taskItemChanged && $currentRowId > 0) {
            $delDefs = $db->prepare('DELETE FROM graph_template_input_defs WHERE graph_template_item_id = ?');
            $delDefs->execute([$savedId]);
        }

        push_out_graph_item($savedId, $taskItemChanged);
        if ($edit->taskItemId > 0 && isset($origDataSourceToInput[$edit->taskItemId])) {
            push_out_graph_input($origDataSourceToInput[$edit->taskItemId], $savedId, [$savedId => $savedId]);
        }

        $sequence = 0;
        $currentRowId = 0;
    }

    if ($firstSavedId < 1 || graphTemplateWorkerCount($db, 'graph_templates_item', 'id = ? AND graph_template_id = ? AND local_graph_id = 0', [$firstSavedId, $templateId]) !== 1) {
        throw new RuntimeException('Item save was not confirmed.');
    }

    return $firstSavedId;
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
        || !in_array($command['action'] ?? null, ['find', 'save', 'select', 'delete', 'duplicate', 'resize', 'sync', ...GRAPH_TEMPLATE_ITEM_ACTIONS, ...GRAPH_TEMPLATE_ITEM_EDITOR_ACTIONS], true) || !is_array($command['payload'] ?? null)
        // A selection has no single template id; the nonce binds the answer to this call. An item action names its template.
        || ($command['id'] !== 0 && !in_array($command['action'], ['find', 'save', ...GRAPH_TEMPLATE_ITEM_ACTIONS, ...GRAPH_TEMPLATE_ITEM_EDITOR_ACTIONS], true))
        || ($command['id'] === 0 && in_array($command['action'], [...GRAPH_TEMPLATE_ITEM_ACTIONS, ...GRAPH_TEMPLATE_ITEM_EDITOR_ACTIONS], true))) {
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
            'inputs' => $row === null ? [] : graphTemplateWorkerInputs($db, $id),
            'items_revision' => $row === null ? '' : graphTemplateWorkerItemsRevision($db, $id, false)[0]];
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
    } elseif (in_array($command['action'], GRAPH_TEMPLATE_ITEM_ACTIONS, true)) {
        $item = $payload['item'] ?? null;
        // What an action needs from its own payload is checked before any lock or write.
        if (!is_int($item) || $item < 1 || $item > GraphTemplateEdit::ROW_ID_MAX || !is_string($payload['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $payload['revision']) !== 1) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        if (graphTemplateWorkerTemplate($db, $id, true) === null) {
            throw new GraphTemplateNotFound('Graph template not found.');
        }
        // A shared lock on the graphs of the template keeps new graphs, whose items would be copied from these, out until the commit.
        graphTemplateWorkerGraphs($db, $id, true);
        [$current, $ids] = graphTemplateWorkerItemsRevision($db, $id, true);
        if (!hash_equals($current, $payload['revision'])) {
            throw new GraphTemplateConflict();
        }
        if (!in_array($item, $ids, true)) {
            throw new GraphTemplateNotFound('Graph template item not found.');
        }
        if ($command['action'] === 'item_remove') {
            $removed = graphTemplateWorkerRemoveItem($db, $id, $item);
            // Read back: nothing of the item, its copies or its definitions is left, and an input it named alone is gone.
            $left = graphTemplateWorkerCount($db, 'graph_templates_item', 'id = ? OR local_graph_template_item_id = ?', [$item, $item])
                + graphTemplateWorkerCount($db, 'graph_template_input_defs', 'graph_template_item_id = ?', [$item]);
            foreach ($removed as $input) {
                $left += graphTemplateWorkerCount($db, 'graph_template_input', 'id = ?', [$input]);
            }
            $left === 0 || throw new RuntimeException('Remove was not confirmed.');
        } else {
            graphTemplateWorkerMoveItem($db, $id, $item, $command['action'] === 'item_move_down' ? 'next' : 'previous', $graph_item_types);
            // Read back: no item was lost, and every graph's copy of an item has the sequence the template gave it.
            $rows = graphTemplateWorkerSequences($db, $id);
            $parents = [];
            foreach ($rows as $row) {
                (int) $row['local_graph_id'] === 0 and $parents[(int) $row['id']] = (string) $row['sequence'];
            }
            ksort($parents);
            $ids === array_keys($parents) || throw new RuntimeException('Move was not confirmed.');
            foreach ($rows as $row) {
                $parent = (int) $row['local_graph_template_item_id'];
                (int) $row['local_graph_id'] === 0 || $parent === 0 || ($parents[$parent] ?? null) === (string) $row['sequence'] || throw new RuntimeException('Move was not confirmed.');
            }
        }
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['item' => $item];
        $status = 'ok';
    } elseif ($command['action'] === 'item_find') {
        $item = $payload['item'] ?? null;
        $filter = $payload['data_template_id'] ?? null;
        if (!is_int($item) || $item < 0 || $item > GraphTemplateEdit::ROW_ID_MAX
            || ($filter !== null && (!is_int($filter) || $filter < 0 || $filter > GraphTemplateSelection::ID_MAX))) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        $result = graphTemplateWorkerFindItem($db, $id, $item, $filter, $graph_item_types, $consolidation_functions, $graph_color_alpha, $rrd_textalign);
        $db->rollBack();
        $status = 'ok';
    } elseif ($command['action'] === 'item_save') {
        $item = $payload['item'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (!is_int($item) || $item < 0 || $item > GraphTemplateEdit::ROW_ID_MAX
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1
            || !is_array($payload['settings'] ?? null)) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        $edit = GraphTemplateItemEdit::fromArray($payload['settings']);
        if (graphTemplateWorkerTemplate($db, $id, true) === null) {
            throw new GraphTemplateNotFound('Graph Template not found.');
        }
        graphTemplateWorkerGraphs($db, $id, true);
        [$current, $ids] = graphTemplateWorkerItemsRevision($db, $id, true);
        if (!hash_equals($current, $revision)) {
            throw new GraphTemplateConflict();
        }
        if ($item > 0 && !in_array($item, $ids, true)) {
            throw new GraphTemplateNotFound('Graph Template item not found.');
        }
        $savedItem = graphTemplateWorkerSaveItem($db, $id, $item, $edit, $graph_item_types, $consolidation_functions, $graph_color_alpha, $rrd_textalign);
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['item' => $savedItem];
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
if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
$envelope = is_array($command) ? $command : [];
echo GRAPH_TEMPLATE_MARKER . '=' . json_encode(['actor' => $envelope['actor'] ?? 0, 'action' => $envelope['action'] ?? '', 'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '', 'status' => $status, 'result' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
