<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';
require_once __DIR__ . '/worker-graph-parameters.php';
foreach ([
    'api_data_source', 'api_device', 'api_graph', 'api_tree', 'data_query',
    'graph_template_input', 'html_form_template', 'html_graph', 'poller',
    'snmp', 'sort', 'template', 'utility',
] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const GRAPH_CREATE_MARKER = 'KADUPUL_GRAPH_CREATE_RESULT';

/**
 * The values a Graph Template and its Data Templates leave to each graph, with what the templates say. A field that a
 * data query fills from its suggested values is not asked for, because the answer would replace them.
 *
 * @param array{graph: array<string, mixed>, graph_item: array<string, mixed>, data_source: array<string, mixed>, data_source_item: array<string, mixed>} $forms the legacy form definitions
 * @return list<array{key: string, label: string, kind: string, value: string, choices: array<int|string, string>, max_length: ?int, stored: bool}>
 */
function graphCreatePrompts(PDO $db, array $forms, int $graphTemplateId, int $snmpQueryId = 0, int $snmpQueryGraphId = 0): array
{
    static $graphFields = null, $inputFields = null, $sourceFields = null;

    if (!graph_template_has_override($graphTemplateId)) {
        return [];
    }
    $graphFields ??= \Kadupul\LegacyWorker\graph_parameter_fields($db, $forms['graph'], 'graph_templates_graph');
    $inputFields ??= \Kadupul\LegacyWorker\graph_parameter_fields($db, $forms['graph_item'], 'graph_templates_item', ['task_item_id']);
    $sourceFields ??= \Kadupul\LegacyWorker\graph_parameter_fields($db, $forms['data_source'], 'data_template_data', ['data_source_path', 'data_input_id']);

    $prompts = [];
    $ask = static function (string $key, string $label, string $of, string $value, array $field) use (&$prompts): void {
        [$kind, $choices] = $field['method'] === 'credential' ? ['credential', []] : \Kadupul\LegacyWorker\field_control($field, $value);
        // A credential does not leave the worker; the page says only that the template has one.
        $credential = $kind === 'credential';
        $prompts[] = ['key' => $key, 'label' => sprintf('%s (%s)', $label, $of), 'kind' => $kind, 'value' => $credential ? '' : $value, 'choices' => $choices, 'max_length' => $field['max_length'], 'stored' => $credential && $value !== ''];
    };
    // The step and the heartbeat follow the data source profile, so the form never showed them.
    $askOpen = static function (string $prefix, string $of, array $fields, array $row, array $suggested) use ($ask): void {
        foreach ($fields as $name => $field) {
            if (($row['t_' . $name] ?? '') === 'on' && $field['method'] !== 'hidden' && !in_array($name, $suggested, true)) {
                $ask($prefix . $name, $field['label'], $of, (string) $row[$name], $field);
            }
        }
    };

    $template = db_fetch_row_prepared('SELECT gt.name AS template_name, gtg.* FROM graph_templates AS gt INNER JOIN graph_templates_graph AS gtg ON gt.id = gtg.graph_template_id WHERE gt.id = ? AND gtg.local_graph_id = 0', [$graphTemplateId]);
    $of = (string) ($template['template_name'] ?? '');
    $suggested = array_column(db_fetch_assoc_prepared('SELECT DISTINCT field_name FROM snmp_query_graph_sv WHERE snmp_query_graph_id = ?', [$snmpQueryGraphId]), 'field_name');
    $askOpen("g_{$snmpQueryId}_{$graphTemplateId}_", $of, $graphFields, $template, $suggested);

    foreach (db_fetch_assoc_prepared('SELECT id, name, column_name FROM graph_template_input WHERE graph_template_id = ? ORDER BY column_name, name, id', [$graphTemplateId]) as $input) {
        $column = graph_template_input_column($input['column_name'] ?? null);
        // The data source of an item exists only after its graph has been created.
        if ($column === null || $column === 'task_item_id') {
            continue;
        }
        $item = db_fetch_row_prepared("SELECT gti.`$column` FROM graph_template_input_defs AS gtid INNER JOIN graph_templates_item AS gti ON gti.id = gtid.graph_template_item_id WHERE gtid.graph_template_input_id = ? AND gti.graph_template_id = ? ORDER BY gti.sequence LIMIT 1", [(int) $input['id'], $graphTemplateId]);
        if ($item !== []) {
            $ask("gi_{$snmpQueryId}_{$graphTemplateId}_{$input['id']}_$column", (string) $input['name'], $of, (string) $item[$column], $inputFields[$column]);
        }
    }

    $dataTemplates = db_fetch_assoc_prepared(
        'SELECT DISTINCT dt.name AS template_name, dtd.*
        FROM data_template AS dt
        INNER JOIN data_template_rrd AS dtr ON dtr.data_template_id = dt.id
        INNER JOIN data_template_data AS dtd ON dtd.data_template_id = dt.id
        INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
        WHERE dtr.local_data_id = 0 AND dtd.local_data_id = 0 AND gti.local_graph_id = 0 AND gti.graph_template_id = ?
        ORDER BY dt.name, dt.id',
        [$graphTemplateId],
    );
    foreach ($dataTemplates as $source) {
        $sourceId = (int) $source['data_template_id'];
        $sourceOf = (string) $source['template_name'];
        $scope = "{$snmpQueryId}_{$graphTemplateId}_{$sourceId}_";
        $suggested = array_column(db_fetch_assoc_prepared('SELECT DISTINCT field_name FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = ? AND data_template_id = ?', [$snmpQueryGraphId, $sourceId]), 'field_name');
        $askOpen("d_$scope", $sourceOf, $sourceFields, $source, $suggested);

        // The outputs an item can have are those of the data input of its template.
        $forms['data_source_item']['data_input_field_id']['sql'] = "SELECT id, CONCAT(data_name, ' - ', name) AS name FROM data_input_fields WHERE data_input_id = " . (int) $source['data_input_id'] . " AND input_output = 'out' AND update_rra = 'on' ORDER BY data_name, name";
        $itemFields = \Kadupul\LegacyWorker\graph_parameter_fields($db, $forms['data_source_item'], 'data_template_rrd');
        foreach (db_fetch_assoc_prepared('SELECT * FROM data_template_rrd WHERE data_template_id = ? AND local_data_id = 0 ORDER BY id', [$sourceId]) as $item) {
            $askOpen("di_$scope{$item['id']}_", (string) $item['data_source_name'], $itemFields, $item, $suggested);
        }

        foreach (db_fetch_assoc_prepared("SELECT dif.id, dif.name, dif.data_name, dif.type_code, did.value FROM data_input_fields AS dif INNER JOIN data_input_data AS did ON did.data_input_field_id = dif.id AND did.data_template_data_id = ? WHERE dif.data_input_id = ? AND dif.input_output = 'in' AND did.t_value = 'on' ORDER BY dif.sequence, dif.name, dif.id", [(int) $source['id'], (int) $source['data_input_id']]) as $field) {
            // The data query supplies its index. A device supplies only the fields that the template does not leave open.
            if ($snmpQueryId < 1 || preg_match('/\A(?:index_type|index_value|output_type)\z/i', (string) $field['type_code']) !== 1) {
                $ask("c_$scope{$field['id']}", (string) $field['name'], $sourceOf, (string) $field['value'], ['method' => graphs_new_credential_field($field) ? 'credential' : 'textbox', 'options' => null, 'max_length' => null]);
            }
        }
    }

    return $prompts;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    $actions = ['catalog', 'create', 'reload_query', 'preference'];
    if (!\Kadupul\LegacyWorker\is_command_envelope($command, $actions, GraphEdit::ID_MAX)) {
        throw new InvalidArgumentException('Invalid command.');
    }

    $db = \Kadupul\LegacyWorker\database_connection($database_sessions, "$database_hostname:$database_port:$database_default", $config['poller_id'] ?? 0);
    \Kadupul\LegacyWorker\begin_repeatable_read($db);
    dataInputWorkerAuthorize($db, $command['actor'], [8, 5]);
    $payload = $command['payload'];
    $id = $command['id'];
    $_SESSION = \Kadupul\LegacyWorker\editor_session($command['actor']);

    if ($command['action'] === 'catalog') {
        $hostExplicit = (bool) ($payload['host_explicit'] ?? false);
        $hostId = $hostExplicit ? $id : graphs_new_default_host_id();
        if ($hostId > 0 && !graphs_new_host_is_allowed($hostId)) {
            throw new DataInputWorkerDenied('Access denied.');
        }

        $savedGraphType = (int) read_user_setting('graph_type', (string) (read_config_option('default_graphs_new_dropdown') ?: -2), true, $command['actor']);
        if ($savedGraphType === 0 || $savedGraphType < -2) {
            $savedGraphType = -2;
        }
        $graphType = is_int($payload['graph_type'] ?? null) ? $payload['graph_type'] : $savedGraphType;
        $filter = is_string($payload['filter'] ?? null) ? $payload['filter'] : '';
        $rowsReq = (int) ($payload['rows'] ?? -1);
        $effectiveRows = $rowsReq > 0 ? min(100, $rowsReq) : max(10, min(100, (int) (read_user_setting('num_rows_table', (string) (read_config_option('num_rows_table') ?: 25), true, $command['actor']) ?: 25)));
        $queryPages = is_array($payload['query_pages'] ?? null) ? $payload['query_pages'] : [];

        $allowedDevicesSql = get_allowed_management_device_ids_sql();
        $devices = [['id' => 0, 'name' => __('None')]];
        foreach (db_fetch_assoc("SELECT id, CONCAT_WS('', description, ' (', hostname, ')') AS name FROM host WHERE id IN ($allowedDevicesSql) ORDER BY description, hostname") as $d) {
            $devices[] = ['id' => (int) $d['id'], 'name' => (string) $d['name']];
        }

        $header = __('New Graphs for None Host Type');
        if ($hostId > 0) {
            $hostRow = db_fetch_row_prepared('SELECT id, description, hostname, host_template_id FROM host WHERE id = ?', [$hostId]);
            if ($hostRow !== []) {
                $htName = !empty($hostRow['host_template_id'])
                    ? (string) db_fetch_cell_prepared('SELECT name FROM host_template WHERE id = ?', [(int) $hostRow['host_template_id']])
                    : '';
                $header = __('New Graphs for [ %s ] (%s %s)', (string) $hostRow['description'], (string) $hostRow['hostname'], $htName);
            }
        }

        $hostQueries = $hostId > 0 ? db_fetch_assoc_prepared('SELECT sq.id, sq.name FROM snmp_query AS sq INNER JOIN host_snmp_query AS hsq ON hsq.snmp_query_id = sq.id WHERE hsq.host_id = ? ORDER BY sq.name', [$hostId]) : [];
        $graphTypeChoices = [
            ['id' => -2, 'name' => __('All')],
            ['id' => -1, 'name' => __('Graph Template Based')],
        ];
        $validQueryIds = [];
        foreach ($hostQueries as $hq) {
            $qid = (int) $hq['id'];
            $validQueryIds[$qid] = true;
            $graphTypeChoices[] = ['id' => $qid, 'name' => (string) $hq['name']];
        }
        if ($graphType > 0 && !isset($validQueryIds[$graphType])) {
            $graphType = -2;
        }

        $availableTemplates = [];
        $hostTemplates = [];
        $createdTemplateIds = [];
        if ($graphType < 0) {
            foreach (db_fetch_assoc_prepared(
                "SELECT gt.id, gt.name
                FROM graph_templates AS gt
                LEFT JOIN snmp_query_graph AS sqg ON sqg.graph_template_id = gt.id
                WHERE sqg.name IS NULL
                AND gt.id NOT IN (SELECT graph_template_id FROM host_graph WHERE host_id = ?)
                AND gt.multiple = ''
                UNION
                SELECT id, name FROM graph_templates WHERE multiple = 'on'
                ORDER BY name",
                [$hostId],
            ) as $at) {
                $availableTemplates[] = ['id' => (int) $at['id'], 'name' => (string) $at['name']];
            }

            if ($hostId > 0) {
                foreach (db_fetch_assoc_prepared(
                    "SELECT DISTINCT gl.graph_template_id FROM graph_local AS gl INNER JOIN graph_templates AS gt ON gt.id = gl.graph_template_id WHERE gl.host_id = ? AND gt.multiple = '' AND gl.snmp_query_id = 0",
                    [$hostId],
                ) as $ct) {
                    $createdTemplateIds[(int) $ct['graph_template_id']] = true;
                }
            }

            $likeParams = [$hostId];
            $likeSql = '';
            if ($filter !== '') {
                $likeSql = ' AND gt.name LIKE ?';
                $likeParams[] = '%' . $filter . '%';
            }
            foreach (db_fetch_assoc_prepared(
                "SELECT gt.id, gt.name FROM host_graph AS hg INNER JOIN graph_templates AS gt ON hg.graph_template_id = gt.id WHERE hg.host_id = ?$likeSql ORDER BY gt.name",
                $likeParams,
            ) as $ht) {
                $tid = (int) $ht['id'];
                $hostTemplates[] = [
                    'id' => $tid,
                    'name' => (string) $ht['name'],
                    'created' => isset($createdTemplateIds[$tid]),
                ];
            }
        }

        $dataQueries = [];
        if ($graphType !== -1 && $hostId > 0) {
            foreach ($hostQueries as $hq) {
                $qid = (int) $hq['id'];
                if ($graphType > 0 && $qid !== $graphType) {
                    continue;
                }
                $qPage = max(1, (int) ($queryPages[$qid] ?? $queryPages[(string) $qid] ?? 1));
                $xml = get_data_query_array($qid);
                $queryGraphs = [];
                $createdIndexesByGraph = [];
                foreach (db_fetch_assoc_prepared('SELECT id, name FROM snmp_query_graph WHERE snmp_query_id = ? ORDER BY name', [$qid]) as $sqg) {
                    $sqgId = (int) $sqg['id'];
                    $queryGraphs[] = ['id' => $sqgId, 'name' => (string) $sqg['name']];
                    $encodedList = [];
                    foreach (db_fetch_assoc_prepared('SELECT DISTINCT snmp_index FROM graph_local WHERE snmp_query_graph_id = ? AND host_id = ?', [$sqgId, $hostId]) as $cg) {
                        $encodedList[] = (string) encode_data_query_index((string) $cg['snmp_index']);
                    }
                    $createdIndexesByGraph[$sqgId] = $encodedList;
                }
                $defaultGraphId = (int) read_user_setting('default_sgg_' . $qid, '0', true, $command['actor']);
                if (!isset($createdIndexesByGraph[$defaultGraphId])) {
                    // None chosen yet, or the chosen one is gone.
                    $defaultGraphId = $queryGraphs[0]['id'] ?? 0;
                }

                $columns = [];
                $rowsOut = [];
                $hasNext = false;
                $xmlError = !is_array($xml) || empty($xml['fields']) || !is_array($xml['fields']);

                if (!$xmlError) {
                    $matchedIndexes = [];
                    $indexWhere = graphs_new_snmp_index_filter_where($hostId, $qid, $filter, $matchedIndexes);
                    if ($filter !== '' && $matchedIndexes === []) {
                        $qPage = 1;
                    } else {
                        $cachedFieldRows = db_fetch_assoc_prepared('SELECT DISTINCT field_name FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', [$hostId, $qid]);
                        $cachedFields = [];
                        foreach ($cachedFieldRows as $cfr) {
                            $fn = (string) ($cfr['field_name'] ?? '');
                            if ($fn !== '' && preg_match('/\A[A-Za-z0-9_.-]+\z/', $fn) === 1) {
                                $cachedFields[$fn] = true;
                            }
                        }
                        foreach ($xml['fields'] as $fieldName => $fieldDef) {
                            if (is_array($fieldDef) && in_array($fieldDef['direction'] ?? '', ['input', 'input-output'], true) && isset($cachedFields[$fieldName])) {
                                $columns[] = ['key' => (string) $fieldName, 'label' => (string) ($fieldDef['name'] ?? $fieldName)];
                            }
                        }

                        $selectCols = ['snmp_index'];
                        foreach ($columns as $colDef) {
                            $quotedField = db_qstr($colDef['key']);
                            $quotedAlias = '`' . str_replace('`', '``', $colDef['key']) . '`';
                            $selectCols[] = "MAX(CASE WHEN field_name = $quotedField THEN field_value ELSE NULL END) AS $quotedAlias";
                        }
                        $orderType = (string) ($xml['index_order_type'] ?? '');
                        $orderSql = match ($orderType) {
                            'numeric' => 'ORDER BY CAST(snmp_index AS UNSIGNED)',
                            'natural' => 'ORDER BY INET_ATON(snmp_index)',
                            default => 'ORDER BY snmp_index',
                        };
                        $limit = $effectiveRows + 1;
                        $fetch = static fn(int $page): array => db_fetch_assoc("SELECT " . implode(', ', $selectCols) . "
                            FROM host_snmp_cache
                            WHERE host_id = $hostId AND snmp_query_id = $qid $indexWhere
                            GROUP BY host_id, snmp_query_id, snmp_index
                            $orderSql
                            LIMIT " . ($page - 1) * $effectiveRows . ", $limit");
                        $fetchedRows = $fetch($qPage);
                        if ($fetchedRows === [] && $qPage > 1) {
                            // A page past the end, for example after a reload with fewer rows.
                            $qPage = 1;
                            $fetchedRows = $fetch($qPage);
                        }
                        $hasNext = count($fetchedRows) > $effectiveRows;
                        foreach (array_slice($fetchedRows, 0, $effectiveRows) as $fr) {
                            $encoded = (string) encode_data_query_index((string) $fr['snmp_index']);
                            $cells = [];
                            foreach ($columns as $colDef) {
                                $cells[] = (string) ($fr[$colDef['key']] ?? '');
                            }
                            $alreadyCreated = isset($createdIndexesByGraph[$defaultGraphId]) && in_array($encoded, $createdIndexesByGraph[$defaultGraphId], true);
                            $rowsOut[] = [
                                'encoded_index' => $encoded,
                                'cells' => $cells,
                                'created' => $alreadyCreated,
                            ];
                        }
                    }
                }

                $dataQueries[] = [
                    'id' => $qid,
                    'name' => (string) $hq['name'],
                    'xml_error' => $xmlError,
                    'columns' => $columns,
                    'rows' => $rowsOut,
                    'page' => $qPage,
                    'has_next' => $hasNext,
                    'graph_types' => $queryGraphs,
                    'selected_graph_type' => $defaultGraphId,
                ];
            }
        }

        $db->commit();
        $status = 'ok';
        $result = [
            'header' => $header,
            'host_id' => $hostId,
            'graph_type' => $graphType,
            'filter' => $filter,
            'rows' => $rowsReq,
            'effective_rows' => $effectiveRows,
            'devices' => $devices,
            'graph_types' => $graphTypeChoices,
            'available_templates' => $availableTemplates,
            'host_templates' => $hostTemplates,
            'data_queries' => $dataQueries,
        ];
    } elseif ($command['action'] === 'create') {
        $hostId = $id;
        $templateIds = is_array($payload['template_ids'] ?? null) ? array_values(array_unique(array_filter(array_map('intval', $payload['template_ids']), static fn(int $v): bool => $v > 0))) : [];
        $queries = is_array($payload['queries'] ?? null) ? $payload['queries'] : [];
        $overrides = is_array($payload['overrides'] ?? null) ? $payload['overrides'] : [];
        $overridesSubmitted = (bool) ($payload['overrides_submitted'] ?? false);

        if (!graphs_new_host_is_allowed($hostId, $queries !== [])) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if ($templateIds === [] && $queries === []) {
            throw new GraphRejected('Select at least one Graph Template or Data Query row.');
        }

        $selectedArray = [];
        $prompts = [];
        $forms = ['graph' => $struct_graph, 'graph_item' => $struct_graph_item, 'data_source' => $struct_data_source, 'data_source_item' => $struct_data_source_item];
        foreach ($templateIds as $tid) {
            $exists = db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE id = ?', [$tid]);
            if ($exists === false || $exists === null) {
                throw new GraphRejected('Select a valid Graph Template.');
            }
            $selectedArray['cg'][$tid][$tid] = true;
            foreach (graphCreatePrompts($db, $forms, $tid) as $p) {
                $prompts[$p['key']] = $p;
            }
        }

        foreach ($queries as $rawQid => $qSpec) {
            $qid = (int) $rawQid;
            if (!is_array($qSpec)) {
                continue;
            }
            $sqgId = (int) ($qSpec['graph_type_id'] ?? 0);
            $indexes = is_array($qSpec['indexes'] ?? null) ? $qSpec['indexes'] : [];
            if ($qid < 1 || $sqgId < 1 || $indexes === []) {
                continue;
            }
            $gtId = (int) db_fetch_cell_prepared('SELECT graph_template_id FROM snmp_query_graph WHERE id = ? AND snmp_query_id = ?', [$sqgId, $qid]);
            if ($gtId < 1) {
                throw new GraphRejected('Select a valid Data Query Graph Type.');
            }
            foreach ($indexes as $encIdx) {
                if (is_string($encIdx) && preg_match('/\A[a-f0-9]{32}\z/', $encIdx) === 1) {
                    $selectedArray['sg'][$qid][$sqgId][$encIdx] = true;
                }
            }
            if (!empty($selectedArray['sg'][$qid][$sqgId])) {
                foreach (graphCreatePrompts($db, $forms, $gtId, $qid, $sqgId) as $p) {
                    $prompts[$p['key']] = $p;
                }
            }
        }

        if ($selectedArray === []) {
            throw new GraphRejected('Select at least one Graph Template or Data Query row.');
        }

        if ($prompts !== [] && !$overridesSubmitted) {
            $db->commit();
            $status = 'ok';
            $result = ['created' => 0, 'prompts' => array_values($prompts)];
        } else {
            $_POST = [];
            // Only what the templates leave open is taken from the page.
            $overrides = array_filter(array_intersect_key($overrides, $prompts), is_scalar(...));
            foreach ($overrides as $key => $value) {
                $prompts[$key]['value'] = $prompts[$key]['kind'] === 'credential' ? '' : (string) $value;
            }
            // The page did not show the credential of the template, so a field left blank keeps it.
            $overrides = array_filter($overrides, static fn(mixed $value, string $key): bool => $value !== '' || !$prompts[$key]['stored'], ARRAY_FILTER_USE_BOTH);
            foreach ($overrides as $k => $v) {
                $_POST[$k] = (string) $v;
            }
            $_REQUEST = ['selected_graphs_array' => serialize($selectedArray)] + $_POST;
            $beforeCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$hostId]);
            if (host_new_graphs_save($hostId)) {
                $afterCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$hostId]);
                $db->commit();
                $status = 'ok';
                $result = ['created' => max(0, $afterCount - $beforeCount), 'prompts' => []];
            } else {
                // As the old page did, ask for the same values again with the answers, and say which were refused. A
                // credential is not sent back, so one that was answered or refused has to be typed again.
                $refused = array_values(array_intersect(array_keys($prompts), $_SESSION['sess_error_fields'] ?? []));
                $retype = array_filter(array_keys($prompts), static fn(string $key): bool => $prompts[$key]['kind'] === 'credential'
                    && (in_array($key, $refused, true) || ($overrides[$key] ?? '') !== ''));
                \Kadupul\LegacyWorker\roll_back($db);
                $status = 'rejected';
                $result = [
                    'message' => 'Unable to create Graphs with the submitted values.',
                    'prompts' => array_values($prompts),
                    'refused' => $refused,
                    'retype' => array_values($retype),
                ];
            }
        }
    } elseif ($command['action'] === 'reload_query') {
        $queryId = (int) ($payload['query_id'] ?? 0);
        if (!graphs_new_host_is_allowed($id, true)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        $associated = db_fetch_cell_prepared('SELECT snmp_query_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', [$id, $queryId]);
        if ($associated === false || $associated === null) {
            throw new GraphNotFound('Data Query is not associated with the selected Device.');
        }
        // The library runs nothing on a device that is down or disabled, and answers true all the same.
        $device = db_fetch_row_prepared('SELECT status, disabled FROM host WHERE id = ?', [$id]);
        $runs = (int) $device['status'] !== HOST_DOWN && $device['disabled'] !== 'on';
        // The library catches a refused statement, logs it and answers false, as it does for a device that does not answer.
        if (!run_data_query($id, $queryId)) {
            throw new RuntimeException('Data Query run was not confirmed.');
        }
        $db->commit();
        $status = 'ok';
        $result = ['reloaded' => $runs];
    } elseif ($command['action'] === 'preference') {
        $submittedSettings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $query = (int) ($payload['query'] ?? 0);
        $item = is_int($payload['item'] ?? null) ? $payload['item'] : null;
        if ($query > 0) {
            $found = $item === null
                ? db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE id = ?', [$query])
                : db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE snmp_query_id = ? AND id = ?', [$query, $item]);
            if ($found === false || $found === null) {
                throw new GraphRejected('Selected Data Query option does not exist.');
            }
        }
        foreach ($submittedSettings as $name => $val) {
            if (is_string($name) && is_int($val)) {
                // The default page size is stored as the number of rows the installation shows.
                set_user_setting($name, $name === 'num_rows_table' && $val === -1 ? (string) read_config_option('num_rows_table') : (string) $val, $command['actor']);
            }
        }
        $db->commit();
        $status = 'ok';
        $result = ['saved' => true];
    }
} catch (Throwable $error) {
    \Kadupul\LegacyWorker\roll_back($db);
    [$status, $result] = \Kadupul\LegacyWorker\editor_failure($error, $result, GraphNotFound::class, GraphRejected::class);
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
echo \Kadupul\LegacyWorker\command_result(GRAPH_CREATE_MARKER, $command, $status, $result);
exit($status === 'ok' ? 0 : 1);
