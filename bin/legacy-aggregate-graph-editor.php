<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\GraphParameterField;

use function Kadupul\LegacyWorker\choices;
use function Kadupul\LegacyWorker\graph_parameter_fields;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/../lib/api_graph.php';
require_once __DIR__ . '/../lib/api_tree.php';
require_once __DIR__ . '/../lib/api_data_source.php';
require_once __DIR__ . '/../lib/api_aggregate.php';
require_once __DIR__ . '/../lib/aggregate.php';
require_once __DIR__ . '/../lib/data_query.php';
require_once __DIR__ . '/../lib/html_tree.php';
require_once __DIR__ . '/../lib/html_form_template.php';
require_once __DIR__ . '/../lib/poller.php';
require_once __DIR__ . '/../lib/reports.php';
require_once __DIR__ . '/../lib/rrd.php';
require_once __DIR__ . '/../lib/template.php';
require_once __DIR__ . '/../lib/utility.php';
require_once __DIR__ . '/worker-io.php';
require_once __DIR__ . '/worker-graph-parameters.php';

const AGGREGATE_GRAPH_MARKER = 'KADUPUL_AGGREGATE_GRAPH_RESULT';
const AGGREGATE_GRAPH_OPERATIONS = [
    'delete',
    'convert-to-normal',
    'migrate-template',
    'combine',
    'add-to-report',
    'place-on-tree',
    'associate',
    'disassociate',
];

/**
 * @return array<int, array<string, string|null>>
 */
function aggregateGraphWorkerItems(PDO $db, int $aggregateGraphId, bool $lock): array
{
    if ($aggregateGraphId < 1) {
        return [];
    }
    $query = $db->prepare('SELECT * FROM aggregate_graphs_graph_item WHERE aggregate_graph_id = ? ORDER BY graph_templates_item_id' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$aggregateGraphId]);
    $items = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[(int) $row['graph_templates_item_id']] = $row;
    }

    return $items;
}

/**
 * @param array<int, array<string, string|null>> $stored
 * @param array<int, string> $graph_item_types
 * @param array<int, string> $consolidation_functions
 * @return list<array<string, mixed>>
 */
function aggregateGraphWorkerItemList(PDO $db, int $graphTemplateId, array $stored, array $graph_item_types, array $consolidation_functions): array
{
    if ($graphTemplateId < 1) {
        return [];
    }
    $query = $db->prepare('SELECT gti.id, gti.text_format, gti.value, gti.hard_return, gti.graph_type_id, gti.consolidation_function_id, colors.hex
        FROM graph_templates_item AS gti
        LEFT JOIN colors ON gti.color_id = colors.id
        WHERE gti.local_graph_id = 0 AND gti.graph_template_id = ?
        ORDER BY gti.sequence');
    $query->execute([$graphTemplateId]);
    $items = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $id = (int) $item['id'];
        $type = (string) ($graph_item_types[$item['graph_type_id']] ?? '');
        $forced = false;
        $title = '';
        switch (true) {
            case preg_match('/(TEXTALIGN)/', $type) === 1:
                $title = 'TEXTALIGN: ';
                break;
            case preg_match('/(TICK)/', $type) === 1:
                $title = '(): ' . $item['text_format'];
                break;
            case preg_match('/(AREA|STACK|GPRINT|LINE[123])/', $type) === 1:
                $title = (string) $item['text_format'];
                break;
            case preg_match('/(HRULE)/', $type) === 1:
                $title = 'HRULE: ' . $item['value'];
                $forced = preg_match('/(:bits:|:bytes:|\|sum:)/', (string) $item['value']) !== 1;
                break;
            case preg_match('/(VRULE)/', $type) === 1:
                $title = 'VRULE: ' . $item['value'];
                $forced = true;
                break;
            case preg_match('/(COMMENT)/', $type) === 1:
                $title = 'COMMENT: ' . $item['text_format'];
                $forced = (string) $item['text_format'] === '';
                break;
        }
        $saved = $stored[$id] ?? null;
        if ($saved !== null && ($saved['t_graph_type_id'] ?? '') === 'on') {
            $type = (string) ($graph_item_types[$saved['graph_type_id']] ?? $type);
        }
        $items[] = [
            'id' => $id,
            'title' => $title,
            'type' => $type,
            'consolidation' => (string) ($consolidation_functions[$item['consolidation_function_id']] ?? ''),
            'color' => (string) ($item['hex'] ?? ''),
            'hard_return' => $item['hard_return'] === 'on',
            'forced' => $forced,
            'color_template' => $saved === null ? 0 : (int) $saved['color_template'],
            'skip' => $forced || $saved === null || $saved['item_skip'] === 'on',
            'total' => !$forced && $saved !== null && $saved['item_total'] === 'on',
        ];
    }

    return $items;
}

/**
 * @return array{aggregate: array<string, mixed>, graph: array<string, mixed>, items: array<int, array<string, string|null>>, revision: string}
 */
