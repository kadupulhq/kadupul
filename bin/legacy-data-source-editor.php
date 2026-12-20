<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;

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
foreach (['api_data_source', 'api_device', 'api_graph', 'graph_data_removal', 'data_query', 'poller', 'rrd', 'template', 'utility'] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const DATA_SOURCE_MARKER = 'KADUPUL_DATA_SOURCE_RESULT';

/** @param array<string, mixed> $field */
function dataSourceWorkerIsSecret(array $field): bool
{
    $haystack = strtolower((string) ($field['data_name'] ?? '') . ' ' . (string) ($field['type_code'] ?? '') . ' ' . (string) ($field['name'] ?? ''));

    return str_contains($haystack, 'password') || str_contains($haystack, 'passphrase') || str_contains($haystack, 'priv_pass') || str_contains($haystack, 'auth_pass');
}

/** @return ?array<string, string> */
function dataSourceWorkerLocalRow(PDO $db, int $id, bool $lock): ?array
{
    $stmt = $db->prepare('SELECT id, host_id, data_template_id, snmp_query_id, snmp_index, orphan FROM data_local WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    return array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
}

/** @return array<string, string> */
function dataSourceWorkerDataRow(PDO $db, int $localDataId, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM data_template_data WHERE local_data_id = ? ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$localDataId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return [];
    }

    return array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
}

/** @return list<array<string, string>> */
function dataSourceWorkerRrdRows(PDO $db, int $localDataId, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM data_template_rrd WHERE local_data_id = ? ORDER BY data_source_name, id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$localDataId]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
        }
    }

    return $rows;
}

/** @return array<int, string> */
function dataSourceWorkerCustomValues(PDO $db, int $dataRowId, bool $lock): array
{
    if ($dataRowId < 1) {
        return [];
    }
    $stmt = $db->prepare('SELECT data_input_field_id, value FROM data_input_data WHERE data_template_data_id = ? ORDER BY data_input_field_id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$dataRowId]);
    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $values[(int) $row['data_input_field_id']] = (string) ($row['value'] ?? '');
    }

    return $values;
}

function dataSourceWorkerRevision(PDO $db, int $id, bool $lock): string
{
    $local = dataSourceWorkerLocalRow($db, $id, $lock);
    if ($local === null) {
        throw new DataSourceNotFound('Data Source not found.');
    }
    $data = dataSourceWorkerDataRow($db, $id, $lock);
    $rrds = dataSourceWorkerRrdRows($db, $id, $lock);
    $custom = dataSourceWorkerCustomValues($db, (int) ($data['id'] ?? 0), $lock);

    return DataSourceEdit::revision([
        'local' => $local,
        'data' => $data,
        'rrds' => $rrds,
        'custom' => $custom,
    ]);
}

function dataSourceWorkerIntervalText(int $seconds, int $profileId): string
{
    if ($seconds === 0 || $profileId === 0) {
        return __('External');
    }
    if ($seconds < 60) {
        return __('%d Seconds', $seconds);
    }
    if ($seconds === 60) {
        return __('1 Minute');
    }

    return __('%d Minutes', intdiv($seconds, 60));
}

