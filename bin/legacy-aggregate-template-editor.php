<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateField;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reads and changes aggregate templates of aggregate_templates.php on the
// primary database: the editor's form (find) and save, the templates a bulk
// confirmation lists (select) and the page's Delete action on a selection.
// A save runs the logic of aggregate_form_save() and then push_out_aggregates(),
// the library function that regenerates the aggregate graphs, so the push-out
// has one implementation. The form's graph configuration fields are the legacy
// $struct_graph definitions, returned by find so that no caller keeps a copy.
// Every operation runs in one transaction that rechecks the actor's console
// and Aggregate Templates realms under locks. The answer is a framed result
// line; the exit status is 0 only for "ok", so any other status is a failure to
// the caller. Nothing here reaches a remote collector, so there is no partial
// outcome: the save and the push-out commit together or not at all. A push-out
// that fails rolls the save back too, where the old page kept the saved
// template and reported the failure.
define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/../lib/api_aggregate.php';
require_once __DIR__ . '/../lib/aggregate.php';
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

/** Plain text of a legacy label or description: its line breaks kept, its markup and entities resolved. */
function aggregateTemplateWorkerText(string $text): string
{
    return trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** @return list<array{value: string, label: string}> */
function aggregateTemplateWorkerChoices(array $labels): array
{
    $choices = [];
    foreach ($labels as $value => $label) {
        $choices[] = ['value' => (string) $value, 'label' => aggregateTemplateWorkerText((string) $label)];
    }

    return $choices;
}

/**
 * The lowest and highest whole number each integer column of the graph parameters holds, from the
 * installed schema, so a value is refused before the database truncates it or rejects it.
 *
 * @return array<string, array{int, int}> keyed by column
 */
function aggregateTemplateWorkerRanges(PDO $db): array
{
    $bytes = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4];
    $ranges = [];
    $columns = $db->query("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aggregate_graph_templates_graph' AND DATA_TYPE IN ('tinyint', 'smallint', 'mediumint', 'int')");
    foreach ($columns->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $bits = 8 * $bytes[$column['DATA_TYPE']];
        $ranges[$column['COLUMN_NAME']] = str_contains($column['COLUMN_TYPE'], 'unsigned') ? [0, (1 << $bits) - 1] : [-(1 << ($bits - 1)), (1 << ($bits - 1)) - 1];
    }

    return $ranges;
}

/**
 * The graph configuration fields the editor offers an override for, as $struct_graph defines them.
 *
 * @param array<string, array<string, mixed>> $struct the legacy $struct_graph
 * @return array<string, array<string, mixed>> keyed by field name, in the form's order
 */
function aggregateTemplateWorkerFields(PDO $db, array $struct): array
{
    $fields = [];
    $ranges = aggregateTemplateWorkerRanges($db);
    foreach ($struct as $name => $field) {
        if ($name === 'title' || $field['method'] === 'spacer') {
            continue;
        }
        $options = null;
        if ($field['method'] === 'drop_array') {
            $options = aggregateTemplateWorkerChoices($field['array']);
        } elseif ($field['method'] === 'drop_sql') {
            $options = array_map(static fn(array $row): array => ['value' => (string) $row['id'], 'label' => (string) $row['name']], $db->query($field['sql'])->fetchAll(PDO::FETCH_ASSOC));
        } elseif ($field['method'] === 'radio') {
            $options = aggregateTemplateWorkerChoices(array_column($field['items'], 'radio_caption', 'radio_value'));
        }
        $fields[$name] = ['name' => $name, 'method' => $field['method'], 'label' => aggregateTemplateWorkerText((string) $field['friendly_name']),
            'description' => aggregateTemplateWorkerText((string) ($field['description'] ?? '')), 'max_length' => isset($field['max_length']) ? (int) $field['max_length'] : null,
            'default' => (string) ($field['default'] ?? ''), 'none' => isset($field['none_value']) ? (string) $field['none_value'] : null, 'options' => $options,
            // Only free text is checked against its column; a choice is checked against its options.
            'range' => $field['method'] === 'textbox' ? ($ranges[$name] ?? null) : null];
    }

    return $fields;
}