function aggregateGraphWorkerSnapshot(PDO $db, int $localGraphId, bool $lock): array
{
    $lockClause = $lock ? ' FOR UPDATE' : '';
    $graphStmt = $db->prepare('SELECT * FROM graph_templates_graph WHERE local_graph_id = ?' . $lockClause);
    $graphStmt->execute([$localGraphId]);
    $graph = $graphStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($graph)) {
        throw new AggregateTemplateNotFound('Aggregate Graph not found.');
    }
    $localStmt = $db->prepare('SELECT id FROM graph_local WHERE id = ?' . $lockClause);
    $localStmt->execute([$localGraphId]);
    if ($localStmt->fetchColumn() === false) {
        throw new AggregateTemplateNotFound('Aggregate Graph not found.');
    }
    $aggStmt = $db->prepare('SELECT * FROM aggregate_graphs WHERE local_graph_id = ?' . $lockClause);
    $aggStmt->execute([$localGraphId]);
    $aggregate = $aggStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($aggregate)) {
        throw new AggregateTemplateNotFound('Aggregate Graph not found.');
    }
    if (!is_graph_allowed($localGraphId)) {
        throw new DataInputWorkerDenied();
    }
    $items = aggregateGraphWorkerItems($db, (int) $aggregate['id'], $lock);

    return [
        'aggregate' => $aggregate,
        'graph' => $graph,
        'items' => $items,
        'revision' => AggregateGraphEdit::revision($aggregate, $graph, array_values($items)),
    ];
}

/**
 * @param list<int> $ids
 * @return array<int, array{id: int, title: string, revision: string}>
 */
function aggregateGraphWorkerSelectedGraphs(PDO $db, array $ids, string $operation, bool $lock): array
{
    if ($ids === [] || count($ids) > 100) {
        throw new InvalidArgumentException('Invalid graph selection.');
    }
    foreach ($ids as $id) {
        if (!is_int($id) || $id < 1 || $id > AggregateGraphEdit::ID_MAX) {
            throw new InvalidArgumentException('Invalid graph selection.');
        }
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $lockClause = $lock ? ' FOR UPDATE' : '';
    $memberOperation = in_array($operation, ['associate', 'disassociate'], true);
    if ($memberOperation) {
        $stmt = $db->prepare("SELECT gl.id, gtg.title_cache, gtg.graph_template_id
            FROM graph_local AS gl
            INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gl.id
            WHERE gl.id IN ($in)
            ORDER BY gl.id" . $lockClause);
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $gid = (int) $row['id'];
            $rows[$gid] = [
                'id' => $gid,
                'title' => (string) $row['title_cache'],
                'revision' => hash('sha256', json_encode([$gid, (string) $row['title_cache'], (string) $row['graph_template_id']], JSON_THROW_ON_ERROR)),
            ];
        }
    } else {
        $stmt = $db->prepare("SELECT ag.id AS aggregate_id, ag.local_graph_id AS id, ag.aggregate_template_id, ag.title_format, gtg.title_cache
            FROM aggregate_graphs AS ag
            INNER JOIN graph_local AS gl ON gl.id = ag.local_graph_id
            INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = ag.local_graph_id
            WHERE ag.local_graph_id IN ($in)
            ORDER BY ag.local_graph_id" . $lockClause);
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $gid = (int) $row['id'];
            $rows[$gid] = [
                'id' => $gid,
                'title' => (string) ($row['title_cache'] !== '' ? $row['title_cache'] : $row['title_format']),
                'revision' => hash('sha256', json_encode([$gid, (string) $row['aggregate_id'], (string) $row['aggregate_template_id'], (string) $row['title_format'], (string) $row['title_cache']], JSON_THROW_ON_ERROR)),
            ];
        }
    }
    if (count($rows) !== count($ids)) {
        throw new AggregateTemplateNotFound('One or more selected graphs no longer exist.');
    }
    foreach ($ids as $gid) {
        if (!is_graph_allowed($gid)) {
            throw new DataInputWorkerDenied();
        }
    }

    return $rows;
}

/**
 * @return list<array{id: int, label: string}>
 */
function aggregateGraphWorkerTreeBranches(PDO $db, int $treeId): array
{
    $stmt = $db->prepare("SELECT id, parent, title FROM graph_tree_items WHERE graph_tree_id = ? AND local_graph_id = 0 AND host_id = 0 AND site_id = 0 AND COALESCE(title, '') != '' ORDER BY parent, position, id");
    $stmt->execute([$treeId]);
    $byParent = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byParent[(int) $row['parent']][] = $row;
    }
    $branches = [['id' => 0, 'label' => '[Root]']];
    $visited = [];
    $walk = static function (int $parent, int $depth) use (&$walk, &$branches, &$visited, $byParent): void {
        foreach ($byParent[$parent] ?? [] as $row) {
            $id = (int) $row['id'];
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $branches[] = ['id' => $id, 'label' => str_repeat('- ', $depth) . (string) $row['title']];
            $walk($id, $depth + 1);
        }
    };
    $walk(0, 1);

    return $branches;
}

/**
 * The editor's save, inside the transaction the caller began and commits.
 *
 * @param array<mixed> $payload
 * @param array<string, array<mixed>> $structGraph the legacy graph configuration definitions
 * @param array<string, array<int, string>> $offered values the editor offers for graph_type, total, total_type and order_type
 * @return array{id: int, changed: bool}
 */
