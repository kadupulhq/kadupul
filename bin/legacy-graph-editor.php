<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\GraphConflict;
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
    'api_aggregate', 'api_automation', 'api_data_source', 'api_device',
    'api_graph', 'graph_data_removal', 'api_tree', 'data_query', 'graphs',
    'graph_item_editor', 'graph_template_input', 'html_tree', 'poller',
    'reports', 'rrd', 'template', 'utility',
] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const GRAPH_EDITOR_MARKER = 'KADUPUL_GRAPH_EDITOR_RESULT';

/** @return ?array<string, string> */
function graphWorkerLocalRow(PDO $db, int $id, bool $lock): ?array
{
    $stmt = $db->prepare('SELECT id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index FROM graph_local WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    return array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
}

/** @return array<string, string> */
function graphWorkerGraphRow(PDO $db, int $localGraphId, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM graph_templates_graph WHERE local_graph_id = ? ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$localGraphId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return [];
    }

    return array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
}

/** @return list<array<string, string>> */
function graphWorkerItemRows(PDO $db, int $localGraphId, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM graph_templates_item WHERE local_graph_id = ? ORDER BY sequence, id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$localGraphId]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $row);
        }
    }

    return $rows;
}

function graphWorkerRevision(PDO $db, int $id, bool $lock): string
{
    $local = graphWorkerLocalRow($db, $id, $lock);
    if ($local === null) {
        throw new GraphNotFound('Graph not found.');
    }
    $graph = graphWorkerGraphRow($db, $id, $lock);
    $items = graphWorkerItemRows($db, $id, $lock);

    return GraphEdit::revision([
        'local' => $local,
        'graph' => $graph,
        'items' => $items,
    ]);
}

function graphWorkerDeviceIdAllowed(int $hostId): bool
{
    if ($hostId === 0) {
        return true;
    }
    if ($hostId < 0) {
        return false;
    }
    $found = db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$hostId]);

    return $found !== false && $found !== null && is_device_allowed($hostId);
}

/** @return array<int, string> */
function graphWorkerAllowedDevices(PDO $db, bool $includeAny = false): array
{
    $allowedSql = get_allowed_management_device_ids_sql();
    $devices = $includeAny ? [-1 => __('Any'), 0 => __('None')] : [0 => __('None')];
    $stmt = $db->query("SELECT id, CONCAT_WS('', description, ' (', hostname, ')') AS name FROM host WHERE id IN ($allowedSql) ORDER BY description, hostname");
    foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $devices[(int) $row['id']] = (string) $row['name'];
    }

    return $devices;
}

/** @return list<array{id: int, label: string}> */
function graphWorkerTaskItemChoices(PDO $db, int $hostFilter, int $dataTemplateFilter, int $currentTaskItemId): array
{
    $allowedDevicesSql = get_allowed_management_device_ids_sql();
    $where = ["dtr.local_data_id > 0", "(dl.host_id = 0 OR dl.host_id IS NULL OR dl.host_id IN ($allowedDevicesSql))"];
    $params = [];
    if ($hostFilter === 0) {
        $where[] = '(dl.host_id = 0 OR dl.host_id IS NULL)';
    } elseif ($hostFilter > 0) {
        if (!is_device_allowed($hostFilter)) {
            $where[] = '1 = 0';
        } else {
            $where[] = 'dl.host_id = ?';
            $params[] = $hostFilter;
        }
    }
    if ($dataTemplateFilter === 0) {
        $where[] = 'dtd.data_template_id = 0';
    } elseif ($dataTemplateFilter > 0) {
        $where[] = 'dtd.data_template_id = ?';
        $params[] = $dataTemplateFilter;
    }

    $options = [['id' => 0, 'label' => __('None')]];
    $seen = [0 => true];
    $sql = 'SELECT dtr.id, CONCAT_WS("", dtd.name_cache, " (", dtr.data_source_name, ")") AS label
        FROM data_template_rrd AS dtr
        INNER JOIN data_local AS dl ON dl.id = dtr.local_data_id
        INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY dtd.name_cache, dtr.data_source_name
        LIMIT 500';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rid = (int) $row['id'];
        $seen[$rid] = true;
        $options[] = ['id' => $rid, 'label' => (string) $row['label']];
    }

    if ($currentTaskItemId > 0 && !isset($seen[$currentTaskItemId])) {
        $curStmt = $db->prepare("SELECT dtr.id, dl.host_id, CONCAT_WS('', dtd.name_cache, ' (', dtr.data_source_name, ')') AS label
            FROM data_template_rrd AS dtr
            INNER JOIN data_local AS dl ON dl.id = dtr.local_data_id
            INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
            WHERE dtr.id = ?");
        $curStmt->execute([$currentTaskItemId]);
        $curRow = $curStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($curRow) && ((int) ($curRow['host_id'] ?? 0) === 0 || is_device_allowed((int) $curRow['host_id']))) {
            $options[] = ['id' => (int) $curRow['id'], 'label' => (string) $curRow['label']];
        }
    }

    return $options;
}