/** Whether a stored column holds what was posted: the same text, the same number, or an empty value either way. */
function aggregateTemplateWorkerSame(mixed $stored, mixed $posted): bool
{
    $stored = (string) $stored;
    $posted = (string) $posted;

    return $stored === $posted || (is_numeric($stored) && is_numeric($posted) && (float) $stored === (float) $posted);
}

/** @return array<string, string>|null the aggregate_graph_templates columns a revision covers */
function aggregateTemplateWorkerTemplate(PDO $db, int $id, bool $lock): ?array
{
    $query = $db->prepare('SELECT ' . implode(', ', AggregateTemplateEdit::REVISION_COLUMNS) . ' FROM aggregate_graph_templates WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? array_map('strval', $row) : null;
}

/** @return array<string, string|null> the graph parameter row, empty when the template has none */
function aggregateTemplateWorkerParameters(PDO $db, int $id, bool $lock): array
{
    $query = $db->prepare('SELECT * FROM aggregate_graph_templates_graph WHERE aggregate_template_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : [];
}

/** @return array<int, array<string, string|null>> the stored item rows keyed by graph template item id */
function aggregateTemplateWorkerItems(PDO $db, int $id, bool $lock): array
{
    $query = $db->prepare('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = ? ORDER BY graph_templates_item_id' . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    $items = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[(int) $row['graph_templates_item_id']] = $row;
    }

    return $items;
}

function aggregateTemplateWorkerRevision(PDO $db, int $id, bool $lock): ?string
{
    $row = aggregateTemplateWorkerTemplate($db, $id, $lock);

    return $row === null ? null : AggregateTemplateEdit::revision($row, aggregateTemplateWorkerParameters($db, $id, $lock), array_values(aggregateTemplateWorkerItems($db, $id, $lock)));
}

function aggregateTemplateWorkerGraphs(PDO $db, int $id, bool $lock): int
{
    $query = $db->prepare('SELECT COUNT(*) FROM aggregate_graphs WHERE aggregate_template_id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $query->execute([$id]);

    return (int) $query->fetchColumn();
}

/**
 * The graph template items the editor lists, with how the template aggregates each, as
 * draw_aggregate_graph_items_list() showed them.
 *
 * @param array<int, array<string, string|null>> $stored the template's stored item rows; empty for a new template
 * @param array<int, string> $graph_item_types the legacy names of the graph item types
 * @param array<int, string> $consolidation_functions the legacy names of the consolidation functions
 * @return list<array<string, mixed>>
 */
function aggregateTemplateWorkerItemList(PDO $db, int $graphTemplateId, array $stored, bool $isEdit, array $graph_item_types, array $consolidation_functions): array
{
    $query = $db->prepare('SELECT gti.id, gti.text_format, gti.value, gti.hard_return, gti.graph_type_id, gti.consolidation_function_id, colors.hex
        FROM graph_templates_item AS gti LEFT JOIN colors ON gti.color_id = colors.id
        WHERE gti.local_graph_id = 0 AND gti.graph_template_id = ? ORDER BY gti.sequence');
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
        // A graph type the template overrides is the one shown.
        if ($saved !== null && ($saved['t_graph_type_id'] ?? '') === 'on') {
            $type = (string) ($graph_item_types[$saved['graph_type_id']] ?? $type);
        }
        // The old form skipped an item the template had no row for, and ticked Total on every item of a new template.
        $items[] = ['id' => $id, 'title' => $title, 'type' => $type, 'consolidation' => (string) ($consolidation_functions[$item['consolidation_function_id']] ?? ''),
            'color' => (string) ($item['hex'] ?? ''), 'hard_return' => $item['hard_return'] === 'on', 'forced' => $forced,
            'color_template' => $saved === null ? 0 : (int) $saved['color_template'],
            'skip' => $forced ? $isEdit : ($isEdit && ($saved === null || $saved['item_skip'] === 'on')),
            'total' => $isEdit ? !$forced && $saved !== null && $saved['item_total'] === 'on' : true];
    }

    return $items;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 262144, 8, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > AggregateTemplateEdit::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['find', 'save', 'select', 'delete'], true) || !is_array($command['payload'] ?? null)
        // A selection has no single template id; the nonce binds the answer to this call.
        || ($command['id'] !== 0 && in_array($command['action'], ['select', 'delete'], true))) {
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
    $id = $command['id'];

    if ($command['action'] === 'find') {
        $row = $id === 0 ? null : aggregateTemplateWorkerTemplate($db, $id, false);
        if ($id > 0 && $row === null) {
            throw new AggregateTemplateNotFound('Aggregate template not found.');
        }
        // A new template is based on the graph template the first step chose; an existing one on its own.
        $graphTemplateId = $row !== null ? (int) $row['graph_template_id'] : ($payload['graph_template_id'] ?? 0);
        if (!is_int($graphTemplateId) || $graphTemplateId < 0 || $graphTemplateId > AggregateTemplateEdit::ID_MAX) {
            throw new InvalidArgumentException('Invalid command.');
        }
        $graphTemplates = $db->query('SELECT id, name FROM graph_templates ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
        $graphTemplate = null;
        foreach ($graphTemplates as $candidate) {
            (int) $candidate['id'] === $graphTemplateId && $graphTemplate = ['id' => $graphTemplateId, 'name' => (string) $candidate['name']];
        }
        if ($graphTemplateId > 0 && $graphTemplate === null) {
            throw new AggregateTemplateNotFound('Graph template not found.');
        }
        $result = ['template' => null, 'graph_template' => $graphTemplate, 'revision' => '', 'graphs' => 0,
            'graph_templates' => array_map(static fn(array $candidate): array => ['id' => (int) $candidate['id'], 'name' => (string) $candidate['name']], $graphTemplates)];
        if ($graphTemplate !== null) {
            $parameters = $row === null ? [] : aggregateTemplateWorkerParameters($db, $id, false);
            $stored = $row === null ? [] : aggregateTemplateWorkerItems($db, $id, false);
            $graphDefaults = $db->prepare('SELECT * FROM graph_templates_graph WHERE graph_template_id = ? AND local_graph_id = 0');
            $graphDefaults->execute([$graphTemplateId]);
            $inherited = $graphDefaults->fetch(PDO::FETCH_ASSOC) ?: [];
            $fields = [];
            foreach (aggregateTemplateWorkerFields($db, $struct_graph) as $name => $field) {
                // The value shown is the template's own where it overrides, the graph template's otherwise.
                $override = ($parameters['t_' . $name] ?? '') === 'on';
                $value = $override ? html_entity_decode((string) ($parameters[$name] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') : (string) ($inherited[$name] ?? '');
                $fields[] = ['override' => $override, 'value' => $field['method'] === 'checkbox' ? $value === 'on' : $value] + $field;
            }
            $helpers = '|host_description|';
            $query = $db->prepare('SELECT snmp_query_id FROM snmp_query_graph WHERE graph_template_id = ?');
            $query->execute([$graphTemplateId]);
            $dataQuery = (int) $query->fetchColumn();
            if ($dataQuery > 0) {
                require_once __DIR__ . '/../lib/data_query.php';
                $info = get_data_query_array($dataQuery);
                foreach (is_array($info['fields'] ?? null) ? $info['fields'] : [] as $name => $field) {
                    in_array($field['direction'] ?? '', ['input', 'input-output'], true) && $helpers .= ', |query_' . $name . '|';
                }
            }
            $result['template'] = $row === null ? null : ['id' => $id, 'name' => $row['name'], 'graph_template_id' => $graphTemplateId, 'gprint_prefix' => $row['gprint_prefix'],
                'gprint_format' => $row['gprint_format'] === 'on', 'graph_type' => (int) $row['graph_type'], 'total' => (int) $row['total'], 'total_type' => (int) $row['total_type'],
                'total_prefix' => $row['total_prefix'], 'order_type' => (int) $row['order_type']];
            $result['revision'] = $row === null ? '' : AggregateTemplateEdit::revision($row, $parameters, array_values($stored));
            $result['graphs'] = $row === null ? 0 : aggregateTemplateWorkerGraphs($db, $id, false);
            $result += ['fields' => $fields, 'items' => aggregateTemplateWorkerItemList($db, $graphTemplateId, $stored, $row !== null, $graph_item_types, $consolidation_functions), 'helpers' => $helpers,
                'color_templates' => array_map(
                    static fn(array $color): array => ['id' => (int) $color['color_template_id'], 'name' => (string) $color['name']],
                    $db->query('SELECT color_template_id, name FROM color_templates ORDER BY name, color_template_id')->fetchAll(PDO::FETCH_ASSOC)
                ),
                'choices' => ['graph_type' => aggregateTemplateWorkerChoices($agg_graph_types), 'total' => aggregateTemplateWorkerChoices($agg_totals),
                    'total_type' => aggregateTemplateWorkerChoices($agg_totals_type), 'order_type' => aggregateTemplateWorkerChoices($agg_order_types)],
                'defaults' => ['graph_type' => GRAPH_ITEM_TYPE_STACK, 'total' => AGGREGATE_TOTAL_NONE, 'total_type' => AGGREGATE_TOTAL_TYPE_SIMILAR, 'order_type' => AGGREGATE_ORDER_NONE]];
        }
        // Nothing was written; end the snapshot without a commit.
        $db->rollBack();
        $status = 'ok';
    } elseif ($command['action'] === 'save') {
        $edit = AggregateTemplateEdit::fromArray(is_array($payload['settings'] ?? null) ? $payload['settings'] : []);
        $previous = null;
        $graphs = 0;
        $parameters = [];
        if ($id > 0) {
            $previous = aggregateTemplateWorkerTemplate($db, $id, true);
            if ($previous === null) {
                throw new AggregateTemplateNotFound('Aggregate template not found.');
            }
            $parameters = aggregateTemplateWorkerParameters($db, $id, true);
            $stored = aggregateTemplateWorkerItems($db, $id, true);
            if (!is_string($payload['revision'] ?? null) || !hash_equals(AggregateTemplateEdit::revision($previous, $parameters, array_values($stored)), $payload['revision'])) {
                throw new AggregateTemplateConflict();
            }
            // The editor never offers another graph template for an existing template.
            if ($edit->graphTemplateId !== (int) $previous['graph_template_id']) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], 'graph_template_id');
            }
            // Locking reads do not start the snapshot the push-out reads from; this one also keeps new graphs of the template out until the commit.
            $graphs = aggregateTemplateWorkerGraphs($db, $id, true);
        } else {
            $stored = [];
            $exists = $db->prepare('SELECT id FROM graph_templates WHERE id = ? LOCK IN SHARE MODE');
            $exists->execute([$edit->graphTemplateId]);
            if ($exists->fetchColumn() === false) {
                throw new AggregateTemplateNotFound('Graph template not found.');
            }
        }
        // The first plain reads of the save, after every lock above.
        $fields = aggregateTemplateWorkerFields($db, $struct_graph);
        // What the form offers, checked before anything is written: the installation's choices, plus the value a stored template already holds.
        foreach (['graph_type' => [$edit->graphType, $agg_graph_types], 'total' => [$edit->total, $agg_totals], 'total_type' => [$edit->totalType, $agg_totals_type], 'order_type' => [$edit->orderType, $agg_order_types]] as $field => [$value, $offered]) {
            if (!array_key_exists($value, $offered) && ($previous === null || (int) $previous[$field] !== $value)) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
        $lengths = $db->query("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aggregate_graph_templates_graph' AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
        $_POST = [];
        foreach ($edit->parameters as $name => $parameter) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                throw new AggregateTemplateRejected('Invalid command.', [], $name);
            }
            if (!$parameter['override']) {
                continue;
            }
            $value = $parameter['value'];
            if (($field['method'] === 'checkbox') !== is_bool($value)) {
                throw new AggregateTemplateRejected('Invalid command.', [], $name);
            }
            if (is_string($value)) {
                if (mb_strlen(html_escape($value)) > (int) ($lengths[$name] ?? PHP_INT_MAX)) {
                    throw new AggregateTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $lengths[$name]], $name);
                }
                if ($field['range'] !== null && AggregateTemplateField::outOfRange($value, $field['range'])) {
                    [$message, $messageParameters] = AggregateTemplateField::rangeMessage($field['range']);
                    throw new AggregateTemplateRejected($message, $messageParameters, $name);
                }
                $offered = $field['options'] === null ? null : array_column($field['options'], 'value');
                if ($offered !== null && $value !== '' && $value !== '0' && !in_array($value, $offered, true)) {
                    throw new AggregateTemplateRejected('Choose one of the offered values.', [], $name);
                }
            }
            $_POST['t_' . $name] = 'on';
            $value === false || $_POST[$name] = $value === true ? 'on' : $value;
        }
        foreach ($edit->items as $itemId => $item) {
            $_POST['agg_color_' . $itemId] = (string) $item['color_template'];
            $item['skip'] && $_POST['agg_skip_' . $itemId] = 'on';
            $item['total'] && $_POST['agg_total_' . $itemId] = 'on';
        }
        $_REQUEST = $_POST;
        // The legacy validators report through the session, as they did for the page.
        $_SESSION = ['sess_user_id' => $command['actor'], 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];
        // Same fields, in the same order, as aggregate_form_save() validated them.
        $save = ['id' => $id, 'name' => form_input_validate($edit->name, 'name', '', false, 3), 'graph_template_id' => $edit->graphTemplateId,
            'gprint_prefix' => form_input_validate($edit->gprintPrefix, 'gprint_prefix', '', true, 3), 'gprint_format' => $edit->gprintFormat ? 'on' : '',
            'graph_type' => form_input_validate((string) $edit->graphType, 'graph_type', '', false, 3), 'total' => form_input_validate((string) $edit->total, 'total', '', false, 3),
            'total_type' => form_input_validate((string) $edit->totalType, 'total_type', '', false, 3), 'total_prefix' => form_input_validate($edit->totalPrefix, 'total_prefix', '', true, 3),
            'order_type' => form_input_validate((string) $edit->orderType, 'order_type', '', false, 3), 'user_id' => $command['actor']];
        $parametersNew = aggregate_validate_graph_params($_POST, true);
        $templateItems = aggregate_graph_validate_request_items($edit->graphTemplateId);
        if (is_error_message()) {
            throw new AggregateTemplateRejected('Enter a valid value.', [], (string) array_key_first($_SESSION['sess_error_fields']));
        }
        $unknown = array_diff_key($edit->items, $templateItems);
        if ($unknown !== []) {
            throw new AggregateTemplateRejected('Invalid command.', [], 'items');
        }
        // The page's own comparison: only a changed template row is saved again, and pushed out.
        $saveTemplate = $previous === null;
        foreach (['name', 'gprint_prefix', 'gprint_format', 'graph_type', 'total', 'total_type', 'total_prefix', 'order_type'] as $column) {
            $saveTemplate = $saveTemplate || (string) $previous[$column] !== (string) $save[$column];
        }
        $saved = $saveTemplate ? (int) sql_save($save, 'aggregate_graph_templates', 'id') : $id;
        $saved < 1 || ($id > 0 && $saved !== $id) and throw new RuntimeException('Save was not confirmed.');
        if ($saveTemplate) {
            // The aggregate graphs that follow the template take its new values at once.
            $write = $db->prepare("UPDATE aggregate_graphs SET gprint_prefix = ?, gprint_format = ?, graph_type = ?, total = ?, total_prefix = ?, order_type = ? WHERE aggregate_template_id = ? AND template_propogation = 'on'");
            $write->execute([$save['gprint_prefix'], $save['gprint_format'], $save['graph_type'], $save['total'], $save['total_prefix'], $save['order_type'], $saved]);
        }
        $parametersNew['aggregate_template_id'] = $saved;
        $parametersChanged = $parameters === [];
        foreach ($parameters as $column => $old) {
            $parametersChanged = $parametersChanged || (isset($parametersNew[$column]) && !aggregateTemplateWorkerSame($old, $parametersNew[$column]));
        }
        $parametersChanged && sql_save($parametersNew, 'aggregate_graph_templates_graph', 'aggregate_template_id', false) === false && throw new RuntimeException('Save was not confirmed.');
        // Every item of the graph template is saved, one the form did not post as not skipped and not totalled.
        $itemsChanged = false;
        $toSave = [];
        foreach ($templateItems as $itemId => $data) {
            $item = $edit->items[$itemId] ?? ['color_template' => 0, 'skip' => false, 'total' => false];
            $new = ['aggregate_template_id' => $saved, 'graph_templates_item_id' => $itemId, 'sequence' => (int) $data['sequence'], 'color_template' => $item['color_template'],
                'item_skip' => $item['skip'] ? 'on' : '', 'item_total' => $item['total'] ? 'on' : ''];
            $old = $stored[$itemId] ?? null;
            // Unlike the page, an item that was only unticked counts as changed.
            foreach (['sequence', 'color_template', 'item_skip', 'item_total'] as $column) {
                $itemsChanged = $itemsChanged || $old === null || (string) $old[$column] !== (string) $new[$column];
            }
            $toSave[] = $old === null ? $new : $new + $old;
        }
        $itemsChanged && !aggregate_graph_items_save($toSave, 'aggregate_graph_templates_item') && throw new RuntimeException('Save was not confirmed.');
        // Read back what the next editor will show before the push-out builds on it.
        $row = aggregateTemplateWorkerTemplate($db, $saved, true);
        $back = aggregateTemplateWorkerItems($db, $saved, true);
        $mismatch = $row === null || $row['name'] !== $edit->name || $row['gprint_prefix'] !== $edit->gprintPrefix || $row['total_prefix'] !== $edit->totalPrefix
            || (int) $row['graph_type'] !== $edit->graphType || (int) $row['total'] !== $edit->total || (int) $row['total_type'] !== $edit->totalType || (int) $row['order_type'] !== $edit->orderType
            || aggregateTemplateWorkerParameters($db, $saved, true) === [];
        // Every graph parameter the form validated is what the row holds now, even where the database coerced it.
        foreach (aggregateTemplateWorkerParameters($db, $saved, true) as $column => $value) {
            $mismatch = $mismatch || (array_key_exists($column, $parametersNew) && !aggregateTemplateWorkerSame($value, $parametersNew[$column]));
        }
        foreach ($toSave as $item) {
            $after = $back[(int) $item['graph_templates_item_id']] ?? null;
            $mismatch = $mismatch || $after === null || (string) $after['item_skip'] !== (string) $item['item_skip'] || (string) $after['item_total'] !== (string) $item['item_total']
                || (int) $after['color_template'] !== (int) $item['color_template'];
        }
        $mismatch && throw new RuntimeException('Save was not confirmed.');
        $changed = $saveTemplate || $parametersChanged || $itemsChanged;
        $graphs = $changed ? $graphs : 0;
        // A template no aggregate graph uses has nothing to regenerate; with graphs, the push-out must succeed or the save is undone.
        if ($graphs > 0 && !push_out_aggregates($saved)) {
            throw new AggregateTemplateRegenerationFailed();
        }
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['id' => $saved, 'changed' => $changed, 'graphs' => $graphs];
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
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