/** @return array<int, string> */
function dataSourceWorkerAllowedDevices(PDO $db): array
{
    $allowedSql = get_allowed_management_device_ids_sql();
    $devices = [0 => __('None')];
    $stmt = $db->query("SELECT id, CONCAT_WS('', description, ' (', hostname, ')') AS name FROM host WHERE id IN ($allowedSql) ORDER BY description, hostname");
    foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $devices[(int) $row['id']] = (string) $row['name'];
    }

    return $devices;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    $actions = ['list', 'find', 'save', 'rrd_add', 'rrd_remove', 'toggle', 'select', 'apply'];
    if (!is_array($command)
        || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > DataSourceEdit::ID_MAX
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
    dataInputWorkerAuthorize($db, $command['actor'], [8, 3]);
    $payload = $command['payload'];
    $id = $command['id'];
    $_SESSION = ['sess_user_id' => $command['actor'], 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];

    if ($command['action'] === 'list') {
        $siteId = (int) ($payload['site_id'] ?? -1);
        $hostId = (int) ($payload['host_id'] ?? -1);
        $templateId = (int) ($payload['template_id'] ?? -1);
        $profile = (int) ($payload['profile'] ?? -1);
        $statusFilter = (int) ($payload['status'] ?? -1);
        $orphans = (bool) ($payload['orphans'] ?? false);
        $rfilter = is_string($payload['rfilter'] ?? null) ? $payload['rfilter'] : '';
        $rows = max(1, min(100, (int) ($payload['rows'] ?? 25)));
        $page = max(1, (int) ($payload['page'] ?? 1));
        $sortCol = in_array($payload['sort_column'] ?? '', ['name_cache', 'local_data_id', 'active', 'data_template_name'], true)
            ? (string) $payload['sort_column']
            : 'name_cache';
        $sortDir = ($payload['sort_direction'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

        set_request_var('rfilter', $rfilter);
        $allowedDevicesSql = get_allowed_management_device_ids_sql();
        $sqlWhere1 = data_source_list_rfilter_where();
        $sqlWhere2 = '';

        if ($hostId === -1) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . "(dl.host_id IN ($allowedDevicesSql) OR dl.host_id=0 OR dl.host_id IS NULL)";
            $sqlWhere2 .= " AND (gl.host_id IN ($allowedDevicesSql) OR gl.host_id=0 OR gl.host_id IS NULL)";
            $header = __('Data Sources [ All Devices ]');
        } elseif ($hostId === 0) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '(dl.host_id=0 OR dl.host_id IS NULL)';
            $sqlWhere2 .= ' AND (gl.host_id=0 OR gl.host_id IS NULL)';
            $header = __('Data Sources [ Non Device Based ]');
        } elseif (!is_device_allowed($hostId)) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '1=0';
            $sqlWhere2 .= ' AND 1=0';
            $header = __('Data Sources [ All Devices ]');
        } else {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . 'dl.host_id=' . $hostId;
            $sqlWhere2 .= ' AND gl.host_id=' . $hostId;
            $desc = (string) db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$hostId]);
            $header = __('Data Sources [ %s ]', $desc);
        }

        if ($siteId === 0) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '(h.site_id=0 OR h.site_id IS NULL)';
            $sqlWhere2 .= ' AND (h.site_id=0 OR h.site_id IS NULL)';
        } elseif ($siteId > 0) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . 'h.site_id=' . $siteId;
            $sqlWhere2 .= ' AND h.site_id=' . $siteId;
        }

        if ($templateId >= 0) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . 'dtd.data_template_id=' . $templateId;
        }
        if ($profile >= 0) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . 'dtd.data_source_profile_id=' . $profile;
        }
        if ($statusFilter === 1) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '(dtd.active = "on" AND (h.disabled = "" OR h.disabled IS NULL))';
        } elseif ($statusFilter === 2) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '(dtd.active = "" OR (h.disabled IS NOT NULL AND h.disabled != ""))';
        } elseif ($statusFilter === 3) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '(dl.snmp_index = "" AND dl.snmp_query_id > 0)';
        }

        $orphanJoin = '';
        if ($orphans) {
            $sqlWhere1 .= ($sqlWhere1 !== '' ? ' AND ' : 'WHERE ') . '((dl.snmp_index = "" AND dl.snmp_query_id > 0) OR dtr.graph_items IS NULL OR dtr.graph_items = 0 OR dl.orphan = 1)';
            $orphanJoin = "LEFT JOIN (
                SELECT dtr.local_data_id, COUNT(DISTINCT gti.task_item_id) AS graph_items
                FROM data_template_rrd AS dtr
                LEFT JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id
                INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id
                LEFT JOIN host AS h ON h.id = gl.host_id
                WHERE dtr.local_data_id > 0 $sqlWhere2
                GROUP BY local_data_id
            ) AS dtr ON dl.id = dtr.local_data_id";
        }

        $orderColumn = match ($sortCol) {
            'local_data_id' => 'dtd.local_data_id',
            'active' => 'dtd.active',
            'data_template_name' => 'dt.name',
            default => 'dtd.name_cache',
        };
        $offset = ($page - 1) * $rows;
        $limit = $rows + 1;
        $fetched = db_fetch_assoc("SELECT dtd.local_data_id, dtd.name_cache, dtd.active, dtd.rrd_step,
            dt.name AS data_template_name, dl.host_id, dtd.data_source_profile_id
            FROM data_local AS dl
            INNER JOIN data_template_data AS dtd ON dl.id = dtd.local_data_id
            LEFT JOIN data_template AS dt ON dt.id = dl.data_template_id
            LEFT JOIN host AS h ON h.id = dl.host_id
            $orphanJoin
            $sqlWhere1
            ORDER BY $orderColumn $sortDir, dtd.local_data_id ASC
            LIMIT $offset, $limit");

        $hasNext = count($fetched) > $rows;
        $slice = array_slice($fetched, 0, $rows);
        $records = [];
        foreach ($slice as $row) {
            $dsId = (int) $row['local_data_id'];
            $graphsRow = db_fetch_row_prepared(
                'SELECT GROUP_CONCAT(DISTINCT gl.id) AS graphs, COUNT(DISTINCT gl.id) AS total
                FROM data_local AS dl
                INNER JOIN data_template_rrd AS dtr ON dl.id = dtr.local_data_id
                INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
                INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id
                LEFT JOIN aggregate_graphs AS ag ON ag.local_graph_id = gl.id
                WHERE dl.id = ? AND ag.local_graph_id IS NULL',
                [$dsId],
            );
            $aggRow = db_fetch_row_prepared(
                'SELECT GROUP_CONCAT(DISTINCT gl.id) AS graphs, COUNT(DISTINCT gl.id) AS total
                FROM data_local AS dl
                INNER JOIN data_template_rrd AS dtr ON dl.id = dtr.local_data_id
                INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
                INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id
                INNER JOIN aggregate_graphs AS ag ON ag.local_graph_id = gl.id
                WHERE dl.id = ?',
                [$dsId],
            );
            $name = (string) ($row['name_cache'] ?? '');
            $records[] = [
                'id' => $dsId,
                'name' => $name !== '' ? $name : __('Damaged Data Source Name'),
                'graphs' => (int) ($graphsRow['total'] ?? 0),
                'aggregates' => (int) ($aggRow['total'] ?? 0),
                'graph_ids' => (string) ($graphsRow['graphs'] ?? ''),
                'aggregate_ids' => (string) ($aggRow['graphs'] ?? ''),
                'poller_interval' => dataSourceWorkerIntervalText((int) ($row['rrd_step'] ?? 0), (int) ($row['data_source_profile_id'] ?? 0)),
                'deletable' => (bool) api_data_source_deletable($dsId),
                'active' => ($row['active'] ?? '') === 'on',
                'template_name' => (string) ($row['data_template_name'] ?? ''),
            ];
        }

        $sites = [];
        foreach (db_fetch_assoc('SELECT id, name FROM sites ORDER BY name') as $s) {
            $sites[] = ['id' => (int) $s['id'], 'name' => (string) $s['name']];
        }
        $devices = [];
        $siteClause = $siteId > 0 ? ' AND site_id = ' . $siteId : ($siteId === 0 ? ' AND (site_id = 0 OR site_id IS NULL)' : '');
        foreach (db_fetch_assoc("SELECT id, CONCAT_WS('', description, ' (', hostname, ')') AS name FROM host WHERE id IN ($allowedDevicesSql)$siteClause ORDER BY description, hostname") as $d) {
            $devices[] = ['id' => (int) $d['id'], 'name' => (string) $d['name']];
        }
        $templates = [];
        foreach (db_fetch_assoc("SELECT DISTINCT dt.id, dt.name FROM data_template AS dt INNER JOIN data_template_data AS dtd ON dt.id = dtd.data_template_id INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id WHERE dtd.local_data_id > 0 AND (dl.host_id = 0 OR dl.host_id IS NULL OR dl.host_id IN ($allowedDevicesSql)) ORDER BY dt.name") as $t) {
            $templates[] = ['id' => (int) $t['id'], 'name' => (string) $t['name']];
        }
        $profiles = [];
        foreach (db_fetch_assoc('SELECT id, name FROM data_source_profiles ORDER BY name') as $p) {
            $profiles[] = ['id' => (int) $p['id'], 'name' => (string) $p['name']];
        }

        $db->commit();
        $status = 'ok';
        $result = [
            'header' => $header,
            'can_create' => (int) read_config_option('grds_creation_method') === 1,
            'records' => $records,
            'has_next' => $hasNext,
            'sites' => $sites,
            'devices' => $devices,
            'templates' => $templates,
            'profiles' => $profiles,
        ];
    } elseif ($command['action'] === 'find') {
        $requestedHostId = (int) ($payload['host_id'] ?? 0);
        $viewRrd = (int) ($payload['view_rrd'] ?? 0);
        $untemplated = (bool) ($payload['untemplated'] ?? false);
        $debug = (bool) ($payload['debug'] ?? false);
        $info = (bool) ($payload['info'] ?? false);

        $devices = dataSourceWorkerAllowedDevices($db);
        $dataInputs = [0 => __('None')];
        foreach (db_fetch_assoc('SELECT id, name FROM data_input ORDER BY name') as $di) {
            $dataInputs[(int) $di['id']] = (string) $di['name'];
        }
        $profiles = [];
        foreach (db_fetch_assoc('SELECT id, name FROM data_source_profiles ORDER BY name') as $p) {
            $profiles[(int) $p['id']] = (string) $p['name'];
        }
        $types = [];
        foreach ($data_source_types ?? [1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE'] as $tk => $tv) {
            $types[(int) $tk] = (string) $tv;
        }

        if ($id === 0) {
            if (!data_source_device_id_is_allowed($requestedHostId)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $templates = [0 => __('None')];
            foreach (db_fetch_assoc('SELECT id, name FROM data_template ORDER BY name') as $t) {
                $templates[(int) $t['id']] = (string) $t['name'];
            }
            $defaultProfile = $profiles !== [] ? (int) array_key_first($profiles) : 1;
            $editableSource = $untemplated ? [
                'name' => true,
                'data_source_path' => true,
                'data_input_id' => true,
                'data_source_profile_id' => true,
                'rrd_step' => true,
                'active' => true,
            ] : [];
            $sourceValues = $untemplated ? [
                'name' => '',
                'data_source_path' => '',
                'data_input_id' => '0',
                'data_source_profile_id' => (string) $defaultProfile,
                'rrd_step' => '300',
                'active' => 'on',
            ] : [];
            $rrdItems = $untemplated ? [[
                'id' => 0,
                'name' => 'ds',
                'editable' => [
                    'data_source_name' => true,
                    'rrd_minimum' => true,
                    'rrd_maximum' => true,
                    'data_source_type_id' => true,
                    'rrd_heartbeat' => true,
                ],
                'values' => [
                    'data_source_name' => 'ds',
                    'rrd_minimum' => '0',
                    'rrd_maximum' => '100',
                    'data_source_type_id' => '1',
                    'rrd_heartbeat' => '600',
                ],
            ]] : [];

            $db->commit();
            $status = 'ok';
            $result = [
                'id' => 0,
                'title' => '',
                'data_template_id' => 0,
                'data_template_name' => '',
                'host_id' => $requestedHostId,
                'host_label' => $devices[$requestedHostId] ?? __('None'),
                'active' => true,
                'untemplated' => $untemplated,
                'view_rrd' => 0,
                'templates' => $templates,
                'devices' => $devices,
                'data_inputs' => $dataInputs,
                'profiles' => $profiles,
                'data_source_types' => $types,
                'output_fields' => [0 => __('Not Selected')],
                'editable_source_fields' => $editableSource,
                'source_values' => $sourceValues,
                'rrd_items' => $rrdItems,
                'custom_fields' => [],
                'related_graphs' => [],
                'debug_output' => null,
                'info_output' => null,
                'revision' => '',
            ];
        } else {
            $local = dataSourceWorkerLocalRow($db, $id, false);
            if ($local === null) {
                throw new DataSourceNotFound('Data Source not found.');
            }
            $hostId = (int) ($local['host_id'] ?? 0);
            if (!data_source_device_id_is_allowed($hostId)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $dataRow = dataSourceWorkerDataRow($db, $id, false);
            if ($dataRow === []) {
                throw new DataSourceNotFound('Data Source not found.');
            }
            $templateId = (int) ($local['data_template_id'] ?? 0);
            $templateRow = $templateId > 0 ? db_fetch_row_prepared('SELECT id, name FROM data_template WHERE id = ?', [$templateId]) : [];
            $templateDataRow = $templateId > 0 ? db_fetch_row_prepared('SELECT * FROM data_template_data WHERE data_template_id = ? AND local_data_id = 0', [$templateId]) : [];

            $templates = [];
            if ($templateId > 0) {
                $dsNames = db_fetch_cell_prepared('SELECT GROUP_CONCAT(DISTINCT data_source_name ORDER BY data_source_name) FROM data_template_rrd WHERE data_template_id = ? GROUP BY data_template_id', [$templateId]);
                $compat = $dsNames !== false && $dsNames !== ''
                    ? db_fetch_assoc_prepared('SELECT data_template_id, GROUP_CONCAT(DISTINCT data_source_name ORDER BY data_source_name) AS ds_names FROM data_template_rrd WHERE local_data_id = 0 GROUP BY data_template_id HAVING ds_names = ?', [$dsNames])
                    : [];
                if ($compat !== []) {
                    $dtIds = implode(',', array_map(static fn(array $r): int => (int) $r['data_template_id'], $compat));
                    foreach (db_fetch_assoc("SELECT id, name FROM data_template WHERE id IN ($dtIds) ORDER BY name") as $t) {
                        $templates[(int) $t['id']] = (string) $t['name'];
                    }
                }
            }
            if ($templates === []) {
                if ($templateId === 0) {
                    $templates[0] = __('None');
                }
                foreach (db_fetch_assoc('SELECT id, name FROM data_template ORDER BY name') as $t) {
                    $templates[(int) $t['id']] = (string) $t['name'];
                }
            }

            $rrdRows = dataSourceWorkerRrdRows($db, $id, false);
            if ($viewRrd === 0 && $rrdRows !== []) {
                $viewRrd = (int) $rrdRows[0]['id'];
            } elseif ($viewRrd > 0) {
                $foundView = false;
                foreach ($rrdRows as $rr) {
                    if ((int) $rr['id'] === $viewRrd) {
                        $foundView = true;
                        break;
                    }
                }
                if (!$foundView) {
                    throw new DataSourceNotFound('Data Source item not found.');
                }
            }

            $dataInputId = (int) ($dataRow['data_input_id'] ?? 0);
            $dataInputType = $dataInputId > 0 ? (int) db_fetch_cell_prepared('SELECT type_id FROM data_input WHERE id = ?', [$dataInputId]) : 0;
            $hasOutputFields = $dataInputId > 0 && $dataInputType === 1;
            $outputFields = [0 => __('Not Selected')];
            if ($hasOutputFields) {
                foreach (db_fetch_assoc_prepared("SELECT id, CONCAT(data_name, ' - ', name) AS label FROM data_input_fields WHERE data_input_id = ? AND input_output = 'out' AND update_rra = 'on' ORDER BY data_name, name", [$dataInputId]) as $of) {
                    $outputFields[(int) $of['id']] = (string) $of['label'];
                }
            }

            $editableSource = [];
            foreach (['name', 'data_source_path', 'data_input_id', 'data_source_profile_id', 'rrd_step', 'active'] as $sf) {
                $editableSource[$sf] = $templateId === 0 || $sf === 'data_source_path' || ($templateDataRow['t_' . $sf] ?? '') === 'on';
            }
            $sourceValues = [
                'name' => (string) ($dataRow['name'] ?? ''),
                'data_source_path' => (string) ($dataRow['data_source_path'] ?? ''),
                'data_input_id' => (string) ($dataRow['data_input_id'] ?? '0'),
                'data_source_profile_id' => (string) ($dataRow['data_source_profile_id'] ?? '1'),
                'rrd_step' => (string) ($dataRow['rrd_step'] ?? '300'),
                'active' => (string) ($dataRow['active'] ?? ''),
            ];

            $rrdItems = [];
            foreach ($rrdRows as $rr) {
                $tmplRrdId = (int) ($rr['local_data_template_rrd_id'] ?? 0);
                $tmplRrd = $tmplRrdId > 0 ? db_fetch_row_prepared('SELECT * FROM data_template_rrd WHERE id = ?', [$tmplRrdId]) : [];
                $ed = [];
                foreach (['data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id', 'rrd_heartbeat', 'data_input_field_id'] as $rf) {
                    if ($rf === 'data_input_field_id' && !$hasOutputFields) {
                        $ed[$rf] = false;
                    } else {
                        $ed[$rf] = $templateId === 0 || ($tmplRrd['t_' . $rf] ?? '') === 'on';
                    }
                }
                $rrdItems[] = [
                    'id' => (int) $rr['id'],
                    'name' => (string) ($rr['data_source_name'] ?? 'ds'),
                    'editable' => $ed,
                    'values' => [
                        'data_source_name' => (string) ($rr['data_source_name'] ?? 'ds'),
                        'rrd_minimum' => (string) ($rr['rrd_minimum'] ?? '0'),
                        'rrd_maximum' => (string) ($rr['rrd_maximum'] ?? '100'),
                        'data_source_type_id' => (string) ($rr['data_source_type_id'] ?? '1'),
                        'rrd_heartbeat' => (string) ($rr['rrd_heartbeat'] ?? '600'),
                        'data_input_field_id' => (string) ($rr['data_input_field_id'] ?? '0'),
                    ],
                ];
            }

            $customFields = [];
            if ($dataInputId > 0) {
                $storedCustom = dataSourceWorkerCustomValues($db, (int) $dataRow['id'], false);
                $templateDataId = (int) ($templateDataRow['id'] ?? 0);
                $hostHostname = $hostId > 0 ? (string) db_fetch_cell_prepared('SELECT hostname FROM host WHERE id = ?', [$hostId]) : '';
                foreach (db_fetch_assoc_prepared("SELECT id, name, data_name, type_code, allow_nulls FROM data_input_fields WHERE data_input_id = ? AND input_output = 'in' ORDER BY name, id", [$dataInputId]) as $cf) {
                    $cfId = (int) $cf['id'];
                    $hostDerived = $hostId > 0 && ($cf['type_code'] ?? '') !== '' && preg_match('/^' . VALID_HOST_FIELDS . '$/i', (string) $cf['type_code']) === 1;
                    $canTemplate = $templateId === 0
                        ? 'on'
                        : (string) db_fetch_cell_prepared('SELECT t_value FROM data_input_data WHERE data_template_data_id = ? AND data_input_field_id = ?', [$templateDataId, $cfId]);
                    $secret = dataSourceWorkerIsSecret($cf);
                    $storedVal = $storedCustom[$cfId] ?? '';
                    $customFields[] = [
                        'id' => $cfId,
                        'name' => (string) $cf['name'],
                        'editable' => !$hostDerived && $canTemplate === 'on',
                        'host_derived' => $hostDerived,
                        'host_label' => $hostHostname,
                        'secret' => $secret,
                        'has_stored_value' => $storedVal !== '',
                        'allow_nulls' => ($cf['allow_nulls'] ?? '') === 'on',
                        'value' => $secret ? '' : $storedVal,
                    ];
                }
            }

            $relatedGraphs = [];
            foreach (db_fetch_assoc_prepared('SELECT DISTINCT gti.local_graph_id, gtg.title_cache FROM graph_templates_item AS gti INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gti.local_graph_id WHERE dtr.local_data_id = ? AND gti.local_graph_id > 0 ORDER BY gtg.title_cache', [$id]) as $rg) {
                $gid = (int) $rg['local_graph_id'];
                if (is_graph_allowed($gid)) {
                    $relatedGraphs[] = ['id' => $gid, 'title' => (string) ($rg['title_cache'] ?? '')];
                }
            }

            $debugOutput = null;
            if ($debug) {
                $createdCmd = rrdtool_function_create($id, true);
                $debugOutput = is_string($createdCmd) ? $createdCmd : '';
            }
            $infoOutput = null;
            if ($info) {
                $rrdInfo = rrdtool_function_info($id);
                if (is_array($rrdInfo) && !empty($rrdInfo['rra'])) {
                    ob_start();
                    $diff = rrdtool_cacti_compare($id, $rrdInfo);
                    rrdtool_info2html($rrdInfo, $diff);
                    if (!empty($diff) && is_string($rrdInfo['filename'] ?? null)) {
                        rrdtool_tune($rrdInfo['filename'], $diff, true);
                    }
                    $infoOutput = strip_tags((string) ob_get_clean());
                } else {
                    $infoOutput = '';
                }
            }

            $revision = dataSourceWorkerRevision($db, $id, false);
            $db->commit();
            $status = 'ok';
            $result = [
                'id' => $id,
                'title' => (string) get_data_source_title($id),
                'data_template_id' => $templateId,
                'data_template_name' => (string) ($templateRow['name'] ?? ''),
                'host_id' => $hostId,
                'host_label' => $devices[$hostId] ?? __('None'),
                'active' => ($dataRow['active'] ?? '') === 'on',
                'untemplated' => $templateId === 0,
                'view_rrd' => $viewRrd,
                'templates' => $templates,
                'devices' => $devices,
                'data_inputs' => $dataInputs,
                'profiles' => $profiles,
                'data_source_types' => $types,
                'output_fields' => $outputFields,
                'editable_source_fields' => $editableSource,
                'source_values' => $sourceValues,
                'rrd_items' => $rrdItems,
                'custom_fields' => $customFields,
                'related_graphs' => $relatedGraphs,
                'debug_output' => $debugOutput,
                'info_output' => $infoOutput,
                'revision' => $revision,
            ];
        }
    } elseif ($command['action'] === 'save') {
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : null;
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        if ($settings === null) {
            throw new DataSourceRejected('Invalid Data Source request.');
        }

        $targetTemplateId = (int) ($settings['data_template_id'] ?? 0);
        $targetHostId = (int) ($settings['host_id'] ?? 0);
        $untemplated = (bool) ($settings['untemplated'] ?? false);
        $sourceFields = is_array($settings['source_fields'] ?? null) ? $settings['source_fields'] : [];
        $rrdFields = is_array($settings['rrd_fields'] ?? null) ? $settings['rrd_fields'] : [];
        $customValues = is_array($settings['custom_values'] ?? null) ? $settings['custom_values'] : [];

        if (!data_source_device_id_is_allowed($targetHostId)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if ($targetTemplateId > 0) {
            $tmplExists = db_fetch_cell_prepared('SELECT id FROM data_template WHERE id = ?', [$targetTemplateId]);
            if ($tmplExists === false || $tmplExists === null) {
                throw new DataSourceRejected('Select a valid Data Template.', 'data_template_id');
            }
        }

        if ($id === 0) {
            if ($targetTemplateId > 0) {
                $newId = (int) sql_save([
                    'id' => 0,
                    'host_id' => $targetHostId,
                    'data_template_id' => $targetTemplateId,
                ], 'data_local');
                change_data_template($newId, $targetTemplateId);
                update_data_source_title_cache($newId);
                if ($targetHostId > 0) {
                    push_out_host($targetHostId, $newId);
                }
                set_config_option('time_last_change_data_source', (string) time());
                update_poller_cache($newId, true);
                $db->commit();
                $status = 'ok';
                $result = ['id' => $newId, 'changed' => true, 'untemplated_step' => false, 'host_id' => $targetHostId];
            } elseif (!$untemplated) {
                $db->commit();
                $status = 'ok';
                $result = ['id' => 0, 'changed' => false, 'untemplated_step' => true, 'host_id' => $targetHostId];
            } else {
                $name = trim((string) ($sourceFields['name'] ?? ''));
                if ($name === '') {
                    throw new DataSourceRejected('Enter a Data Source name.', 'ds_name');
                }
                $dsPath = (string) ($sourceFields['data_source_path'] ?? '');
                if (!data_source_path_is_allowed($dsPath)) {
                    throw new DataSourceRejected('Enter an allowed Data Source RRD path.', 'ds_data_source_path');
                }
                $stepRaw = (string) ($sourceFields['rrd_step'] ?? '300');
                if (preg_match('/\A[1-9][0-9]{0,6}\z/', $stepRaw) !== 1) {
                    throw new DataSourceRejected('Enter a positive integer step.', 'ds_rrd_step');
                }
                $profileId = (int) ($sourceFields['data_source_profile_id'] ?? 0);
                if ($profileId < 1 || db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profileId]) === false) {
                    throw new DataSourceRejected('Select a valid Data Source Profile.', 'ds_data_source_profile_id');
                }
                $rrd0 = is_array($rrdFields[0] ?? null) ? $rrdFields[0] : (is_array($rrdFields['0'] ?? null) ? $rrdFields['0'] : []);
                $dsName = (string) ($rrd0['data_source_name'] ?? 'ds');
                if (preg_match('/\A[a-zA-Z0-9_-]{1,19}\z/', $dsName) !== 1) {
                    throw new DataSourceRejected('Enter a valid internal Data Source name (1-19 characters).', 'rrd_0_data_source_name');
                }
                $minVal = (string) ($rrd0['rrd_minimum'] ?? '0');
                $maxVal = (string) ($rrd0['rrd_maximum'] ?? '100');
                if (preg_match('/' . data_source_limit_pattern() . '/', $minVal) !== 1) {
                    throw new DataSourceRejected('Enter a valid minimum value.', 'rrd_0_rrd_minimum');
                }
                if (preg_match('/' . data_source_limit_pattern(['ifSpeed', 'ifHighSpeed']) . '/', $maxVal) !== 1) {
                    throw new DataSourceRejected('Enter a valid maximum value.', 'rrd_0_rrd_maximum');
                }
                if ($minVal !== 'U' && $maxVal !== 'U' && is_numeric($minVal) && is_numeric($maxVal) && (float) $minVal >= (float) $maxVal) {
                    throw new DataSourceRejected('The maximum value must be greater than the minimum value.', 'rrd_0_rrd_maximum');
                }
                $hbRaw = (string) ($rrd0['rrd_heartbeat'] ?? '600');
                if (preg_match('/\A[1-9][0-9]{0,7}\z/', $hbRaw) !== 1) {
                    throw new DataSourceRejected('Enter a positive integer heartbeat.', 'rrd_0_rrd_heartbeat');
                }

                $newId = (int) sql_save([
                    'id' => 0,
                    'host_id' => $targetHostId,
                    'data_template_id' => 0,
                ], 'data_local');
                sql_save([
                    'id' => 0,
                    'local_data_template_data_id' => 0,
                    'local_data_id' => $newId,
                    'data_template_id' => 0,
                    'data_input_id' => (int) ($sourceFields['data_input_id'] ?? 0),
                    'name' => $name,
                    'data_source_path' => $dsPath,
                    'active' => ($sourceFields['active'] ?? '') === 'on' ? 'on' : '',
                    'data_source_profile_id' => $profileId,
                    'rrd_step' => (int) $stepRaw,
                ], 'data_template_data');
                sql_save([
                    'id' => 0,
                    'local_data_template_rrd_id' => 0,
                    'local_data_id' => $newId,
                    'data_template_id' => 0,
                    'data_source_name' => $dsName,
                    'rrd_minimum' => $minVal,
                    'rrd_maximum' => $maxVal,
                    'rrd_heartbeat' => (int) $hbRaw,
                    'data_source_type_id' => (int) ($rrd0['data_source_type_id'] ?? 1),
                    'data_input_field_id' => 0,
                ], 'data_template_rrd');

                if ($dsPath === '') {
                    generate_data_source_path($newId);
                }
                update_data_source_title_cache($newId);
                set_config_option('time_last_change_data_source', (string) time());
                update_poller_cache($newId, true);
                $db->commit();
                $status = 'ok';
                $result = ['id' => $newId, 'changed' => true, 'untemplated_step' => false, 'host_id' => $targetHostId];
            }
        } else {
            $local = dataSourceWorkerLocalRow($db, $id, true);
            if ($local === null) {
                throw new DataSourceNotFound('Data Source not found.');
            }
            $prevHostId = (int) ($local['host_id'] ?? 0);
            $prevTemplateId = (int) ($local['data_template_id'] ?? 0);
            if (!data_source_device_id_is_allowed($prevHostId)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $beforeRev = dataSourceWorkerRevision($db, $id, true);
            if (!hash_equals($beforeRev, $expectedRevision)) {
                throw new DataSourceConflict('Data Source changed.');
            }
            $dataRow = dataSourceWorkerDataRow($db, $id, true);
            if ($dataRow === []) {
                throw new DataSourceNotFound('Data Source not found.');
            }

            $saveData = [
                'id' => (int) $dataRow['id'],
                'local_data_template_data_id' => (int) ($dataRow['local_data_template_data_id'] ?? 0),
                'local_data_id' => $id,
                'data_template_id' => $targetTemplateId,
                'data_input_id' => array_key_exists('data_input_id', $sourceFields) ? (int) $sourceFields['data_input_id'] : (int) ($dataRow['data_input_id'] ?? 0),
                'name' => array_key_exists('name', $sourceFields) ? trim((string) $sourceFields['name']) : (string) ($dataRow['name'] ?? ''),
                'data_source_path' => array_key_exists('data_source_path', $sourceFields) ? (string) $sourceFields['data_source_path'] : (string) ($dataRow['data_source_path'] ?? ''),
                'active' => array_key_exists('active', $sourceFields) ? (($sourceFields['active'] === 'on') ? 'on' : '') : (string) ($dataRow['active'] ?? ''),
                'data_source_profile_id' => array_key_exists('data_source_profile_id', $sourceFields) ? (int) $sourceFields['data_source_profile_id'] : (int) ($dataRow['data_source_profile_id'] ?? 1),
                'rrd_step' => array_key_exists('rrd_step', $sourceFields) ? (string) $sourceFields['rrd_step'] : (string) ($dataRow['rrd_step'] ?? '300'),
            ];

            if ($saveData['name'] === '') {
                throw new DataSourceRejected('Enter a Data Source name.', 'ds_name');
            }
            if (!data_source_path_is_allowed($saveData['data_source_path'])) {
                throw new DataSourceRejected('Enter an allowed Data Source RRD path.', 'ds_data_source_path');
            }
            if (preg_match('/\A[1-9][0-9]{0,6}\z/', (string) $saveData['rrd_step']) !== 1) {
                throw new DataSourceRejected('Enter a positive integer step.', 'ds_rrd_step');
            }
            $saveData['rrd_step'] = (int) $saveData['rrd_step'];

            $existingRrds = [];
            foreach (dataSourceWorkerRrdRows($db, $id, true) as $rr) {
                $existingRrds[(int) $rr['id']] = $rr;
            }

            $rrdSaves = [];
            foreach ($rrdFields as $rrdKey => $submittedRrd) {
                $rrdId = (int) $rrdKey;
                if (!isset($existingRrds[$rrdId]) || !is_array($submittedRrd)) {
                    throw new DataSourceRejected('Invalid Data Source item.');
                }
                $curr = $existingRrds[$rrdId];
                $prefix = 'rrd_' . $rrdId . '_';
                $dsName = array_key_exists('data_source_name', $submittedRrd) ? (string) $submittedRrd['data_source_name'] : (string) $curr['data_source_name'];
                $minVal = array_key_exists('rrd_minimum', $submittedRrd) ? (string) $submittedRrd['rrd_minimum'] : (string) $curr['rrd_minimum'];
                $maxVal = array_key_exists('rrd_maximum', $submittedRrd) ? (string) $submittedRrd['rrd_maximum'] : (string) $curr['rrd_maximum'];
                $hbRaw = array_key_exists('rrd_heartbeat', $submittedRrd) ? (string) $submittedRrd['rrd_heartbeat'] : (string) $curr['rrd_heartbeat'];
                $typeId = array_key_exists('data_source_type_id', $submittedRrd) ? (int) $submittedRrd['data_source_type_id'] : (int) $curr['data_source_type_id'];
                $outFieldId = array_key_exists('data_input_field_id', $submittedRrd) ? (int) $submittedRrd['data_input_field_id'] : (int) ($curr['data_input_field_id'] ?? 0);

                if (preg_match('/\A[a-zA-Z0-9_-]{1,19}\z/', $dsName) !== 1) {
                    throw new DataSourceRejected('Enter a valid internal Data Source name (1-19 characters).', $prefix . 'data_source_name');
                }
                if (preg_match('/' . data_source_limit_pattern() . '/', $minVal) !== 1) {
                    throw new DataSourceRejected('Enter a valid minimum value.', $prefix . 'rrd_minimum');
                }
                if (preg_match('/' . data_source_limit_pattern(['ifSpeed', 'ifHighSpeed']) . '/', $maxVal) !== 1) {
                    throw new DataSourceRejected('Enter a valid maximum value.', $prefix . 'rrd_maximum');
                }
                if ($minVal !== 'U' && $maxVal !== 'U' && is_numeric($minVal) && is_numeric($maxVal) && (float) $minVal >= (float) $maxVal) {
                    throw new DataSourceRejected('The maximum value must be greater than the minimum value.', $prefix . 'rrd_maximum');
                }
                if (preg_match('/\A[1-9][0-9]{0,7}\z/', $hbRaw) !== 1) {
                    throw new DataSourceRejected('Enter a positive integer heartbeat.', $prefix . 'rrd_heartbeat');
                }

                $rrdSaves[] = [
                    'id' => $rrdId,
                    'local_data_id' => $id,
                    'local_data_template_rrd_id' => (int) ($curr['local_data_template_rrd_id'] ?? 0),
                    'data_template_id' => $targetTemplateId,
                    'data_source_name' => $dsName,
                    'rrd_minimum' => $minVal,
                    'rrd_maximum' => $maxVal,
                    'rrd_heartbeat' => (int) $hbRaw,
                    'data_source_type_id' => $typeId,
                    'data_input_field_id' => $outFieldId,
                ];
            }

            $customSaves = [];
            if ($customValues !== []) {
                $inputDefs = [];
                foreach (db_fetch_assoc_prepared("SELECT dif.id, dif.regexp_match, dif.allow_nulls FROM data_template_data AS dtd INNER JOIN data_input_fields AS dif ON dif.data_input_id = dtd.data_input_id WHERE dtd.id = ? AND dif.input_output = 'in'", [(int) $dataRow['id']]) as $idf) {
                    $inputDefs[(int) $idf['id']] = $idf;
                }
                foreach ($customValues as $cfKey => $entry) {
                    $cfId = (int) $cfKey;
                    if (!isset($inputDefs[$cfId]) || !is_array($entry)) {
                        continue;
                    }
                    if (!($entry['submitted'] ?? false)) {
                        continue;
                    }
                    $val = (string) ($entry['value'] ?? '');
                    $def = $inputDefs[$cfId];
                    $allowNulls = ($def['allow_nulls'] ?? '') === 'on';
                    if (!$allowNulls && $val === '') {
                        throw new DataSourceRejected('This custom input field cannot be empty.', 'custom_' . $cfId);
                    }
                    $regexp = (string) ($def['regexp_match'] ?? '');
                    if ($regexp !== '' && $val !== '' && @preg_match('/' . str_replace('/', '\/', $regexp) . '/', $val) !== 1) {
                        throw new DataSourceRejected('Custom input value does not match the required pattern.', 'custom_' . $cfId);
                    }
                    $customSaves[$cfId] = $val;
                }
            }

            sql_save([
                'id' => $id,
                'data_template_id' => $targetTemplateId,
                'host_id' => $targetHostId,
            ], 'data_local');
            sql_save($saveData, 'data_template_data');
            foreach ($rrdSaves as $rs) {
                sql_save($rs, 'data_template_rrd');
            }
            foreach ($customSaves as $cfId => $val) {
                db_execute_prepared(
                    "REPLACE INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (?, ?, '', ?)",
                    [$cfId, (int) $dataRow['id'], $val],
                );
            }

            if ($targetTemplateId !== $prevTemplateId) {
                change_data_template($id, $targetTemplateId);
            } elseif ($targetTemplateId > 0) {
                update_data_source_data_query_cache($id);
            }
            if ($targetHostId !== $prevHostId) {
                push_out_host($targetHostId, $id);
            }
            if ($saveData['data_source_path'] === '') {
                generate_data_source_path($id);
            }
            update_data_source_title_cache($id);
            update_poller_cache($id, true);

            $afterRev = dataSourceWorkerRevision($db, $id, true);
            $db->commit();
            $status = 'ok';
            $result = ['id' => $id, 'changed' => !hash_equals($beforeRev, $afterRev), 'untemplated_step' => false, 'host_id' => $targetHostId];
        }
    } elseif ($command['action'] === 'rrd_add') {
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        $local = dataSourceWorkerLocalRow($db, $id, true);
        if ($local === null) {
            throw new DataSourceNotFound('Data Source not found.');
        }
        if (!data_source_device_id_is_allowed((int) ($local['host_id'] ?? 0))) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if ((int) ($local['data_template_id'] ?? 0) !== 0) {
            throw new DataSourceRejected('Templated Data Sources inherit items from their Data Template.');
        }
        if (!hash_equals(dataSourceWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new DataSourceConflict('Data Source changed.');
        }
        db_execute_prepared(
            "INSERT INTO data_template_rrd (local_data_id, rrd_maximum, rrd_minimum, rrd_heartbeat, data_source_type_id, data_source_name) VALUES (?, 100, 0, 600, 1, 'ds')",
            [$id],
        );
        $rrdId = (int) $db->lastInsertId();
        $db->commit();
        $status = 'ok';
        $result = ['rrd_id' => $rrdId];
    } elseif ($command['action'] === 'rrd_remove') {
        $rrdId = (int) ($payload['rrd_id'] ?? 0);
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        $local = dataSourceWorkerLocalRow($db, $id, true);
        if ($local === null) {
            throw new DataSourceNotFound('Data Source not found.');
        }
        if (!data_source_device_id_is_allowed((int) ($local['host_id'] ?? 0))) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if ((int) ($local['data_template_id'] ?? 0) !== 0) {
            throw new DataSourceRejected('Templated Data Sources inherit items from their Data Template.');
        }
        if (!hash_equals(dataSourceWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new DataSourceConflict('Data Source changed.');
        }
        $owner = db_fetch_cell_prepared('SELECT local_data_id FROM data_template_rrd WHERE id = ?', [$rrdId]);
        if ($owner === false || (int) $owner !== $id) {
            throw new DataSourceNotFound('Data Source item not found.');
        }
        $rrds = dataSourceWorkerRrdRows($db, $id, true);
        if (count($rrds) <= 1) {
            throw new DataSourceRejected('A Data Source must retain at least one Data Source item.');
        }
        db_execute_prepared('DELETE FROM data_template_rrd WHERE id = ?', [$rrdId]);
        db_execute_prepared('UPDATE graph_templates_item SET task_item_id = 0 WHERE task_item_id = ?', [$rrdId]);
        $db->commit();
        $status = 'ok';
        $result = ['removed' => $rrdId];
    } elseif ($command['action'] === 'toggle') {
        $enable = (bool) ($payload['enable'] ?? true);
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        $local = dataSourceWorkerLocalRow($db, $id, true);
        if ($local === null) {
            throw new DataSourceNotFound('Data Source not found.');
        }
        if (!data_source_device_id_is_allowed((int) ($local['host_id'] ?? 0))) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if (!hash_equals(dataSourceWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new DataSourceConflict('Data Source changed.');
        }
        if ($enable) {
            api_data_source_enable($id);
        } else {
            api_data_source_disable($id);
        }
        $db->commit();
        $status = 'ok';
        $result = ['active' => $enable];
    } elseif ($command['action'] === 'select') {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $ids = is_array($payload['ids'] ?? null) ? array_values(array_map('intval', $payload['ids'])) : [];
        if ($ids === [] || count($ids) > DataSourceEdit::MAX_BATCH) {
            throw new DataSourceRejected('Invalid Data Source selection.');
        }

        $dependentGraphs = [];
        $deleteModes = [];
        $defaultDeleteMode = 1;
        if ($operation === 'delete') {
            try {
                $scope1 = GraphDataRemovalScope::review('data', $ids, 1);
            } catch (GraphDataRemovalAccessDenied) {
                throw new DataInputWorkerDenied('Access denied.');
            } catch (GraphDataRemovalBatchTooLarge) {
                throw new DataSourceRejected('Select up to %count% rows at a time.', null, ['%count%' => DataSourceEdit::MAX_BATCH]);
            }
            $verifiedIds = $scope1->selectedIds();
            if (count($verifiedIds) !== count($ids)) {
                throw new DataSourceNotFound('One or more selected Data Sources no longer exist.');
            }
            $itemPreview = null;
            $graphPreview = null;
            try {
                $itemPreview = GraphDataRemovalScope::review('data', $ids, 2);
            } catch (GraphDataRemovalAccessDenied|GraphDataRemovalBatchTooLarge) {
            }
            try {
                $graphPreview = GraphDataRemovalScope::review('data', $ids, 3);
            } catch (GraphDataRemovalAccessDenied|GraphDataRemovalBatchTooLarge) {
            }
            if ($itemPreview !== null) {
                $inSql = implode(',', array_map('intval', $verifiedIds));
                foreach (db_fetch_assoc("SELECT gtg.local_graph_id, gtg.title_cache FROM data_template_rrd AS dtr INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gti.local_graph_id WHERE dtr.local_data_id IN ($inSql) AND gtg.local_graph_id > 0 GROUP BY gtg.local_graph_id ORDER BY gtg.title_cache") as $gr) {
                    $dependentGraphs[] = (string) ($gr['title_cache'] ?? '');
                }
            }
            if ($dependentGraphs !== []) {
                $deleteModes[1] = __('Leave dependent Graphs untouched.');
                $deleteModes[2] = __('Delete Graph Items referencing the selected Data Sources.');
                if ($graphPreview !== null) {
                    $deleteModes[3] = __('Delete all Graphs referencing the selected Data Sources.');
                    $defaultDeleteMode = 3;
                }
            }
        } else {
            try {
                $allowed = get_allowed_management_selection('data', $ids);
            } catch (Throwable) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            if (count($allowed) !== count($ids)) {
                $existingCount = (int) db_fetch_cell('SELECT COUNT(*) FROM data_local WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
                if ($existingCount < count($ids)) {
                    throw new DataSourceNotFound('One or more selected Data Sources no longer exist.');
                }
                throw new DataInputWorkerDenied('Access denied.');
            }
        }

        $items = [];
        foreach ($ids as $dsId) {
            $rev = dataSourceWorkerRevision($db, $dsId, false);
            $items[] = [
                'id' => $dsId,
                'name' => (string) get_data_source_title($dsId),
                'revision' => $rev,
            ];
        }

        $devices = $operation === 'change-device' ? dataSourceWorkerAllowedDevices($db) : [];

        $db->commit();
        $status = 'ok';
        $result = [
            'items' => $items,
            'devices' => $devices,
            'dependent_graphs' => $dependentGraphs,
            'delete_modes' => $deleteModes,
            'default_delete_mode' => $defaultDeleteMode,
        ];
    } elseif ($command['action'] === 'apply') {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $revisions = is_array($payload['revisions'] ?? null) ? $payload['revisions'] : [];
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        if ($revisions === [] || count($revisions) > DataSourceEdit::MAX_BATCH) {
            throw new DataSourceRejected('Invalid Data Source selection.');
        }

        $ids = array_map('intval', array_keys($revisions));
        foreach ($revisions as $rawId => $expectedRev) {
            $dsId = (int) $rawId;
            $local = dataSourceWorkerLocalRow($db, $dsId, true);
            if ($local === null) {
                throw new DataSourceNotFound('One or more selected Data Sources no longer exist.');
            }
            if (!data_source_device_id_is_allowed((int) ($local['host_id'] ?? 0))) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            if (!is_string($expectedRev) || !hash_equals(dataSourceWorkerRevision($db, $dsId, true), $expectedRev)) {
                throw new DataSourceConflict('One or more selected Data Sources changed.');
            }
        }

        if ($operation === 'delete') {
            $mode = (int) ($options['delete_type'] ?? 1);
            if (!in_array($mode, DataSourceEdit::DELETE_MODES, true)) {
                throw new DataSourceRejected('Invalid deletion mode.', 'delete_type');
            }
            // Commit the read snapshot transaction first because GraphDataRemovalScope manages its own atomic reference transaction.
            $db->commit();
            try {
                $scope = GraphDataRemovalScope::review('data', $ids, $mode);
                $scope->run(static function () use ($scope, $ids, $mode): void {
                    if ($mode === 2) {
                        $scope->deleteGraphItems();
                    } elseif ($mode === 3) {
                        $graphs = $scope->graphsFromSources();
                        api_graph_remove_multi($graphs, false, [$scope, 'verify'], $scope);
                    }
                    api_data_source_remove_multi($ids, true, [$scope, 'verify'], $scope);
                });
            } catch (GraphDataRemovalAccessDenied) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } else {
            if ($operation === 'change-device') {
                $newHostId = (int) ($options['host_id'] ?? 0);
                if (!data_source_device_id_is_allowed($newHostId)) {
                    throw new DataInputWorkerDenied('Access denied.');
                }
                api_data_source_change_host($ids, $newHostId);
            } elseif ($operation === 'enable') {
                foreach ($ids as $dsId) {
                    api_data_source_enable($dsId);
                }
            } elseif ($operation === 'disable') {
                foreach ($ids as $dsId) {
                    api_data_source_disable($dsId);
                }
            } elseif ($operation === 'reapply-names') {
                foreach ($ids as $dsId) {
                    api_reapply_suggested_data_source_data($dsId);
                    update_data_source_title_cache($dsId);
                }
            } else {
                throw new DataSourceRejected('Unsupported Data Source action.');
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        }
    }
} catch (DataInputWorkerDenied) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'denied';
} catch (DataSourceNotFound $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (DataSourceConflict $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'conflict';
    $result = ['message' => $error->getMessage()];
} catch (DataSourceRejected $error) {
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
echo DATA_SOURCE_MARKER . '=' . json_encode([
    'actor' => $envelope['actor'] ?? 0,
    'action' => $envelope['action'] ?? '',
    'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '',
    'status' => $status,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