/** @return array<int, string> */
function graphWorkerTreeBranches(PDO $db, int $treeId): array
{
    $branches = [0 => __('[Root]')];
    $stmt = $db->prepare("SELECT id, parent, title FROM graph_tree_items WHERE graph_tree_id = ? AND local_graph_id = 0 AND host_id = 0 AND site_id = 0 AND COALESCE(title, '') != '' ORDER BY position, id");
    $stmt->execute([$treeId]);
    $byParent = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $parent = (int) ($row['parent'] ?? 0);
        $byParent[$parent][] = ['id' => (int) $row['id'], 'title' => (string) ($row['title'] ?? '')];
    }
    $visited = [0 => true];
    $walk = static function (int $parentId, string $prefix) use (&$walk, &$branches, &$visited, $byParent): void {
        foreach ($byParent[$parentId] ?? [] as $node) {
            if (isset($visited[$node['id']])) {
                continue;
            }
            $visited[$node['id']] = true;
            $label = $prefix === '' ? $node['title'] : $prefix . ' / ' . $node['title'];
            $branches[$node['id']] = $label !== '' ? $label : sprintf('#%d', $node['id']);
            $walk($node['id'], $label);
        }
    };
    $walk(0, '');

    return $branches;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    $actions = ['list', 'find', 'save', 'find_item', 'save_item', 'move_item', 'remove_item', 'item_data_sources', 'select', 'apply'];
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

    if ($command['action'] === 'list') {
        $siteId = (int) ($payload['site_id'] ?? -1);
        $hostId = (int) ($payload['host_id'] ?? -1);
        $templateRaw = is_string($payload['template_id'] ?? null) ? $payload['template_id'] : '-1';
        $source = (int) ($payload['source'] ?? -1);
        $orphans = (bool) ($payload['orphans'] ?? false);
        $rfilter = is_string($payload['rfilter'] ?? null) ? $payload['rfilter'] : '';
        $localIds = is_string($payload['local_graph_ids'] ?? null) ? $payload['local_graph_ids'] : '';
        $rows = max(1, min(100, (int) ($payload['rows'] ?? 25)));
        $page = max(1, (int) ($payload['page'] ?? 1));
        $sortCol = in_array($payload['sort_column'] ?? '', ['title_cache', 'local_graph_id', 'graph_source', 'source_name', 'height'], true)
            ? (string) $payload['sort_column']
            : 'title_cache';
        $sortDir = ($payload['sort_direction'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

        set_request_var('rfilter', $rfilter);
        $allowedDevicesSql = get_allowed_management_device_ids_sql();
        $allowedGraphsSql = get_allowed_management_graph_ids_sql();

        $sqlWhere = "WHERE gl.id IN ($allowedGraphsSql) AND ag.local_graph_id IS NULL";
        $sqlWhere2 = " AND gl.id IN ($allowedGraphsSql)";

        $rfilterSql = graphs_list_rfilter_where();
        if ($rfilterSql !== '') {
            $sqlWhere .= ' AND ' . $rfilterSql;
            $sqlWhere2 .= ' AND (gl.id = ' . (int) $rfilter . ')';
        }

        if ($localIds !== '') {
            $cleanIds = [];
            foreach (explode(',', $localIds) as $part) {
                $parsedId = auth_resource_id($part);
                if ($parsedId !== null && $parsedId > 0) {
                    $cleanIds[] = $parsedId;
                }
            }
            $idCsv = $cleanIds !== [] ? implode(',', $cleanIds) : '0';
            $sqlWhere .= " AND gl.id IN ($idCsv)";
            $sqlWhere2 .= " AND gl.id IN ($idCsv)";
            $header = __('Graph Management [ Custom Graphs List Applied - Clear to Reset ]');
        } elseif ($hostId === -1) {
            $sqlWhere .= " AND (gl.host_id IN ($allowedDevicesSql) OR gl.host_id = 0)";
            $sqlWhere2 .= " AND (gl.host_id IN ($allowedDevicesSql) OR gl.host_id = 0)";
            $header = __('Graph Management [ All Devices ]');
        } elseif ($hostId === 0) {
            $sqlWhere .= ' AND gl.host_id = 0';
            $sqlWhere2 .= ' AND gl.host_id = 0';
            $header = __('Graph Management [ Non Device Based ]');
        } elseif (!is_device_allowed($hostId)) {
            $sqlWhere .= ' AND 1 = 0';
            $sqlWhere2 .= ' AND 1 = 0';
            $header = __('Graph Management [ All Devices ]');
        } else {
            $sqlWhere .= ' AND gl.host_id = ' . $hostId;
            $sqlWhere2 .= ' AND gl.host_id = ' . $hostId;
            $desc = (string) db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$hostId]);
            $header = __('Graph Management [ %s ]', $desc);
        }

        if ($siteId === 0) {
            $sqlWhere .= ' AND (h.site_id = 0 OR h.site_id IS NULL)';
            $sqlWhere2 .= ' AND (h.site_id = 0 OR h.site_id IS NULL)';
        } elseif ($siteId > 0) {
            $sqlWhere .= ' AND h.site_id = ' . $siteId;
            $sqlWhere2 .= ' AND h.site_id = ' . $siteId;
        }

        if ($templateRaw === '0') {
            $sqlWhere .= ' AND gtg.graph_template_id = 0';
            $sqlWhere2 .= ' AND gtg.graph_template_id = 0';
        } elseif ($templateRaw !== '-1') {
            if (str_starts_with($templateRaw, 'cg_')) {
                $tid = (int) substr($templateRaw, 3);
                $sqlWhere .= ' AND gl.graph_template_id = ' . $tid;
                $sqlWhere2 .= ' AND gl.graph_template_id = ' . $tid;
            } elseif (str_starts_with($templateRaw, 'dq_')) {
                $qid = (int) substr($templateRaw, 3);
                $sqlWhere .= ' AND gl.snmp_query_graph_id = ' . $qid;
                $sqlWhere2 .= ' AND gl.snmp_query_graph_id = ' . $qid;
            } else {
                $tid = (int) $templateRaw;
                $sqlWhere .= ' AND gl.graph_template_id = ' . $tid;
                $sqlWhere2 .= ' AND gl.graph_template_id = ' . $tid;
            }
        }

        if ($source === 0) {
            $sqlWhere .= ' AND gl.graph_template_id = 0';
        } elseif ($source === 1) {
            $sqlWhere .= ' AND (gl.graph_template_id > 0 AND gl.snmp_query_id = 0)';
        } elseif ($source === 2) {
            $sqlWhere .= ' AND gl.snmp_query_id > 0';
        }

        $orphanJoin = '';
        if ($orphans) {
            $orphanJoin = "INNER JOIN (
                SELECT DISTINCT gti.local_graph_id
                FROM graph_templates_item AS gti
                INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id
                LEFT JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id
                LEFT JOIN data_local AS dl ON dl.id = dtr.local_data_id
                LEFT JOIN host AS h ON h.id = gl.host_id
                WHERE gti.graph_type_id IN (4, 5, 6, 7, 8, 20)
                AND (dl.orphan = 1 OR dtr.id IS NULL OR (gl.snmp_query_id > 0 AND gl.snmp_index = ''))
                $sqlWhere2
            ) AS dtr ON gl.id = dtr.local_graph_id";
        }

        $orderCol = match ($sortCol) {
            'local_graph_id' => 'gl.id',
            'graph_source' => 'graph_source',
            'source_name' => 'source_name',
            'height' => 'gtg.height',
            default => 'gtg.title_cache',
        };
        $offset = ($page - 1) * $rows;
        $limit = $rows + 1;
        $fetched = db_fetch_assoc("SELECT gtg.id, gl.id AS local_graph_id, gtg.height, gtg.width,
            gtg.title_cache, gt.name, gl.host_id,
            IF(gl.graph_template_id = 0, 0, IF(gl.snmp_query_id = 0, 1, 2)) AS graph_source,
            IF(gl.snmp_query_id > 0, sqg.name, gt.name) AS source_name
            FROM graph_local AS gl
            INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
            LEFT JOIN graph_templates AS gt ON gl.graph_template_id = gt.id
            LEFT JOIN aggregate_graphs AS ag ON ag.local_graph_id = gl.id
            LEFT JOIN host AS h ON h.id = gl.host_id
            LEFT JOIN snmp_query_graph AS sqg ON gl.snmp_query_id = sqg.snmp_query_id
                AND gl.graph_template_id = sqg.graph_template_id
                AND gl.snmp_query_graph_id = sqg.id
            $orphanJoin
            $sqlWhere
            ORDER BY $orderCol $sortDir, gl.id ASC
            LIMIT $offset, $limit");

        $hasNext = count($fetched) > $rows;
        $records = [];
        foreach (array_slice($fetched, 0, $rows) as $row) {
            $srcCode = (int) ($row['graph_source'] ?? 0);
            $srcLabel = match ($srcCode) {
                1 => __('Graph Template'),
                2 => __('Data Query'),
                default => __('Not Templated'),
            };
            $title = (string) ($row['title_cache'] ?? '');
            $records[] = [
                'id' => (int) $row['local_graph_id'],
                'title' => $title !== '' ? $title : sprintf('#%d', (int) $row['local_graph_id']),
                'source_type' => $srcLabel,
                'source_name' => (string) ($row['source_name'] ?? '') ?: __('Not Templated'),
                'size' => (int) ($row['height'] ?? 0) . 'x' . (int) ($row['width'] ?? 0),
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
        $totalTemplates = -1;
        $hostWhere = $hostId === 0 ? 'gl.host_id=0' : ($hostId > 0 && is_device_allowed($hostId) ? 'gl.host_id=' . $hostId : '');
        $templates = [];
        foreach (get_allowed_graph_templates_normalized($hostWhere, 'name', '', $totalTemplates) as $t) {
            $templates[] = ['id' => (string) $t['id'], 'name' => (string) $t['name']];
        }
        $trees = [];
        foreach (db_fetch_assoc('SELECT id, name FROM graph_tree ORDER BY name') as $tr) {
            $trId = (int) $tr['id'];
            if (is_tree_allowed($trId)) {
                $trees[] = ['id' => $trId, 'name' => (string) $tr['name']];
            }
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
            'trees' => $trees,
        ];
    } elseif ($command['action'] === 'find') {
        $requestedHostId = (int) ($payload['host_id'] ?? 0);
        $untemplated = (bool) ($payload['untemplated'] ?? false);
        $locked = (bool) ($payload['locked'] ?? false);
        $debug = (bool) ($payload['debug'] ?? false);

        $devices = graphWorkerAllowedDevices($db, false);
        $formats = [];
        foreach ($image_types ?? [1 => 'PNG', 3 => 'SVG'] as $fk => $fv) {
            $formats[(int) $fk] = (string) $fv;
        }
        $allGraphFields = [
            'title', 'vertical_label', 'image_format_id', 'height', 'width',
            'slope_mode', 'auto_scale', 'auto_scale_opts', 'auto_scale_log',
            'scale_log_units', 'auto_scale_rigid', 'auto_padding', 'base_value',
            'unit_value', 'unit_exponent_value', 'upper_limit', 'lower_limit',
            'alt_y_grid', 'right_axis', 'right_axis_label', 'right_axis_format',
            'right_axis_formatter', 'left_axis_formatter', 'no_gridfit',
            'unit_length', 'tab_width', 'dynamic_labels', 'force_rules_legend',
            'legend_position', 'legend_direction',
        ];

        if ($id === 0) {
            if (!graphWorkerDeviceIdAllowed($requestedHostId)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $templates = ['0' => __('None')];
            foreach (db_fetch_assoc('SELECT gt.id, gt.name FROM graph_templates AS gt WHERE id NOT IN (SELECT graph_template_id FROM snmp_query_graph) ORDER BY name') as $t) {
                $templates[(string) $t['id']] = (string) $t['name'];
            }
            $editableGraph = [];
            $graphValues = [];
            if ($untemplated) {
                foreach ($allGraphFields as $gf) {
                    $editableGraph[$gf] = true;
                }
                $graphValues = [
                    'title' => '',
                    'vertical_label' => '',
                    'image_format_id' => '1',
                    'height' => '120',
                    'width' => '500',
                    'slope_mode' => 'on',
                    'auto_scale' => 'on',
                    'auto_scale_opts' => '2',
                    'auto_scale_log' => '',
                    'scale_log_units' => '',
                    'auto_scale_rigid' => '',
                    'auto_padding' => 'on',
                    'base_value' => '1000',
                    'unit_value' => '',
                    'unit_exponent_value' => '',
                    'upper_limit' => '100',
                    'lower_limit' => '0',
                    'alt_y_grid' => '',
                    'right_axis' => '',
                    'right_axis_label' => '',
                    'right_axis_format' => '',
                    'right_axis_formatter' => '',
                    'left_axis_formatter' => '',
                    'no_gridfit' => '',
                    'unit_length' => '',
                    'tab_width' => '30',
                    'dynamic_labels' => '',
                    'force_rules_legend' => '',
                    'legend_position' => '',
                    'legend_direction' => '',
                ];
            }

            $db->commit();
            $status = 'ok';
            $result = [
                'id' => 0,
                'title' => '',
                'graph_template_id' => 0,
                'template_spec' => '0',
                'graph_template_name' => '',
                'host_id' => $requestedHostId,
                'host_label' => $devices[$requestedHostId] ?? __('None'),
                'multi_device' => false,
                'locked' => false,
                'untemplated' => $untemplated,
                'can_change_template' => true,
                'can_change_device' => true,
                'templates' => $templates,
                'devices' => $devices,
                'image_formats' => $formats,
                'editable_graph_fields' => $editableGraph,
                'graph_values' => $graphValues,
                'input_fields' => [],
                'items' => [],
                'related_data_sources' => [],
                'debug_command' => null,
                'debug_output' => null,
                'revision' => '',
            ];
        } else {
            if (!graph_edit_graph_is_allowed($id)) {
                $exists = db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$id]);
                if ($exists === false || $exists === null) {
                    throw new GraphNotFound('Graph not found.');
                }
                throw new DataInputWorkerDenied('Access denied.');
            }
            $local = graphWorkerLocalRow($db, $id, false);
            if ($local === null) {
                throw new GraphNotFound('Graph not found.');
            }
            $graphRow = graphWorkerGraphRow($db, $id, false);
            if ($graphRow === []) {
                throw new GraphNotFound('Graph not found.');
            }
            $hostId = (int) ($local['host_id'] ?? 0);
            $templateId = (int) ($local['graph_template_id'] ?? 0);
            $templateSpec = (string) get_current_graph_template($id);
            $templateName = $templateId > 0 ? (string) db_fetch_cell_prepared('SELECT name FROM graph_templates WHERE id = ?', [$templateId]) : '';
            $tmplGraphId = (int) ($graphRow['local_graph_template_graph_id'] ?? 0);
            $tmplGraphRow = $tmplGraphId > 0 ? db_fetch_row_prepared('SELECT * FROM graph_templates_graph WHERE id = ?', [$tmplGraphId]) : [];
            $multiDevice = is_multi_device_graph($id);

            $canChangeTemplate = $templateId > 0 && $hostId === 0;
            $canChangeDevice = !$multiDevice && !($templateId > 0 && $hostId > 0);
            $templates = [];
            if ($canChangeTemplate) {
                $graphRef = ['local_graph_id' => $id, 'graph_template_id' => $templateId];
                $gtsql = get_common_graph_templates($graphRef);
                foreach (db_fetch_assoc($gtsql) as $t) {
                    $templates[(string) $t['id']] = (string) $t['name'];
                }
            }
            if (!isset($templates[$templateSpec])) {
                $templates[$templateSpec] = $templateName !== '' ? $templateName : __('None');
            }

            $editableGraph = [];
            $graphValues = [];
            foreach ($allGraphFields as $gf) {
                $editableGraph[$gf] = $templateId === 0 || ($tmplGraphRow['t_' . $gf] ?? '') === 'on';
                $graphValues[$gf] = (string) ($graphRow[$gf] ?? '');
            }

            $inputFields = [];
            if ($templateId > 0) {
                $taskChoices = null;
                foreach (db_fetch_assoc_prepared('SELECT id, name, column_name FROM graph_template_input WHERE graph_template_id = ? ORDER BY name, id', [$templateId]) as $inp) {
                    $col = graph_template_input_column($inp['column_name'] ?? null);
                    if ($col === null) {
                        continue;
                    }
                    $inpId = (int) $inp['id'];
                    $currentVal = (string) db_fetch_cell_prepared(
                        "SELECT gti.`$col` FROM graph_template_input_defs AS gtid INNER JOIN graph_templates_item AS gti ON gtid.graph_template_item_id = gti.local_graph_template_item_id WHERE gti.local_graph_id = ? AND gtid.graph_template_input_id = ? ORDER BY gti.sequence LIMIT 1",
                        [$id, $inpId],
                    );
                    $kind = 'text';
                    $choices = [];
                    if ($col === 'task_item_id') {
                        $kind = 'choice';
                        $taskChoices ??= graphWorkerTaskItemChoices($db, $hostId > 0 ? $hostId : -1, -1, (int) $currentVal);
                        foreach ($taskChoices as $tc) {
                            $choices[(string) $tc['id']] = $tc['label'];
                        }
                        if (!isset($choices[$currentVal])) {
                            $taskExtra = graphWorkerTaskItemChoices($db, -1, -1, (int) $currentVal);
                            foreach ($taskExtra as $tc) {
                                $choices[(string) $tc['id']] = $tc['label'];
                            }
                        }
                    } elseif ($col === 'color_id') {
                        $kind = 'choice';
                        $choices['0'] = __('None');
                        foreach (db_fetch_assoc("SELECT id, IF(name != '', CONCAT(name, ' (#', hex, ')'), CONCAT('#', hex)) AS label FROM colors ORDER BY name, hex") as $c) {
                            $choices[(string) $c['id']] = (string) $c['label'];
                        }
                    } elseif ($col === 'consolidation_function_id') {
                        $kind = 'choice';
                        foreach ($consolidation_functions ?? [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'] as $ck => $cv) {
                            $choices[(string) $ck] = (string) $cv;
                        }
                    } elseif ($col === 'cdef_id') {
                        $kind = 'choice';
                        $choices['0'] = __('None');
                        foreach (db_fetch_assoc('SELECT id, name FROM cdef ORDER BY name') as $cd) {
                            $choices[(string) $cd['id']] = (string) $cd['name'];
                        }
                    } elseif ($col === 'vdef_id') {
                        $kind = 'choice';
                        $choices['0'] = __('None');
                        foreach (db_fetch_assoc('SELECT id, name FROM vdef ORDER BY name') as $vd) {
                            $choices[(string) $vd['id']] = (string) $vd['name'];
                        }
                    } elseif ($col === 'gprint_id') {
                        $kind = 'choice';
                        foreach (db_fetch_assoc('SELECT id, name FROM graph_templates_gprint ORDER BY name') as $gp) {
                            $choices[(string) $gp['id']] = (string) $gp['name'];
                        }
                    } elseif ($col === 'graph_type_id') {
                        $kind = 'choice';
                        foreach ($graph_item_types ?? [] as $gk => $gv) {
                            $choices[(string) $gk] = (string) $gv;
                        }
                    } elseif (in_array($col, ['hard_return', 'shift'], true)) {
                        $kind = 'checkbox';
                    }

                    $inputFields[] = [
                        'id' => $inpId,
                        'name' => (string) $inp['name'],
                        'column_name' => $col,
                        'kind' => $kind,
                        'choices' => $choices,
                        'value' => $currentVal,
                    ];
                }
            }

            $items = [];
            if ($templateId === 0) {
                $itemList = db_fetch_assoc_prepared(
                    "SELECT gti.id, gti.sequence, gti.graph_type_id, gti.consolidation_function_id,
                    gti.text_format, gti.value, gti.hard_return, c.hex,
                    CONCAT(dtd.name_cache, ' (', dtr.data_source_name, ')') AS data_source_name
                    FROM graph_templates_item AS gti
                    LEFT JOIN data_template_rrd AS dtr ON gti.task_item_id = dtr.id
                    LEFT JOIN data_local AS dl ON dtr.local_data_id = dl.id
                    LEFT JOIN data_template_data AS dtd ON dl.id = dtd.local_data_id
                    LEFT JOIN colors AS c ON gti.color_id = c.id
                    WHERE gti.local_graph_id = ?
                    ORDER BY gti.sequence, gti.id",
                    [$id],
                );
                foreach ($itemList as $it) {
                    $items[] = [
                        'id' => (int) $it['id'],
                        'sequence' => (int) $it['sequence'],
                        'type' => (string) ($graph_item_types[(int) $it['graph_type_id']] ?? $it['graph_type_id']),
                        'data_source' => (string) ($it['data_source_name'] ?? '') ?: __('None'),
                        'cf' => (string) ($consolidation_functions[(int) $it['consolidation_function_id']] ?? ''),
                        'text_format' => (string) ($it['text_format'] ?? ''),
                        'value' => (string) ($it['value'] ?? ''),
                        'color_hex' => (string) ($it['hex'] ?? ''),
                        'hard_return' => ($it['hard_return'] ?? '') === 'on',
                    ];
                }
            }

            $relatedDs = [];
            foreach (db_fetch_assoc_prepared('SELECT DISTINCT dtr.local_data_id, dtd.name_cache FROM graph_templates_item AS gti INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dtr.local_data_id WHERE gti.local_graph_id = ? AND dtr.local_data_id > 0 ORDER BY dtd.name_cache', [$id]) as $ds) {
                $dsId = (int) $ds['local_data_id'];
                if (data_source_device_is_allowed($dsId)) {
                    $relatedDs[] = ['id' => $dsId, 'name' => (string) ($ds['name_cache'] ?? '')];
                }
            }

            $debugCommand = null;
            $debugOutput = null;
            if ($debug) {
                $graphData = [
                    'output_flag' => RRDTOOL_OUTPUT_STDERR,
                    'print_source' => 1,
                    'graph_start' => -86400,
                    'graph_end' => '-' . (int) read_config_option('poller_interval'),
                ];
                $nullParam = [];
                $cmdOut = @rrdtool_function_graph($id, 1, $graphData, '', $nullParam, $command['actor']);
                $debugCommand = is_string($cmdOut) ? $cmdOut : '';
                unset($graphData['print_source']);
                $saysOut = @rrdtool_function_graph($id, 1, $graphData, '', $nullParam, $command['actor']);
                $debugOutput = is_string($saysOut) ? $saysOut : '';
            }

            $revision = graphWorkerRevision($db, $id, false);
            $db->commit();
            $status = 'ok';
            $result = [
                'id' => $id,
                'title' => (string) get_graph_title($id),
                'graph_template_id' => $templateId,
                'template_spec' => $templateSpec,
                'graph_template_name' => $templateName,
                'host_id' => $hostId,
                'host_label' => $devices[$hostId] ?? __('None'),
                'multi_device' => $multiDevice,
                'locked' => $locked && $tmplGraphId > 0,
                'untemplated' => $templateId === 0,
                'can_change_template' => $canChangeTemplate,
                'can_change_device' => $canChangeDevice,
                'templates' => $templates,
                'devices' => $devices,
                'image_formats' => $formats,
                'editable_graph_fields' => $editableGraph,
                'graph_values' => $graphValues,
                'input_fields' => $inputFields,
                'items' => $items,
                'related_data_sources' => $relatedDs,
                'debug_command' => $debugCommand,
                'debug_output' => $debugOutput,
                'revision' => $revision,
            ];
        }
    } elseif ($command['action'] === 'save') {
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : null;
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        if ($settings === null) {
            throw new GraphRejected('Invalid Graph request.');
        }

        $templateSpec = is_string($settings['template_spec'] ?? null) ? $settings['template_spec'] : '0';
        // A request without a destination is refused, not read as the None device.
        $targetHostId = is_int($settings['host_id'] ?? null) ? $settings['host_id'] : -1;
        $untemplated = (bool) ($settings['untemplated'] ?? false);
        $graphFields = is_array($settings['graph_fields'] ?? null) ? $settings['graph_fields'] : [];
        $inputValues = is_array($settings['input_values'] ?? null) ? $settings['input_values'] : [];

        if (!graphWorkerDeviceIdAllowed($targetHostId)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if (preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:_[1-9][0-9]{0,9})?\z/', $templateSpec) !== 1) {
            throw new GraphRejected('Select a valid Graph Template.', 'template_spec');
        }
        $targetTemplateId = (int) explode('_', $templateSpec)[0];
        if ($targetTemplateId > 0) {
            $tmplExists = db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE id = ?', [$targetTemplateId]);
            if ($tmplExists === false || $tmplExists === null) {
                throw new GraphRejected('Select a valid Graph Template.', 'template_spec');
            }
            foreach (db_fetch_assoc_prepared('SELECT id, column_name FROM graph_template_input WHERE graph_template_id = ?', [$targetTemplateId]) as $inp) {
                if (graph_template_input_column($inp['column_name'] ?? null) === null) {
                    throw new GraphRejected('Graph Template contains an unsupported input definition.');
                }
            }
        }

        $validateGraphFields = static function (array $base, array $overrides): array {
            $merged = $base;
            foreach ($overrides as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $merged[$k] = (string) $v;
                }
            }
            if (trim((string) ($merged['title'] ?? '')) === '') {
                throw new GraphRejected('Enter a Graph title.', 'g_title');
            }
            foreach (['height', 'width', 'base_value'] as $posField) {
                if (preg_match('/\A[1-9][0-9]{0,5}\z/', (string) ($merged[$posField] ?? '')) !== 1) {
                    throw new GraphRejected('Enter a positive integer.', 'g_' . $posField);
                }
            }
            foreach (['upper_limit', 'lower_limit'] as $limField) {
                $lv = (string) ($merged[$limField] ?? '');
                if ($lv !== '' && preg_match('/\A(?:-?(?:[0-9]+(?:\.[0-9]*)?|[0-9]*\.[0-9]+)(?:[eE][+\-]?[0-9]+)?|U)\z/', $lv) !== 1) {
                    throw new GraphRejected('Enter a valid numeric limit or U.', 'g_' . $limField);
                }
            }
            $exp = (string) ($merged['unit_exponent_value'] ?? '');
            if ($exp !== '' && preg_match('/\A-?[0-9]+\z/', $exp) !== 1) {
                throw new GraphRejected('Enter a valid integer exponent.', 'g_unit_exponent_value');
            }
            $rightAxis = (string) ($merged['right_axis'] ?? '');
            if ($rightAxis !== '' && preg_match('/\A-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+):-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $rightAxis) !== 1) {
                throw new GraphRejected('Enter right axis scale:shift numbers.', 'g_right_axis');
            }
            foreach (['right_axis_format', 'unit_length', 'tab_width'] as $optInt) {
                $ov = (string) ($merged[$optInt] ?? '');
                if ($ov !== '' && preg_match('/\A[0-9]+\z/', $ov) !== 1) {
                    throw new GraphRejected('Enter a non-negative integer.', 'g_' . $optInt);
                }
            }

            return $merged;
        };

        if ($id === 0) {
            if ($targetTemplateId > 0) {
                $snmpQueryArray = [];
                $suggestedValues = [];
                $created = create_complete_graph_from_template($targetTemplateId, $targetHostId, $snmpQueryArray, $suggestedValues);
                if (!is_array($created) || empty($created['local_graph_id'])) {
                    throw new GraphRejected('Unable to create Graph from the selected Graph Template.');
                }
                $newGraphId = (int) $created['local_graph_id'];
                if ($targetHostId > 0 && !empty($created['local_data_id']) && is_array($created['local_data_id'])) {
                    foreach ($created['local_data_id'] as $dsItem) {
                        push_out_host($targetHostId, (int) $dsItem);
                    }
                }
                $db->commit();
                $status = 'ok';
                $result = ['id' => $newGraphId, 'changed' => true, 'untemplated_step' => false, 'host_id' => $targetHostId];
            } elseif (!$untemplated) {
                $db->commit();
                $status = 'ok';
                $result = ['id' => 0, 'changed' => false, 'untemplated_step' => true, 'host_id' => $targetHostId];
            } else {
                $defaults = [
                    'image_format_id' => '1', 'title' => '', 'height' => '120', 'width' => '500',
                    'upper_limit' => '100', 'lower_limit' => '0', 'vertical_label' => '',
                    'slope_mode' => '', 'auto_scale' => '', 'auto_scale_opts' => '2',
                    'auto_scale_log' => '', 'scale_log_units' => '', 'auto_scale_rigid' => '',
                    'auto_padding' => '', 'base_value' => '1000', 'unit_value' => '',
                    'unit_exponent_value' => '', 'alt_y_grid' => '', 'right_axis' => '',
                    'right_axis_label' => '', 'right_axis_format' => '', 'no_gridfit' => '',
                    'unit_length' => '', 'tab_width' => '30', 'dynamic_labels' => '',
                    'force_rules_legend' => '', 'legend_position' => '', 'legend_direction' => '',
                    'right_axis_formatter' => '', 'left_axis_formatter' => '',
                ];
                $validated = $validateGraphFields($defaults, $graphFields);
                $newGraphId = (int) sql_save([
                    'id' => 0,
                    'host_id' => $targetHostId,
                    'graph_template_id' => 0,
                ], 'graph_local');
                sql_save([
                    'id' => 0,
                    'local_graph_template_graph_id' => 0,
                    'local_graph_id' => $newGraphId,
                    'graph_template_id' => 0,
                ] + $validated, 'graph_templates_graph');
                update_graph_title_cache($newGraphId);
                set_config_option('time_last_change_graph', (string) time());
                $db->commit();
                $status = 'ok';
                $result = ['id' => $newGraphId, 'changed' => true, 'untemplated_step' => false, 'host_id' => $targetHostId];
            }
        } else {
            if (!graph_edit_graph_is_allowed($id)) {
                $exists = db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$id]);
                if ($exists === false || $exists === null) {
                    throw new GraphNotFound('Graph not found.');
                }
                throw new DataInputWorkerDenied('Access denied.');
            }
            $local = graphWorkerLocalRow($db, $id, true);
            $graphRow = graphWorkerGraphRow($db, $id, true);
            if ($local === null || $graphRow === []) {
                throw new GraphNotFound('Graph not found.');
            }
            $beforeRev = graphWorkerRevision($db, $id, true);
            if (!hash_equals($beforeRev, $expectedRevision)) {
                throw new GraphConflict('Graph changed.');
            }

            $prevHostId = (int) ($local['host_id'] ?? 0);
            $prevTemplateId = (int) ($local['graph_template_id'] ?? 0);
            $deviceChanged = $prevHostId !== $targetHostId;
            if ($deviceChanged && api_graph_device_change_scope($id, $targetHostId) === false) {
                throw new DataInputWorkerDenied('Access denied.');
            }

            $baseFields = [];
            foreach ([
                'image_format_id', 'title', 'height', 'width', 'upper_limit', 'lower_limit',
                'vertical_label', 'slope_mode', 'auto_scale', 'auto_scale_opts',
                'auto_scale_log', 'scale_log_units', 'auto_scale_rigid', 'auto_padding',
                'base_value', 'unit_value', 'unit_exponent_value', 'alt_y_grid',
                'right_axis', 'right_axis_label', 'right_axis_format', 'no_gridfit',
                'unit_length', 'tab_width', 'dynamic_labels', 'force_rules_legend',
                'legend_position', 'legend_direction', 'right_axis_formatter', 'left_axis_formatter',
            ] as $gf) {
                $baseFields[$gf] = (string) ($graphRow[$gf] ?? '');
            }
            $validated = $validateGraphFields($baseFields, $graphFields);

            $validatedInputs = [];
            if ($prevTemplateId > 0 && $targetTemplateId === $prevTemplateId && $inputValues !== []) {
                $defs = [];
                foreach (db_fetch_assoc_prepared('SELECT id, column_name FROM graph_template_input WHERE graph_template_id = ?', [$prevTemplateId]) as $inp) {
                    $defs[(int) $inp['id']] = (string) $inp['column_name'];
                }
                foreach ($inputValues as $rawInpId => $rawVal) {
                    $inpId = (int) $rawInpId;
                    if (!isset($defs[$inpId])) {
                        continue;
                    }
                    $colName = $defs[$inpId];
                    $col = graph_template_input_column($colName);
                    $valStr = is_scalar($rawVal) ? (string) $rawVal : '';
                    if ($col === null || !graph_template_input_value_is_allowed($colName, $valStr)) {
                        throw new GraphRejected('A Graph Item Input contains an invalid value.', 'inp_' . $inpId);
                    }
                    $validatedInputs[$inpId] = ['column' => $col, 'value' => graph_template_input_storage_value($col, $valStr)];
                }
            }

            sql_save([
                'id' => $id,
                'host_id' => $targetHostId,
                'graph_template_id' => $targetTemplateId,
            ], 'graph_local');
            sql_save([
                'id' => (int) $graphRow['id'],
                'local_graph_template_graph_id' => (int) ($graphRow['local_graph_template_graph_id'] ?? 0),
                'local_graph_id' => $id,
                'graph_template_id' => $targetTemplateId,
            ] + $validated, 'graph_templates_graph');
            set_config_option('time_last_change_graph', (string) time());
            update_graph_title_cache($id);

            // The review is repeated against the saved graph; a refusal here
            // must not leave the graph moved without its data sources.
            if ($deviceChanged && api_graph_change_device($id, $targetHostId) === false) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            if ($targetTemplateId > 0 && $targetTemplateId !== $prevTemplateId) {
                change_graph_template($id, $templateSpec, true);
                $dqId = (int) db_fetch_cell_prepared('SELECT snmp_query_id FROM graph_local WHERE id = ?', [$id]);
                if ($dqId > 0) {
                    update_graph_data_query_cache($id);
                }
            }
            foreach ($validatedInputs as $inpId => $spec) {
                $col = $spec['column'];
                foreach (db_fetch_assoc_prepared('SELECT gti.id FROM graph_template_input_defs AS gtid INNER JOIN graph_templates_item AS gti ON gtid.graph_template_item_id = gti.local_graph_template_item_id WHERE gti.local_graph_id = ? AND gtid.graph_template_input_id = ?', [$id, $inpId]) as $targetItem) {
                    db_execute_prepared("UPDATE graph_templates_item SET `$col` = ? WHERE id = ?", [$spec['value'], (int) $targetItem['id']]);
                }
            }

            $afterRev = graphWorkerRevision($db, $id, true);
            $db->commit();
            $status = 'ok';
            $result = ['id' => $id, 'changed' => !hash_equals($beforeRev, $afterRev), 'untemplated_step' => false, 'host_id' => $targetHostId];
        }
    } elseif ($command['action'] === 'find_item') {
        $itemId = (int) ($payload['item_id'] ?? 0);
        $hostFilter = (int) ($payload['host_filter'] ?? -1);
        $dtFilter = (int) ($payload['data_template_filter'] ?? -1);

        if (!graph_edit_graph_is_allowed($id)) {
            $exists = db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$id]);
            if ($exists === false || $exists === null) {
                throw new GraphNotFound('Graph not found.');
            }
            throw new DataInputWorkerDenied('Access denied.');
        }
        $local = graphWorkerLocalRow($db, $id, false);
        if ($local === null) {
            throw new GraphNotFound('Graph not found.');
        }
        $itemRow = [];
        if ($itemId > 0) {
            $fetchedItem = db_fetch_row_prepared('SELECT * FROM graph_templates_item WHERE id = ? AND local_graph_id = ?', [$itemId, $id]);
            if ($fetchedItem === []) {
                throw new GraphNotFound('Graph item not found.');
            }
            $itemRow = array_map(static fn(mixed $v): string => $v === null ? '' : (string) $v, $fetchedItem);
        }

        if ($hostFilter === -1 && (int) ($local['host_id'] ?? 0) > 0) {
            $hostFilter = (int) $local['host_id'];
        }
        if ($hostFilter > 0 && !is_device_allowed($hostFilter)) {
            $hostFilter = -1;
        }

        $devices = graphWorkerAllowedDevices($db, true);
        $dataTemplates = [-1 => __('Any'), 0 => __('None')];
        foreach (db_fetch_assoc('SELECT id, name FROM data_template ORDER BY name') as $dt) {
            $dataTemplates[(int) $dt['id']] = (string) $dt['name'];
        }
        $currentTask = (int) ($itemRow['task_item_id'] ?? 0);
        $taskItems = [];
        foreach (graphWorkerTaskItemChoices($db, $hostFilter, $dtFilter, $currentTask) as $tc) {
            $taskItems[$tc['id']] = $tc['label'];
        }
        $types = [];
        foreach ($graph_item_types ?? [] as $gk => $gv) {
            $types[(int) $gk] = (string) $gv;
        }
        $colors = [0 => __('None')];
        foreach (db_fetch_assoc("SELECT id, IF(name != '', CONCAT(name, ' (#', hex, ')'), CONCAT('#', hex)) AS label FROM colors ORDER BY name, hex") as $c) {
            $colors[(int) $c['id']] = (string) $c['label'];
        }
        $cfs = [];
        foreach ($consolidation_functions ?? [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'] as $ck => $cv) {
            $cfs[(int) $ck] = (string) $cv;
        }
        $cdefs = [0 => __('None')];
        foreach (db_fetch_assoc('SELECT id, name FROM cdef ORDER BY name') as $cd) {
            $cdefs[(int) $cd['id']] = (string) $cd['name'];
        }
        $vdefs = [0 => __('None')];
        foreach (db_fetch_assoc('SELECT id, name FROM vdef ORDER BY name') as $vd) {
            $vdefs[(int) $vd['id']] = (string) $vd['name'];
        }
        $gprints = [];
        foreach (db_fetch_assoc('SELECT id, name FROM graph_templates_gprint ORDER BY name') as $gp) {
            $gprints[(int) $gp['id']] = (string) $gp['name'];
        }

        $revision = graphWorkerRevision($db, $id, false);
        $db->commit();
        $status = 'ok';
        $result = [
            'graph_id' => $id,
            'graph_title' => (string) get_graph_title($id),
            'item_id' => $itemId,
            'host_filter' => $hostFilter,
            'data_template_filter' => $dtFilter,
            'devices' => $devices,
            'data_templates' => $dataTemplates,
            'task_items' => $taskItems,
            'graph_types' => $types,
            'colors' => $colors,
            'consolidation_functions' => $cfs,
            'cdefs' => $cdefs,
            'vdefs' => $vdefs,
            'gprints' => $gprints,
            'values' => $itemRow,
            'revision' => $revision,
        ];
    } elseif ($command['action'] === 'save_item') {
        $itemId = (int) ($payload['item_id'] ?? 0);
        $itemData = is_array($payload['item'] ?? null) ? $payload['item'] : [];
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';

        if (!graph_edit_graph_is_allowed($id)) {
            $exists = db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$id]);
            if ($exists === false || $exists === null) {
                throw new GraphNotFound('Graph not found.');
            }
            throw new DataInputWorkerDenied('Access denied.');
        }
        $local = graphWorkerLocalRow($db, $id, true);
        if ($local === null) {
            throw new GraphNotFound('Graph not found.');
        }
        if (!hash_equals(graphWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new GraphConflict('Graph changed.');
        }
        $existingItem = ['sequence' => '0', 'graph_template_id' => '0', 'local_graph_template_item_id' => '0'];
        if ($itemId > 0) {
            $fetched = db_fetch_row_prepared('SELECT id, sequence, graph_template_id, local_graph_template_item_id FROM graph_templates_item WHERE id = ? AND local_graph_id = ? FOR UPDATE', [$itemId, $id]);
            if ($fetched === []) {
                throw new GraphNotFound('Graph item not found.');
            }
            $existingItem = $fetched;
        }
        $taskItemId = (int) ($itemData['task_item_id'] ?? 0);
        if ($taskItemId > 0) {
            $taskHost = db_fetch_cell_prepared('SELECT dl.host_id FROM data_template_rrd AS dtr INNER JOIN data_local AS dl ON dl.id = dtr.local_data_id WHERE dtr.id = ?', [$taskItemId]);
            if ($taskHost === false || $taskHost === null || ((int) $taskHost > 0 && !is_device_allowed((int) $taskHost))) {
                throw new DataInputWorkerDenied('Access denied.');
            }
        }

        $_REQUEST = [
            'local_graph_id' => (string) $id,
            'graph_template_item_id' => (string) $itemId,
            'graph_template_id' => (string) ($existingItem['graph_template_id'] ?? 0),
            'local_graph_template_item_id' => (string) ($existingItem['local_graph_template_item_id'] ?? 0),
            'sequence' => (string) ($existingItem['sequence'] ?? 0),
            'task_item_id' => (string) $taskItemId,
            'graph_type_id' => (string) ($itemData['graph_type_id'] ?? 4),
            'color_id' => (string) ($itemData['color_id'] ?? 0),
            'alpha' => (string) ($itemData['alpha'] ?? 'FF'),
            'consolidation_function_id' => (string) ($itemData['consolidation_function_id'] ?? 1),
            'cdef_id' => (string) ($itemData['cdef_id'] ?? 0),
            'vdef_id' => (string) ($itemData['vdef_id'] ?? 0),
            'gprint_id' => (string) ($itemData['gprint_id'] ?? 0),
            'textalign' => (string) ($itemData['textalign'] ?? ''),
            'text_format' => (string) ($itemData['text_format'] ?? ''),
            'value' => (string) ($itemData['value'] ?? ''),
            'line_width' => (string) ($itemData['line_width'] ?? '1.00'),
            'dashes' => (string) ($itemData['dashes'] ?? ''),
            'dash_offset' => (string) ($itemData['dash_offset'] ?? ''),
        ];
        if (($itemData['shift'] ?? '') === 'on') {
            $_REQUEST['shift'] = 'on';
        }
        if (($itemData['hard_return'] ?? '') === 'on') {
            $_REQUEST['hard_return'] = 'on';
        }

        $savedId = graph_item_editor_save_local();
        if (is_error_message() || $savedId < 1) {
            $errFields = array_keys($_SESSION['sess_error_fields'] ?? []);
            $firstField = $errFields !== [] ? (string) $errFields[0] : null;
            throw new GraphRejected('Enter valid Graph item parameters.', $firstField);
        }

        $db->commit();
        $status = 'ok';
        $result = ['item_id' => $savedId];
    } elseif ($command['action'] === 'move_item') {
        $itemId = (int) ($payload['item_id'] ?? 0);
        $direction = is_string($payload['direction'] ?? null) ? $payload['direction'] : '';
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new GraphRejected('Invalid move direction.');
        }
        if (!graph_edit_graph_is_allowed($id)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if (!hash_equals(graphWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new GraphConflict('Graph changed.');
        }
        $exists = db_fetch_cell_prepared('SELECT id FROM graph_templates_item WHERE id = ? AND local_graph_id = ? FOR UPDATE', [$itemId, $id]);
        if ($exists === false || $exists === null) {
            throw new GraphNotFound('Graph item not found.');
        }
        $_REQUEST = ['local_graph_id' => (string) $id, 'id' => (string) $itemId];
        graph_item_editor_move_local($direction);
        $db->commit();
        $status = 'ok';
        $result = ['moved' => $itemId];
    } elseif ($command['action'] === 'remove_item') {
        $itemId = (int) ($payload['item_id'] ?? 0);
        $expectedRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : '';
        if (!graph_edit_graph_is_allowed($id)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        if (!hash_equals(graphWorkerRevision($db, $id, true), $expectedRevision)) {
            throw new GraphConflict('Graph changed.');
        }
        $exists = db_fetch_cell_prepared('SELECT id FROM graph_templates_item WHERE id = ? AND local_graph_id = ? FOR UPDATE', [$itemId, $id]);
        if ($exists === false || $exists === null) {
            throw new GraphNotFound('Graph item not found.');
        }
        $_REQUEST = ['local_graph_id' => (string) $id, 'id' => (string) $itemId];
        graph_item_editor_remove_local();
        $db->commit();
        $status = 'ok';
        $result = ['removed' => $itemId];
    } elseif ($command['action'] === 'item_data_sources') {
        $hostFilter = (int) ($payload['host_filter'] ?? -1);
        $dtFilter = (int) ($payload['data_template_filter'] ?? -1);
        $currentTask = (int) ($payload['current_task_item_id'] ?? 0);
        if ($hostFilter > 0 && !is_device_allowed($hostFilter)) {
            throw new DataInputWorkerDenied('Access denied.');
        }
        $options = graphWorkerTaskItemChoices($db, $hostFilter, $dtFilter, $currentTask);
        $db->commit();
        $status = 'ok';
        $result = ['options' => $options];
    } elseif ($command['action'] === 'select') {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $ids = is_array($payload['ids'] ?? null) ? array_values(array_map('intval', $payload['ids'])) : [];
        $treeId = (int) ($payload['tree_id'] ?? 0);
        if ($ids === [] || count($ids) > GraphEdit::MAX_BATCH) {
            throw new GraphRejected('Invalid Graph selection.');
        }

        $deleteModes = [];
        $defaultDeleteMode = 1;
        $referencedDs = [];
        if ($operation === 'delete') {
            try {
                $scope1 = GraphDataRemovalScope::review('graph', $ids, 1);
            } catch (GraphDataRemovalAccessDenied) {
                throw new DataInputWorkerDenied('Access denied.');
            } catch (GraphDataRemovalBatchTooLarge) {
                throw new GraphRejected('Select up to %count% rows at a time.', null, ['%count%' => GraphEdit::MAX_BATCH]);
            }
            if (count($scope1->selectedIds()) !== count($ids)) {
                throw new GraphNotFound('One or more selected Graphs no longer exist.');
            }
            $scope2 = null;
            try {
                $scope2 = GraphDataRemovalScope::review('graph', $ids, 2);
            } catch (GraphDataRemovalAccessDenied|GraphDataRemovalBatchTooLarge) {
            }
            if ($scope2 !== null && $scope2->dataIds() !== []) {
                $dsIn = implode(',', array_map('intval', $scope2->dataIds()));
                foreach (db_fetch_assoc("SELECT name_cache FROM data_template_data WHERE local_data_id IN ($dsIn) ORDER BY name_cache") as $dsRow) {
                    $referencedDs[] = (string) ($dsRow['name_cache'] ?? '');
                }
                $deleteModes[1] = __('Leave referenced Data Sources untouched.');
                $deleteModes[2] = __('Delete Data Sources referenced only by these Graphs.');
                $defaultDeleteMode = read_config_option('ds_preselected_delete') === 'on' ? 2 : 1;
            }
        } else {
            try {
                $allowed = get_allowed_management_selection('graph', $ids);
            } catch (Throwable) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            if (count($allowed) !== count($ids)) {
                $existingCount = (int) db_fetch_cell('SELECT COUNT(*) FROM graph_local WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
                if ($existingCount < count($ids)) {
                    throw new GraphNotFound('One or more selected Graphs no longer exist.');
                }
                throw new DataInputWorkerDenied('Access denied.');
            }
        }

        $items = [];
        foreach ($ids as $gid) {
            $items[] = [
                'id' => $gid,
                'title' => (string) get_graph_title($gid),
                'revision' => graphWorkerRevision($db, $gid, false),
            ];
        }

        $templates = [];
        if ($operation === 'change-template') {
            $firstLocal = graphWorkerLocalRow($db, $ids[0], false);
            $graphRef = ['local_graph_id' => $ids[0], 'graph_template_id' => (int) ($firstLocal['graph_template_id'] ?? 0)];
            foreach (db_fetch_assoc(get_common_graph_templates($graphRef)) as $t) {
                $templates[(string) $t['id']] = (string) $t['name'];
            }
        }
        $devices = $operation === 'change-device' ? graphWorkerAllowedDevices($db, false) : [];

        $aggTemplates = [];
        $defaultTitleFormat = '';
        if ($operation === 'create-aggregate' || $operation === 'create-aggregate-from-template') {
            $dsOut = [];
            $gtOut = '';
            if (!aggregate_get_data_sources($ids, $dsOut, $gtOut)) {
                throw new GraphRejected('Selected Graphs do not share compatible Data Sources for aggregation.');
            }
            $defaultTitleFormat = (string) auto_title($ids[0]);
            if ($operation === 'create-aggregate-from-template') {
                foreach (db_fetch_assoc_prepared('SELECT id, name FROM aggregate_graph_templates WHERE graph_template_id = ? ORDER BY name', [(int) $gtOut]) as $at) {
                    $aggTemplates[(int) $at['id']] = (string) $at['name'];
                }
                if ($aggTemplates === []) {
                    throw new GraphRejected('No Aggregate Templates exist for the selected Graph Template.');
                }
            }
        }

        $reports = [];
        $timespans = [];
        $alignments = [];
        if ($operation === 'place-on-report') {
            foreach (db_fetch_assoc_prepared('SELECT id, name FROM reports WHERE user_id = ? ORDER BY name', [$command['actor']]) as $rep) {
                $reports[(int) $rep['id']] = (string) $rep['name'];
            }
            if ($reports === []) {
                throw new GraphRejected('Create a Report before adding Graphs to a Report.');
            }
            foreach ($graph_timespans ?? [7 => 'Last Day'] as $tk => $tv) {
                $timespans[(int) $tk] = (string) $tv;
            }
            foreach ($alignment ?? [1 => 'Left', 2 => 'Center', 3 => 'Right'] as $ak => $av) {
                $alignments[(int) $ak] = (string) $av;
            }
        }

        $trees = [];
        $branches = [];
        if ($operation === 'place-on-tree') {
            foreach (db_fetch_assoc('SELECT id, name, locked, modified_by FROM graph_tree ORDER BY name, id') as $tr) {
                $trId = (int) $tr['id'];
                if (is_tree_allowed($trId) && ((int) ($tr['locked'] ?? 0) === 0 || (int) ($tr['modified_by'] ?? 0) === (int) $command['actor'])) {
                    $trees[$trId] = (string) $tr['name'];
                }
            }
            if ($trees === []) {
                throw new GraphRejected('No accessible Graph Trees exist.');
            }
            $effectiveTree = $treeId > 0 ? $treeId : (int) array_key_first($trees);
            if (!isset($trees[$effectiveTree])) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $branches = graphWorkerTreeBranches($db, $effectiveTree);
        }

        $db->commit();
        $status = 'ok';
        $result = [
            'items' => $items,
            'delete_modes' => $deleteModes,
            'default_delete_mode' => $defaultDeleteMode,
            'referenced_data_sources' => $referencedDs,
            'templates' => $templates,
            'devices' => $devices,
            'aggregate_templates' => $aggTemplates,
            'default_title_format' => $defaultTitleFormat,
            'reports' => $reports,
            'timespans' => $timespans,
            'alignments' => $alignments,
            'trees' => $trees,
            'branches' => $branches,
        ];
    } elseif ($command['action'] === 'apply') {
        $operation = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $revisions = is_array($payload['revisions'] ?? null) ? $payload['revisions'] : [];
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        if ($revisions === [] || count($revisions) > GraphEdit::MAX_BATCH) {
            throw new GraphRejected('Invalid Graph selection.');
        }

        $ids = array_map('intval', array_keys($revisions));
        foreach ($revisions as $rawId => $expectedRev) {
            $gid = (int) $rawId;
            if (!graph_edit_graph_is_allowed($gid)) {
                $exists = db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$gid]);
                if ($exists === false || $exists === null) {
                    throw new GraphNotFound('One or more selected Graphs no longer exist.');
                }
                throw new DataInputWorkerDenied('Access denied.');
            }
            if (!is_string($expectedRev) || !hash_equals(graphWorkerRevision($db, $gid, true), $expectedRev)) {
                throw new GraphConflict('One or more selected Graphs changed.');
            }
        }

        if ($operation === 'delete') {
            $mode = (int) ($options['delete_type'] ?? 1);
            if (!in_array($mode, GraphEdit::DELETE_MODES, true)) {
                throw new GraphRejected('Invalid deletion mode.', 'delete_type');
            }
            $db->commit();
            try {
                $scope = GraphDataRemovalScope::review('graph', $ids, $mode);
                $scope->run(static function () use ($scope, &$ids, $mode): void {
                    api_delete_graphs($ids, $mode, $scope->dataIds(), [$scope, 'verify'], $scope);
                });
            } catch (GraphDataRemovalAccessDenied) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'change-template') {
            $spec = is_string($options['template_spec'] ?? null) ? $options['template_spec'] : '';
            if (preg_match('/\A[1-9][0-9]{0,9}(?:_[1-9][0-9]{0,9})?\z/', $spec) !== 1) {
                throw new GraphRejected('Select a valid Graph Template.', 'template_spec');
            }
            foreach ($ids as $gid) {
                change_graph_template($gid, $spec, true);
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'change-device') {
            $targetHost = is_int($options['host_id'] ?? null) ? $options['host_id'] : -1;
            if (!graphWorkerDeviceIdAllowed($targetHost)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            foreach ($ids as $gid) {
                if (api_graph_device_change_scope($gid, $targetHost) === false) {
                    throw new DataInputWorkerDenied('Access denied.');
                }
            }
            foreach ($ids as $gid) {
                if (api_graph_change_device($gid, $targetHost) === false) {
                    throw new DataInputWorkerDenied('Access denied.');
                }
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'reapply-names') {
            foreach ($ids as $gid) {
                api_reapply_suggested_graph_title($gid);
                update_graph_title_cache($gid);
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'duplicate' || $operation === 'convert-to-template') {
            if ((int) read_config_option('grds_creation_method') !== 1) {
                throw new GraphRejected('Manual Graph duplication and template conversion are disabled.');
            }
            $titleFormat = trim((string) ($options['title_format'] ?? ''));
            if ($titleFormat === '') {
                throw new GraphRejected('Enter a title format.', 'title_format');
            }
            foreach ($ids as $gid) {
                if ($operation === 'duplicate') {
                    api_duplicate_graph($gid, 0, $titleFormat);
                } else {
                    graph_to_graph_template($gid, $titleFormat);
                }
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'apply-automation') {
            foreach ($ids as $gid) {
                automation_execute_graph_create_tree($gid);
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'place-on-report') {
            $reportId = (int) ($options['report_id'] ?? 0);
            $owner = db_fetch_cell_prepared('SELECT user_id FROM reports WHERE id = ?', [$reportId]);
            if ($owner === false || (int) $owner !== $command['actor']) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $timespan = (int) ($options['timespan'] ?? 7);
            $align = (int) ($options['align'] ?? 2);
            foreach ($ids as $gid) {
                if (!reports_add_graphs($reportId, $gid, $timespan, $align)) {
                    throw new GraphRejected('Unable to add Graphs to the selected Report.');
                }
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'place-on-tree') {
            $treeId = (int) ($options['tree_id'] ?? 0);
            $branchId = (int) ($options['tree_item_id'] ?? -1);
            if ($treeId < 1 || !api_tree_node_access($treeId, 'place_graph')) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            $treeRow = db_fetch_row_prepared('SELECT id, locked, modified_by FROM graph_tree WHERE id = ? FOR UPDATE', [$treeId]);
            if (!cacti_sizeof($treeRow)) {
                throw new DataInputWorkerDenied('Access denied.');
            }
            if ((int) ($treeRow['locked'] ?? 0) !== 0 && (int) ($treeRow['modified_by'] ?? 0) !== (int) $command['actor']) {
                throw new GraphRejected('Another user has locked this tree. Unlock it before placing graphs.', 'tree_id');
            }
            if ($branchId < 0 || ($branchId > 0 && !api_tree_is_header_branch($treeId, $branchId))) {
                throw new GraphRejected('The selected destination branch does not belong to the chosen Tree.', 'tree_item_id');
            }
            foreach ($ids as $gid) {
                $already = db_fetch_cell_prepared(
                    'SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND local_graph_id = ? FOR UPDATE',
                    [$treeId, $branchId, $gid]
                );
                if ($already === false || (int) $already < 1) {
                    $savedId = api_tree_item_save(0, $treeId, TREE_ITEM_TYPE_GRAPH, $branchId, '', $gid, 0, 0, 0, 0, false);
                    if ($savedId === false || (int) $savedId < 1) {
                        throw new RuntimeException('Graph tree placement could not be confirmed.');
                    }
                }
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids)];
        } elseif ($operation === 'create-aggregate' || $operation === 'create-aggregate-from-template') {
            $titleFormat = trim((string) ($options['title_format'] ?? ''));
            if ($titleFormat === '') {
                throw new GraphRejected('Enter a Graph title.', 'title_format');
            }
            $dsOut = [];
            $gtOut = '';
            if (!aggregate_get_data_sources($ids, $dsOut, $gtOut)) {
                throw new GraphRejected('Selected Graphs do not share compatible Data Sources for aggregation.');
            }
            $_POST = [
                'drp_action' => $operation === 'create-aggregate-from-template' ? '10' : '9',
                'title_format' => $titleFormat,
                'graph_template_id' => (string) ((int) $gtOut),
            ];
            if ($operation === 'create-aggregate-from-template') {
                $aggTmplId = (int) ($options['aggregate_template_id'] ?? 0);
                if ($aggTmplId < 1) {
                    throw new GraphRejected('Select an Aggregate Template.', 'aggregate_template_id');
                }
                $_POST['aggregate_template_id'] = (string) $aggTmplId;
            } else {
                $_POST['gprint_prefix'] = (string) ($options['gprint_prefix'] ?? '|host_description|');
                if (!empty($options['gprint_format'])) {
                    $_POST['gprint_format'] = 'on';
                }
                $_POST['aggregate_graph_type'] = (string) ((int) ($options['aggregate_graph_type'] ?? 0));
                $_POST['aggregate_total'] = (string) ((int) ($options['aggregate_total'] ?? 2));
                $_POST['aggregate_total_type'] = (string) ((int) ($options['aggregate_total_type'] ?? 1));
                $_POST['aggregate_total_prefix'] = (string) ($options['aggregate_total_prefix'] ?? 'Total');
                $_POST['aggregate_order_type'] = (string) ((int) ($options['aggregate_order_type'] ?? 1));
                foreach (db_fetch_assoc_prepared('SELECT id FROM graph_templates_item WHERE local_graph_id = 0 AND graph_template_id = ? ORDER BY sequence', [(int) $gtOut]) as $idx => $tmplItem) {
                    $num = $idx + 1;
                    $_POST['agg_color_' . $num] = '0';
                    $_POST['agg_total_' . $num] = 'on';
                }
            }
            $_REQUEST = $_POST;
            $createdLocalGraphId = 0;
            if (!api_aggregate_create_from_request($ids, $createdLocalGraphId) || $createdLocalGraphId < 1) {
                throw new RuntimeException('Aggregate graph creation could not be confirmed.');
            }
            $db->commit();
            $status = 'ok';
            $result = ['applied' => count($ids), 'aggregate_graph_id' => (int) $createdLocalGraphId];
        } else {
            throw new GraphRejected('Unsupported Graph action.');
        }
        // The old bulk action told the SNMP agent and plugins what it had done,
        // under its action codes. Aggregate creation left before doing so.
        $actionCode = [
            'delete' => '1', 'change-template' => '2', 'duplicate' => '3', 'convert-to-template' => '4',
            'change-device' => '5', 'reapply-names' => '6', 'apply-automation' => '8', 'place-on-report' => '11',
            'place-on-tree' => 'tr_' . (int) ($options['tree_id'] ?? 0),
        ][$operation] ?? null;
        if ($actionCode !== null) {
            snmpagent_graphs_action_bottom([$actionCode, $ids]);
            api_plugin_hook_function('graphs_action_bottom', [$actionCode, $ids]);
        }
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
} catch (GraphConflict $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'conflict';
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
echo GRAPH_EDITOR_MARKER . '=' . json_encode([
    'actor' => $envelope['actor'] ?? 0,
    'action' => $envelope['action'] ?? '',
    'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '',
    'status' => $status,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