function aggregateGraphWorkerSave(PDO $db, int $id, array $payload, array $structGraph, array $offered): array
{
    if ($id < 1) {
        throw new AggregateTemplateNotFound('Aggregate Graph not found.');
    }
    $edit = AggregateGraphEdit::fromArray(is_array($payload['settings'] ?? null) ? $payload['settings'] : []);
    $snapshot = aggregateGraphWorkerSnapshot($db, $id, true);
    if (!is_string($payload['revision'] ?? null) || !hash_equals($snapshot['revision'], $payload['revision'])) {
        throw new AggregateTemplateConflict();
    }
    $aginfo = $snapshot['aggregate'];
    $stored = $snapshot['items'];
    $aggregateGraphId = (int) $aginfo['id'];
    $storedAggTemplateId = (int) $aginfo['aggregate_template_id'];
    $sourceGraphTemplateId = (int) $aginfo['graph_template_id'];
    if ($sourceGraphTemplateId === 0 && $storedAggTemplateId > 0) {
        $gtLookup = $db->prepare('SELECT graph_template_id FROM aggregate_graph_templates WHERE id = ? LOCK IN SHARE MODE');
        $gtLookup->execute([$storedAggTemplateId]);
        $sourceGraphTemplateId = (int) $gtLookup->fetchColumn();
    }

    $propagate = $edit->templatePropagation && $storedAggTemplateId > 0;
    $effectiveAggTemplateId = $propagate ? $storedAggTemplateId : 0;

    $newData = [];
    $parametersSubmitted = false;
    if (!$propagate) {
        foreach (['graph_type' => $edit->graphType, 'total' => $edit->total, 'total_type' => $edit->totalType, 'order_type' => $edit->orderType] as $field => $value) {
            if (!array_key_exists($value, $offered[$field]) && (int) ($aginfo[$field] ?? -1) !== $value) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
        $fields = graph_parameter_fields($db, $structGraph, 'graph_templates_graph', ['title']);
        $lengths = $db->query("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'graph_templates_graph' AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
        $_POST = [];
        foreach ($edit->parameters as $name => $parameter) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                throw new AggregateTemplateRejected('Invalid command.', [], $name);
            }
            if (!$parameter['override']) {
                continue;
            }
            $value = $parameter['value'] ?? '';
            if (($field['method'] === 'checkbox') !== is_bool($value)) {
                throw new AggregateTemplateRejected('Invalid command.', [], $name);
            }
            if (is_string($value)) {
                if (mb_strlen(html_escape($value)) > (int) ($lengths[$name] ?? PHP_INT_MAX)) {
                    throw new AggregateTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $lengths[$name]], $name);
                }
                if ($field['range'] !== null && GraphParameterField::outOfRange($value, $field['range'])) {
                    [$msg, $msgParams] = GraphParameterField::rangeMessage($field['range']);
                    throw new AggregateTemplateRejected($msg, $msgParams, $name);
                }
                $offered = $field['options'] === null ? null : array_column($field['options'], 'value');
                if ($offered !== null && $value !== '' && $value !== '0' && !in_array($value, $offered, true)) {
                    throw new AggregateTemplateRejected('Choose one of the offered values.', [], $name);
                }
            }
            if ($value !== false) {
                $parametersSubmitted = true;
                $_POST[$name] = $value === true ? 'on' : $value;
            }
        }
        foreach ($edit->items as $itemId => $item) {
            $parametersSubmitted = true;
            $_POST['agg_color_' . $itemId] = (string) $item['color_template'];
            if ($item['skip']) {
                $_POST['agg_skip_' . $itemId] = 'on';
            }
            if ($item['total']) {
                $_POST['agg_total_' . $itemId] = 'on';
            }
        }
        $_REQUEST = $_POST;
        $newData = $_POST === [] ? [] : aggregate_validate_graph_params($_POST, false);
        if (is_error_message()) {
            throw new AggregateTemplateRejected('Enter a valid value.', [], (string) array_key_first($_SESSION['sess_error_fields']));
        }
    }

    $validatedTitle = form_input_validate($edit->titleFormat, 'title_format', '', false, 3);
    if (is_error_message()) {
        throw new AggregateTemplateRejected('Enter a valid value.', [], 'title_format');
    }

    $templateItems = [];
    if (!$propagate && $sourceGraphTemplateId > 0) {
        $templateItems = aggregate_graph_validate_request_items($sourceGraphTemplateId);
        if (array_diff_key($edit->items, $templateItems) !== []) {
            throw new AggregateTemplateRejected('Invalid command.', [], 'items');
        }
    }

    $savedGraphRow = aggregate_graph_templates_graph_save(
        $id,
        $sourceGraphTemplateId,
        $validatedTitle,
        $effectiveAggTemplateId,
        $newData,
    );
    if (empty($savedGraphRow)) {
        throw new AggregateTemplateRegenerationFailed();
    }

    $titleChanged = (string) $aginfo['title_format'] !== $validatedTitle;
    $updateTitle = $db->prepare('UPDATE aggregate_graphs SET title_format = ? WHERE id = ?');
    $updateTitle->execute([$validatedTitle, $aggregateGraphId]);
    update_graph_title_cache($id);

    $settingsChanged = false;
    $itemsChanged = false;
    if (!$propagate) {
        $save = [
            'id' => $aggregateGraphId,
            'aggregate_template_id' => 0,
            'template_propogation' => '',
            'gprint_prefix' => $edit->gprintPrefix,
            'gprint_format' => $edit->gprintFormat ? 'on' : '',
            'total_prefix' => $edit->totalPrefix,
            'total' => $edit->total,
            'graph_type' => $edit->graphType,
            'total_type' => $edit->totalType,
            'order_type' => $edit->orderType,
        ];
        foreach (['aggregate_template_id', 'template_propogation', 'gprint_prefix', 'gprint_format', 'graph_type', 'total', 'total_type', 'total_prefix', 'order_type'] as $col) {
            if ((string) ($aginfo[$col] ?? '') !== (string) $save[$col]) {
                $settingsChanged = true;
            }
        }
        if ($settingsChanged) {
            $savedAgg = (int) sql_save($save, 'aggregate_graphs');
            if ($savedAgg !== $aggregateGraphId) {
                throw new AggregateTemplateRegenerationFailed();
            }
        }

        if ($templateItems !== []) {
            $toSave = [];
            $sequence = 1;
            foreach ($templateItems as $itemId => $data) {
                $item = $edit->items[$itemId] ?? ['color_template' => 0, 'skip' => false, 'total' => false];
                $new = [
                    'aggregate_graph_id' => $aggregateGraphId,
                    'graph_templates_item_id' => $itemId,
                    'sequence' => $sequence,
                    'color_template' => $item['color_template'],
                    'item_skip' => $item['skip'] ? 'on' : '',
                    'item_total' => $item['total'] ? 'on' : '',
                ];
                $old = $stored[$itemId] ?? null;
                foreach (['sequence', 'color_template', 'item_skip', 'item_total'] as $col) {
                    if ($old === null || (string) ($old[$col] ?? '') !== (string) $new[$col]) {
                        $itemsChanged = true;
                    }
                }
                $toSave[] = $old === null ? $new : array_merge($old, $new);
                $sequence++;
            }
            if ($itemsChanged && !aggregate_graph_items_save($toSave, 'aggregate_graphs_graph_item')) {
                throw new AggregateTemplateRegenerationFailed();
            }
        }

        if (($settingsChanged || $itemsChanged) && push_out_aggregates(0, $id) === false) {
            throw new AggregateTemplateRegenerationFailed();
        }
    }

    return ['id' => $id, 'changed' => $titleChanged || $settingsChanged || $itemsChanged || $parametersSubmitted];
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 262144, 8, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > AggregateGraphEdit::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['list', 'find', 'save', 'select', 'apply'], true)
        || !is_array($command['payload'] ?? null)) {
        throw new InvalidArgumentException('Invalid command.');
    }
    $db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
    $writes = in_array($command['action'], ['save', 'apply'], true);
    if (!$db instanceof PDO || ($writes && (int) ($config['poller_id'] ?? 0) !== 1)) {
        throw new RuntimeException('Primary database required.');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    if (!$db->beginTransaction()) {
        throw new RuntimeException('Transaction unavailable.');
    }

    $actor = $command['actor'];
    $id = $command['id'];
    $payload = $command['payload'];
    $_SESSION = ['sess_user_id' => $actor, 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];
    dataInputWorkerAuthorize($db, $actor, [8, 5]);

    if ($command['action'] === 'list') {
        $filter = is_string($payload['filter'] ?? null) ? $payload['filter'] : '';
        $templateId = is_int($payload['template_id'] ?? null) ? $payload['template_id'] : -1;
        $rows = is_int($payload['rows'] ?? null) && $payload['rows'] >= 1 && $payload['rows'] <= 100 ? $payload['rows'] : 25;
        $page = is_int($payload['page'] ?? null) && $payload['page'] >= 1 && $payload['page'] <= 100000 ? $payload['page'] : 1;
        $sortCol = match ($payload['sort_column'] ?? 'title_cache') {
            'local_graph_id', 'id' => 'gtg.local_graph_id',
            'name', 'template' => 'agt.name',
            'height', 'size' => 'gtg.height',
            default => 'gtg.title_cache',
        };
        $sortDir = ($payload['sort_direction'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

        $conditions = ['gtg.graph_template_id = 0', 'gl.host_id = 0'];
        $params = [];
        if ($filter !== '') {
            $pattern = '%' . db_like_escape($filter) . '%';
            $conditions[] = '(gtg.title_cache LIKE ? OR ag.title_format LIKE ?)';
            $params[] = $pattern;
            $params[] = $pattern;
        }
        if ($templateId === 0) {
            $conditions[] = '(ag.aggregate_template_id = 0 OR ag.aggregate_template_id IS NULL)';
        } elseif ($templateId > 0) {
            $conditions[] = 'ag.aggregate_template_id = ?';
            $params[] = $templateId;
        }
        $sql = 'SELECT ag.id AS aggregate_id, gtg.local_graph_id, gtg.height, gtg.width, gtg.title_cache, ag.title_format, agt.name AS template_name,
                (SELECT COUNT(*) FROM aggregate_graphs_items AS agi WHERE agi.aggregate_graph_id = ag.id) AS members
            FROM aggregate_graphs AS ag
            INNER JOIN graph_local AS gl ON gl.id = ag.local_graph_id
            INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = ag.local_graph_id
            LEFT JOIN aggregate_graph_templates AS agt ON agt.id = ag.aggregate_template_id
            WHERE ' . implode(' AND ', $conditions) . "
            ORDER BY $sortCol $sortDir, gtg.local_graph_id ASC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $allowed = [];
        $needed = $page * $rows + 1;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $gid = (int) $row['local_graph_id'];
            if (!is_graph_allowed($gid)) {
                continue;
            }
            $allowed[] = [
                'id' => $gid,
                'title' => (string) ($row['title_cache'] !== '' ? $row['title_cache'] : $row['title_format']),
                'template' => (string) ($row['template_name'] ?? ''),
                'size' => (int) $row['height'] . 'x' . (int) $row['width'],
                'members' => (int) $row['members'],
            ];
            if (count($allowed) >= $needed) {
                break;
            }
        }
        $offset = ($page - 1) * $rows;
        $slice = array_slice($allowed, $offset, $rows + 1);
        $templates = array_map(
            static fn(array $t): array => ['id' => (int) $t['id'], 'name' => (string) $t['name']],
            $db->query('SELECT DISTINCT at.id, at.name FROM aggregate_graph_templates AS at INNER JOIN aggregate_graphs AS ag ON ag.aggregate_template_id = at.id ORDER BY at.name, at.id')->fetchAll(PDO::FETCH_ASSOC),
        );
        $db->rollBack();
        $result = [
            'records' => array_slice($slice, 0, $rows),
            'has_next' => count($slice) > $rows,
            'templates' => $templates,
        ];
        $status = 'ok';
    } elseif ($command['action'] === 'find') {
        if ($id < 1) {
            throw new AggregateTemplateNotFound('Aggregate Graph not found.');
        }
        $snapshot = aggregateGraphWorkerSnapshot($db, $id, false);
        $aginfo = $snapshot['aggregate'];
        $graphs = $snapshot['graph'];
        $aggregateGraphId = (int) $aginfo['id'];
        $aggregateTemplateId = (int) $aginfo['aggregate_template_id'];
        $templateRow = null;
        if ($aggregateTemplateId > 0) {
            $tStmt = $db->prepare('SELECT * FROM aggregate_graph_templates WHERE id = ?');
            $tStmt->execute([$aggregateTemplateId]);
            $fetched = $tStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($fetched)) {
                $templateRow = $fetched;
            }
        }
        $effectiveSource = $templateRow ?? $aginfo;
        $sourceGraphTemplateId = (int) ($effectiveSource['graph_template_id'] ?? $aginfo['graph_template_id'] ?? 0);
        $graphTemplate = null;
        if ($sourceGraphTemplateId > 0) {
            $gtStmt = $db->prepare('SELECT id, name FROM graph_templates WHERE id = ?');
            $gtStmt->execute([$sourceGraphTemplateId]);
            $gtRow = $gtStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($gtRow)) {
                $graphTemplate = ['id' => (int) $gtRow['id'], 'name' => (string) $gtRow['name']];
            }
        }

        $helpers = '|host_description|';
        if ($sourceGraphTemplateId > 0) {
            $dqStmt = $db->prepare('SELECT snmp_query_id FROM snmp_query_graph WHERE graph_template_id = ?');
            $dqStmt->execute([$sourceGraphTemplateId]);
            $dataQuery = (int) $dqStmt->fetchColumn();
            if ($dataQuery > 0) {
                $info = get_data_query_array($dataQuery);
                foreach (is_array($info['fields'] ?? null) ? $info['fields'] : [] as $fname => $fdef) {
                    if (in_array($fdef['direction'] ?? '', ['input', 'input-output'], true)) {
                        $helpers .= ', |query_' . $fname . '|';
                    }
                }
            }
        }

        $fields = [];
        if ((int) ($graphs['graph_template_id'] ?? 0) === 0) {
            foreach (graph_parameter_fields($db, $struct_graph, 'graph_templates_graph', ['title']) as $name => $field) {
                $rawValue = html_entity_decode((string) ($graphs[$name] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $fields[] = ['override' => true, 'value' => $field['method'] === 'checkbox' ? $rawValue === 'on' : $rawValue] + $field;
            }
        }

        $storedItems = $snapshot['items'];
        if ($storedItems === [] && $aggregateTemplateId > 0) {
            $tItemsStmt = $db->prepare('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = ? ORDER BY graph_templates_item_id');
            $tItemsStmt->execute([$aggregateTemplateId]);
            foreach ($tItemsStmt->fetchAll(PDO::FETCH_ASSOC) as $tItem) {
                $storedItems[(int) $tItem['graph_templates_item_id']] = $tItem;
            }
        }

        $title = (string) ($graphs['title_cache'] !== '' ? $graphs['title_cache'] : get_graph_title($id));
        $titleFormat = (string) $aginfo['title_format'] !== '' ? (string) $aginfo['title_format'] : $title;
        $defaultRra = (int) read_user_setting('default_rra_id');
        if ($defaultRra < 1) {
            $defaultRra = 1;
        }

        $tab = is_string($payload['tab'] ?? null) ? $payload['tab'] : 'details';
        $debugCommand = null;
        $debugOutput = null;
        if ($tab === 'preview' && ($payload['debug'] ?? false) === true) {
            $cmdParams = ['output_flag' => RRDTOOL_OUTPUT_STDERR, 'print_source' => 1];
            $nullParam = [];
            $debugCommand = (string) @rrdtool_function_graph($id, 1, $cmdParams, '', $nullParam, $actor);
            if ((int) ($config['poller_id'] ?? 1) === 1) {
                $outParams = ['output_flag' => RRDTOOL_OUTPUT_STDERR];
                $nullOut = [];
                $debugOutput = (string) @rrdtool_function_graph($id, 1, $outParams, '', $nullOut, $actor);
            } else {
                $debugOutput = 'Not Checked';
            }
        }

        $totalMembersStmt = $db->prepare('SELECT COUNT(*) FROM aggregate_graphs_items WHERE aggregate_graph_id = ?');
        $totalMembersStmt->execute([$aggregateGraphId]);
        $totalMembers = (int) $totalMembersStmt->fetchColumn();

        $memberRows = [];
        $memberHasNext = false;
        if ($tab === 'items') {
            $itemFilters = is_array($payload['item_filters'] ?? null) ? $payload['item_filters'] : [];
            $rfilter = is_string($itemFilters['rfilter'] ?? null) ? $itemFilters['rfilter'] : '';
            $matching = ($itemFilters['matching'] ?? true) === true;
            $mRows = is_int($itemFilters['rows'] ?? null) && $itemFilters['rows'] >= 1 && $itemFilters['rows'] <= 100 ? $itemFilters['rows'] : 25;
            $mPage = is_int($itemFilters['page'] ?? null) && $itemFilters['page'] >= 1 && $itemFilters['page'] <= 100000 ? $itemFilters['page'] : 1;
            $mSortCol = match ($itemFilters['sort_column'] ?? 'title_cache') {
                'local_graph_id', 'id' => 'gtg.local_graph_id',
                'agg_graph_id', 'included' => 'agi.local_graph_id',
                'height', 'size' => 'gtg.height',
                default => 'gtg.title_cache',
            };
            $mSortDir = ($itemFilters['sort_direction'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

            $sqlWhere = aggregate_items_filter_sql('', $rfilter, 'gtg.title_cache');
            if ($matching) {
                $sqlWhere .= ($sqlWhere !== '' ? ' AND ' : 'WHERE ') . '(agi.local_graph_id IS NOT NULL)';
            } elseif ($sourceGraphTemplateId > 0) {
                $sqlWhere .= ($sqlWhere !== '' ? ' AND ' : 'WHERE ') . '(gtg.graph_template_id = ' . $sourceGraphTemplateId . ' OR agi.local_graph_id IS NOT NULL)';
            }
            $sqlWhere .= ($sqlWhere !== '' ? ' AND ' : 'WHERE ') . 'gtg.local_graph_id != ' . $id;

            $mSql = "SELECT gtg.local_graph_id, gtg.height, gtg.width, gtg.title_cache, agi.local_graph_id AS agg_graph_id
                FROM graph_templates_graph AS gtg
                INNER JOIN graph_local AS gl ON gtg.local_graph_id = gl.id
                LEFT JOIN (
                    SELECT DISTINCT local_graph_id
                    FROM aggregate_graphs_items
                    WHERE aggregate_graph_id = $aggregateGraphId
                ) AS agi ON gtg.local_graph_id = agi.local_graph_id
                $sqlWhere
                ORDER BY $mSortCol $mSortDir, gtg.local_graph_id ASC";
            $allowedMembers = [];
            $needed = $mPage * $mRows + 1;
            foreach (db_fetch_assoc($mSql) ?: [] as $mRow) {
                $mgid = (int) $mRow['local_graph_id'];
                if (!is_graph_allowed($mgid)) {
                    continue;
                }
                $allowedMembers[] = [
                    'id' => $mgid,
                    'title' => (string) $mRow['title_cache'],
                    'size' => (int) $mRow['height'] . 'x' . (int) $mRow['width'],
                    'included' => $mRow['agg_graph_id'] !== null && $mRow['agg_graph_id'] !== '',
                ];
                if (count($allowedMembers) >= $needed) {
                    break;
                }
            }
            $slice = array_slice($allowedMembers, ($mPage - 1) * $mRows, $mRows + 1);
            $memberRows = array_slice($slice, 0, $mRows);
            $memberHasNext = count($slice) > $mRows;
        }

        $db->rollBack();
        $result = [
            'local_graph_id' => $id,
            'aggregate_graph_id' => $aggregateGraphId,
            'title' => $title,
            'title_format' => $titleFormat,
            'aggregate_template_id' => $aggregateTemplateId,
            'aggregate_template_name' => $templateRow !== null ? (string) $templateRow['name'] : '',
            'template_propagation' => $aggregateTemplateId > 0 && ($aginfo['template_propogation'] ?? '') === 'on',
            'gprint_prefix' => (string) ($effectiveSource['gprint_prefix'] ?? ''),
            'gprint_format' => ($effectiveSource['gprint_format'] ?? '') === 'on',
            'total_prefix' => (string) ($effectiveSource['total_prefix'] ?? ''),
            'graph_template' => $graphTemplate,
            'revision' => $snapshot['revision'],
            'fields' => $fields,
            'items' => aggregateGraphWorkerItemList($db, $sourceGraphTemplateId, $storedItems, $graph_item_types, $consolidation_functions),
            'color_templates' => array_map(
                static fn(array $c): array => ['id' => (int) $c['color_template_id'], 'name' => (string) $c['name']],
                $db->query('SELECT color_template_id, name FROM color_templates ORDER BY name, color_template_id')->fetchAll(PDO::FETCH_ASSOC),
            ),
            'choices' => [
                'graph_type' => choices($agg_graph_types),
                'total' => choices($agg_totals),
                'total_type' => choices($agg_totals_type),
                'order_type' => choices($agg_order_types),
            ],
            'settings' => [
                'graph_type' => (int) ($effectiveSource['graph_type'] ?? GRAPH_ITEM_TYPE_STACK),
                'total' => (int) ($effectiveSource['total'] ?? AGGREGATE_TOTAL_NONE),
                'total_type' => (int) ($effectiveSource['total_type'] ?? AGGREGATE_TOTAL_TYPE_SIMILAR),
                'order_type' => (int) ($effectiveSource['order_type'] ?? AGGREGATE_ORDER_NONE),
            ],
            'helpers' => $helpers,
            'default_rra_id' => $defaultRra,
            'debug_command' => $debugCommand,
            'debug_output' => $debugOutput,
            'member_rows' => $memberRows,
            'member_has_next' => $memberHasNext,
            'total_members' => $totalMembers,
        ];
        $status = 'ok';
    } elseif ($command['action'] === 'save') {
        $result = aggregateGraphWorkerSave($db, $id, $payload, $struct_graph, [
            'graph_type' => $agg_graph_types,
            'total' => $agg_totals,
            'total_type' => $agg_totals_type,
            'order_type' => $agg_order_types,
        ]);
        if (!$db->commit()) {
            throw new RuntimeException('Commit was not confirmed.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        if (!in_array($operation, AGGREGATE_GRAPH_OPERATIONS, true)) {
            throw new InvalidArgumentException('Invalid operation.');
        }
        $ids = is_array($payload['ids'] ?? null) ? array_values(array_unique(array_filter($payload['ids'], 'is_int'))) : [];
        sort($ids);
        $graphs = aggregateGraphWorkerSelectedGraphs($db, $ids, $operation, false);
        if (in_array($operation, ['associate', 'disassociate'], true)) {
            if ($id < 1) {
                throw new InvalidArgumentException('Missing target aggregate graph.');
            }
            aggregateGraphWorkerSnapshot($db, $id, false);
        }

        $extra = [
            'aggregate_templates' => [],
            'migration_notice' => null,
            'reports' => [],
            'timespans' => choices($graph_timespans ?? []),
            'alignments' => choices($alignment ?? []),
            'default_timespan' => (int) (read_user_setting('default_timespan') ?: 7),
            'trees' => [],
        ];

        if ($operation === 'migrate-template') {
            $gtRows = aggregate_migration_graph_templates($ids);
            if (count($gtRows) > 1) {
                $extra['migration_notice'] = 'The selected Aggregate Graphs represent elements from more than one Graph Template.';
            } elseif (count($gtRows) === 0) {
                $extra['migration_notice'] = 'The selected Aggregate Graphs do not appear to have any matching Aggregate Templates.';
            } else {
                $gtId = (int) $gtRows[0]['graph_template_id'];
                $atStmt = $db->prepare('SELECT id, name FROM aggregate_graph_templates WHERE graph_template_id = ? ORDER BY name, id');
                $atStmt->execute([$gtId]);
                $extra['aggregate_templates'] = array_map(
                    static fn(array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
                    $atStmt->fetchAll(PDO::FETCH_ASSOC),
                );
                if ($extra['aggregate_templates'] === []) {
                    $extra['migration_notice'] = 'There are currently no Aggregate Templates defined for the selected Legacy Aggregates.';
                }
            }
        } elseif ($operation === 'add-to-report') {
            $repStmt = $db->prepare('SELECT id, name FROM reports WHERE user_id = ? ORDER BY name, id');
            $repStmt->execute([$actor]);
            $extra['reports'] = array_map(
                static fn(array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
                $repStmt->fetchAll(PDO::FETCH_ASSOC),
            );
        } elseif ($operation === 'place-on-tree') {
            foreach ($db->query('SELECT id, name, locked, modified_by FROM graph_tree ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC) as $tRow) {
                $tid = (int) $tRow['id'];
                if (is_tree_allowed($tid) && ((int) ($tRow['locked'] ?? 0) === 0 || (int) ($tRow['modified_by'] ?? 0) === $actor)) {
                    $extra['trees'][] = [
                        'id' => $tid,
                        'name' => (string) $tRow['name'],
                        'branches' => aggregateGraphWorkerTreeBranches($db, $tid),
                    ];
                }
            }
        }

        $db->rollBack();
        $result = ['graphs' => array_values($graphs)] + $extra;
        $status = 'ok';
    } else {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        if (!in_array($operation, AGGREGATE_GRAPH_OPERATIONS, true)) {
            throw new InvalidArgumentException('Invalid operation.');
        }
        $revisionsRaw = is_array($payload['revisions'] ?? null) ? $payload['revisions'] : [];
        $revisions = [];
        foreach ($revisionsRaw as $rawId => $rev) {
            if ((!is_int($rawId) && (!is_string($rawId) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $rawId) !== 1))
                || !is_string($rev) || preg_match('/\A[a-f0-9]{64}\z/D', $rev) !== 1) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $revisions[(int) $rawId] = $rev;
        }
        ksort($revisions);
        $ids = array_keys($revisions);
        $graphs = aggregateGraphWorkerSelectedGraphs($db, $ids, $operation, true);
        foreach ($graphs as $gid => $found) {
            if (!hash_equals($found['revision'], $revisions[$gid])) {
                throw new AggregateTemplateConflict();
            }
        }
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];

        if ($operation === 'delete') {
            api_aggregate_remove_multi($ids);
        } elseif ($operation === 'convert-to-normal') {
            api_aggregate_convert_to_graph($ids);
        } elseif ($operation === 'migrate-template') {
            $templateId = is_int($options['aggregate_template_id'] ?? null) ? $options['aggregate_template_id'] : 0;
            if ($templateId < 1) {
                throw new AggregateTemplateRejected('Choose an Aggregate Template.', [], 'aggregate_template_id');
            }
            $gtRows = aggregate_migration_graph_templates($ids);
            if (count($gtRows) !== 1) {
                throw new AggregateTemplateRejected('Select Aggregate Graphs that share one Graph Template.');
            }
            $checkTpl = $db->prepare('SELECT id FROM aggregate_graph_templates WHERE id = ? AND graph_template_id = ? LOCK IN SHARE MODE');
            $checkTpl->execute([$templateId, (int) $gtRows[0]['graph_template_id']]);
            if ($checkTpl->fetchColumn() === false) {
                throw new AggregateTemplateRejected('Choose one of the offered Aggregate Templates.', [], 'aggregate_template_id');
            }
            $_POST['aggregate_template_id'] = (string) $templateId;
            $_REQUEST['aggregate_template_id'] = (string) $templateId;
            set_request_var('aggregate_template_id', (string) $templateId);
            if (api_aggregate_convert_template($ids) === false) {
                throw new AggregateTemplateRegenerationFailed();
            }
        } elseif ($operation === 'combine') {
            $name = is_string($options['aggregate_name'] ?? null) ? trim($options['aggregate_name']) : '';
            if ($name === '' || mb_strlen($name, 'UTF-8') > 128 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
                throw new AggregateTemplateRejected('Enter an Aggregate Name.', [], 'aggregate_name');
            }
            if (api_aggregate_create($name, $ids) === false) {
                throw new AggregateTemplateRegenerationFailed();
            }
        } elseif ($operation === 'add-to-report') {
            $reportId = is_int($options['report_id'] ?? null) ? $options['report_id'] : 0;
            $timespan = is_int($options['timespan'] ?? null) ? $options['timespan'] : 0;
            $align = is_int($options['align'] ?? null) ? $options['align'] : 0;
            $repCheck = $db->prepare('SELECT id FROM reports WHERE id = ? AND user_id = ? FOR UPDATE');
            $repCheck->execute([$reportId, $actor]);
            if ($repCheck->fetchColumn() === false || !isset($graph_timespans[$timespan]) || !isset($alignment[$align])) {
                throw new AggregateTemplateRejected('Choose a valid report, timespan and alignment.');
            }
            foreach ($ids as $gid) {
                if (!reports_add_graphs($reportId, $gid, $timespan, $align)) {
                    throw new RuntimeException('Unable to add graph to report.');
                }
            }
        } elseif ($operation === 'place-on-tree') {
            $treeId = is_int($options['tree_id'] ?? null) ? $options['tree_id'] : 0;
            $branchId = is_int($options['tree_item_id'] ?? null) ? $options['tree_item_id'] : -1;
            if ($treeId < 1 || !is_tree_allowed($treeId)) {
                throw new DataInputWorkerDenied();
            }
            $treeCheck = $db->prepare('SELECT id, locked, modified_by FROM graph_tree WHERE id = ? FOR UPDATE');
            $treeCheck->execute([$treeId]);
            $treeRow = $treeCheck->fetch(PDO::FETCH_ASSOC);
            if (!is_array($treeRow)) {
                throw new DataInputWorkerDenied();
            }
            if ((int) ($treeRow['locked'] ?? 0) !== 0 && (int) ($treeRow['modified_by'] ?? 0) !== $actor) {
                throw new AggregateTemplateRejected('Another user has locked this tree. Unlock it before placing graphs.', [], 'tree_id');
            }
            if ($branchId < 0 || ($branchId > 0 && !api_tree_is_header_branch($treeId, $branchId))) {
                throw new AggregateTemplateRejected('Choose one of the offered destination branches.', [], 'tree_item_id');
            }
            $dupCheck = $db->prepare('SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND local_graph_id = ? FOR UPDATE');
            foreach ($ids as $gid) {
                $dupCheck->execute([$treeId, $branchId, $gid]);
                if ($dupCheck->fetchColumn() === false) {
                    $savedId = api_tree_item_save(0, $treeId, TREE_ITEM_TYPE_GRAPH, $branchId, '', $gid, 0, 0, 0, 0, false);
                    if ($savedId === false || (int) $savedId < 1) {
                        throw new RuntimeException('Unable to place graph on tree.');
                    }
                }
            }
        } elseif ($operation === 'associate') {
            if ($id < 1) {
                throw new InvalidArgumentException('Missing target aggregate graph.');
            }
            aggregateGraphWorkerSnapshot($db, $id, true);
            if (api_aggregate_associate($id, $ids) === false) {
                throw new AggregateTemplateRegenerationFailed();
            }
        } elseif ($operation === 'disassociate') {
            if ($id < 1) {
                throw new InvalidArgumentException('Missing target aggregate graph.');
            }
            aggregateGraphWorkerSnapshot($db, $id, true);
            if (api_aggregate_disassociate($id, $ids) === false) {
                throw new AggregateTemplateRegenerationFailed();
            }
        }

        if (!$db->commit()) {
            throw new RuntimeException('Commit was not confirmed.');
        }
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    $status = 'denied';
    $result = ['unauthenticated' => false];
} catch (AggregateTemplateConflict) {
    $status = 'conflict';
} catch (AggregateTemplateNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (AggregateTemplateRejected $error) {
    $status = 'invalid';
    $result = ['message' => $error->getMessage(), 'parameters' => $error->parameters, 'field' => $error->field];
} catch (AggregateTemplateRegenerationFailed) {
    $status = 'regeneration_failed';
} catch (InvalidArgumentException|JsonException) {
    $status = 'invalid';
    $result = ['message' => 'Invalid command.', 'parameters' => [], 'field' => null];
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('Aggregate graph operation failed (' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'AGGREGATE');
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
echo AGGREGATE_GRAPH_MARKER . '=' . json_encode([
    'actor' => $envelope['actor'] ?? 0,
    'action' => $envelope['action'] ?? '',
    'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '',
    'status' => $status,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
