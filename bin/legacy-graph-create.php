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
foreach ([
    'api_data_source', 'api_device', 'api_graph', 'api_tree', 'data_query',
    'graph_template_input', 'html_form_template', 'html_graph', 'poller',
    'snmp', 'sort', 'template', 'utility',
] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const GRAPH_CREATE_MARKER = 'KADUPUL_GRAPH_CREATE_RESULT';

/**
 * Collect override prompt fields for a Graph Template when graph_template_has_override() is true.
 *
 * @return list<array{key: string, label: string, value: string}>
 */
function graphCreatePrompts(int $snmpQueryId, int $graphTemplateId): array
{
    if (!graph_template_has_override($graphTemplateId)) {
        return [];
    }
    $prompts = [];
    $gtRow = db_fetch_row_prepared(
        'SELECT gt.name AS template_name, gtg.* FROM graph_templates AS gt INNER JOIN graph_templates_graph AS gtg ON gt.id = gtg.graph_template_id WHERE gt.id = ? AND gtg.local_graph_id = 0',
        [$graphTemplateId],
    );
    foreach (['title' => __('Graph Title'), 'vertical_label' => __('Vertical Label'), 'height' => __('Height'), 'width' => __('Width')] as $col => $label) {
        if (($gtRow['t_' . $col] ?? '') === 'on') {
            $prompts[] = [
                'key' => sprintf('g_%d_%d_%s', $snmpQueryId, $graphTemplateId, $col),
                'label' => sprintf('%s (%s)', $label, (string) ($gtRow['template_name'] ?? '')),
                'value' => (string) ($gtRow[$col] ?? ''),
            ];
        }
    }

    foreach (db_fetch_assoc_prepared('SELECT id, name, column_name FROM graph_template_input WHERE graph_template_id = ? ORDER BY name, id', [$graphTemplateId]) as $inp) {
        $col = graph_template_input_column($inp['column_name'] ?? null);
        if ($col === null) {
            continue;
        }
        $prompts[] = [
            'key' => sprintf('gi_%d_%d_%d_%s', $snmpQueryId, $graphTemplateId, (int) $inp['id'], $col),
            'label' => (string) $inp['name'],
            'value' => '',
        ];
    }

    $dataTemplates = db_fetch_assoc_prepared(
        'SELECT dt.id AS data_template_id, dt.name AS data_template_name, dtd.*
        FROM data_template AS dt
        INNER JOIN data_template_rrd AS dtr ON dtr.data_template_id = dt.id
        INNER JOIN data_template_data AS dtd ON dtd.data_template_id = dt.id
        INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
        WHERE dtr.local_data_id = 0 AND dtd.local_data_id = 0 AND gti.local_graph_id = 0 AND gti.graph_template_id = ?
        GROUP BY dt.id ORDER BY dt.name',
        [$graphTemplateId],
    );
    foreach ($dataTemplates as $dt) {
        $dtId = (int) $dt['data_template_id'];
        $dtName = (string) ($dt['data_template_name'] ?? '');
        if (($dt['t_name'] ?? '') === 'on') {
            $prompts[] = [
                'key' => sprintf('d_%d_%d_%d_name', $snmpQueryId, $graphTemplateId, $dtId),
                'label' => sprintf('%s (%s)', __('Data Source Name'), $dtName),
                'value' => (string) ($dt['name'] ?? ''),
            ];
        }
        foreach (db_fetch_assoc_prepared('SELECT id, data_source_name, t_rrd_maximum, rrd_maximum, t_rrd_minimum, rrd_minimum FROM data_template_rrd WHERE data_template_id = ? AND local_data_id = 0', [$dtId]) as $dti) {
            $dtiId = (int) $dti['id'];
            if (($dti['t_rrd_minimum'] ?? '') === 'on') {
                $prompts[] = [
                    'key' => sprintf('di_%d_%d_%d_%d_rrd_minimum', $snmpQueryId, $graphTemplateId, $dtId, $dtiId),
                    'label' => sprintf('%s (%s)', __('Minimum Value'), (string) $dti['data_source_name']),
                    'value' => (string) ($dti['rrd_minimum'] ?? '0'),
                ];
            }
            if (($dti['t_rrd_maximum'] ?? '') === 'on') {
                $prompts[] = [
                    'key' => sprintf('di_%d_%d_%d_%d_rrd_maximum', $snmpQueryId, $graphTemplateId, $dtId, $dtiId),
                    'label' => sprintf('%s (%s)', __('Maximum Value'), (string) $dti['data_source_name']),
                    'value' => (string) ($dti['rrd_maximum'] ?? '100'),
                ];
            }
        }
        $dataInputId = (int) ($dt['data_input_id'] ?? 0);
        $dtdId = (int) ($dt['id'] ?? 0);
        if ($dataInputId > 0 && $dtdId > 0) {
            foreach (db_fetch_assoc_prepared("SELECT dif.id, dif.name, dif.type_code, did.t_value, did.value FROM data_input_fields AS dif INNER JOIN data_input_data AS did ON did.data_input_field_id = dif.id AND did.data_template_data_id = ? WHERE dif.data_input_id = ? AND dif.input_output = 'in' AND did.t_value = 'on' ORDER BY dif.name, dif.id", [$dtdId, $dataInputId]) as $cf) {
                $typeCode = (string) ($cf['type_code'] ?? '');
                if ($typeCode !== '' && preg_match('/^' . VALID_HOST_FIELDS . '$/i', $typeCode) === 1) {
                    continue;
                }
                if ($snmpQueryId > 0 && in_array($typeCode, ['index_type', 'index_value', 'output_type'], true)) {
                    continue;
                }
                $prompts[] = [
                    'key' => sprintf('c_%d_%d_%d_%d', $snmpQueryId, $graphTemplateId, $dtId, (int) $cf['id']),
                    'label' => sprintf('%s (%s)', (string) $cf['name'], $dtName),
                    'value' => (string) ($cf['value'] ?? ''),
                ];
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
    if (!is_array($command)
        || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > GraphEdit::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, $actions, true)
        || !is_array($command['payload'] ?? null)) {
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
    dataInputWorkerAuthorize($db, $command['actor'], [8, 5]);
    $payload = $command['payload'];
    $id = $command['id'];
    $_SESSION = ['sess_user_id' => $command['actor'], 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];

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
                $defaultGraphId = (int) (read_user_setting('default_sgg_' . $qid, '0', true, $command['actor']) ?: ($queryGraphs[0]['id'] ?? 0));

                $columns = [];
                $rowsOut = [];
                $hasNext = false;
                $xmlError = !is_array($xml) || empty($xml['fields']) || !is_array($xml['fields']);

                if (!$xmlError) {
                    $matchedIndexes = [];
                    $indexWhere = graphs_new_snmp_index_filter_where($hostId, $qid, $filter, $matchedIndexes);
                    if ($filter === '' || $matchedIndexes !== []) {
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
                            'alphabetic' => 'ORDER BY snmp_index',
                            default => 'ORDER BY snmp_index',
                        };
                        $offset = ($qPage - 1) * $effectiveRows;
                        $limit = $effectiveRows + 1;
                        $fetchedRows = db_fetch_assoc("SELECT " . implode(', ', $selectCols) . "
                            FROM host_snmp_cache
                            WHERE host_id = $hostId AND snmp_query_id = $qid $indexWhere
                            GROUP BY host_id, snmp_query_id, snmp_index
                            $orderSql
                            LIMIT $offset, $limit");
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
        foreach ($templateIds as $tid) {
            $exists = db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE id = ?', [$tid]);
            if ($exists === false || $exists === null) {
                throw new GraphRejected('Select a valid Graph Template.');
            }
            $selectedArray['cg'][$tid][$tid] = true;
            foreach (graphCreatePrompts(0, $tid) as $p) {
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
                foreach (graphCreatePrompts($qid, $gtId) as $p) {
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
            foreach ($overrides as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $_POST[$k] = (string) $v;
                }
            }
            $_REQUEST = ['selected_graphs_array' => serialize($selectedArray)] + $_POST;
            $beforeCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$hostId]);
            if (!host_new_graphs_save($hostId)) {
                throw new GraphRejected('Unable to create Graphs with the submitted values.');
            }
            $afterCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$hostId]);
            $db->commit();
            $status = 'ok';
            $result = ['created' => max(0, $afterCount - $beforeCount), 'prompts' => []];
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
        run_data_query($id, $queryId);
        $db->commit();
        $status = 'ok';
        $result = ['reloaded' => $queryId];
    } elseif ($command['action'] === 'preference') {
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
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
        foreach ($settings as $name => $val) {
            if (is_string($name) && is_int($val)) {
                set_user_setting($name, (string) $val, $command['actor']);
            }
        }
        $db->commit();
        $status = 'ok';
        $result = ['saved' => true];
    }
} catch (DataInputWorkerDenied) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'denied';
} catch (GraphNotFound $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (GraphRejected $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'rejected';
    $result = ['message' => $error->getMessage(), 'field' => $error->field, 'parameters' => $error->parameters];
} catch (InvalidArgumentException|JsonException) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'rejected';
    $result = ['message' => 'Invalid command.', 'field' => null, 'parameters' => []];
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'failed';
    $result = ['error' => $error::class];
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
$envelope = is_array($command) ? $command : [];
echo GRAPH_CREATE_MARKER . '=' . json_encode([
    'actor' => $envelope['actor'] ?? 0,
    'action' => $envelope['action'] ?? '',
    'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '',
    'status' => $status,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
