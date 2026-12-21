<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\Tree\TreeNodeAction;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/../lib/api_tree.php';
require_once __DIR__ . '/../lib/html_tree.php';
require_once __DIR__ . '/../lib/data_query.php';
require_once __DIR__ . '/worker-io.php';

const TREE_NODE_MARKER = 'KADUPUL_TREE_NODE_RESULT';

/**
 * @return list<int>
 */
function treeNodeWorkerIdList(string $raw, int $max): array
{
    if ($raw === '') {
        return [];
    }
    $ids = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $part) !== 1 || (int) $part > $max) {
            throw new InvalidArgumentException('Invalid filter list.');
        }
        $ids[] = (int) $part;
    }

    return array_values(array_unique($ids));
}

/**
 * @return array{html: string, items: list<array{node_id: string, id: int, label: string}>}
 */
function treeNodeWorkerAvailable(PDO $db, string $kind, string $filter, string $siteIdsRaw, string $hostIdsRaw): array
{
    $limit = (int) read_config_option('autocomplete_rows');
    if ($limit < 1 || $limit > 500) {
        $limit = 30;
    }
    $siteIds = treeNodeWorkerIdList($siteIdsRaw, 4294967295);
    $hostIds = treeNodeWorkerIdList($hostIdsRaw, 16777215);
    $html = '';
    $items = [];

    if ($kind === 'sites') {
        $params = [];
        $where = '';
        if ($filter !== '') {
            $pattern = '%' . db_like_escape($filter) . '%';
            $where = 'WHERE name LIKE ? OR city LIKE ? OR state LIKE ? OR country LIKE ?';
            $params = [$pattern, $pattern, $pattern, $pattern];
        }
        $stmt = $db->prepare("SELECT id, name FROM sites $where ORDER BY name LIMIT " . $limit);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $site) {
            $id = (int) $site['id'];
            $name = (string) $site['name'];
            $nodeId = 'tsite:' . $id;
            $html .= "<ul><li id='" . $nodeId . "' data-jstree='{ \"type\" : \"site\"}'>" . html_escape($name) . "</li></ul>\n";
            $items[] = ['node_id' => $nodeId, 'id' => $id, 'label' => $name];
        }

        return ['html' => $html, 'items' => $items];
    }

    if ($kind === 'hosts') {
        $sqlWhere = '';
        if ($filter !== '') {
            $quoted = db_qstr('%' . db_like_escape($filter) . '%');
            $sqlWhere .= "(h.hostname LIKE $quoted OR h.description LIKE $quoted)";
        }
        if ($siteIds !== []) {
            $sqlWhere .= ($sqlWhere !== '' ? ' AND ' : '') . 'h.site_id IN (' . implode(',', $siteIds) . ')';
        }
        $hosts = get_allowed_devices($sqlWhere, 'description', $limit);
        if (is_array($hosts)) {
            foreach ($hosts as $host) {
                $id = (int) ($host['id'] ?? 0);
                if ($id < 1) {
                    continue;
                }
                $description = (string) ($host['description'] ?? '');
                $hostname = (string) ($host['hostname'] ?? '');
                $nodeId = 'thost:' . $id;
                $label = $description . ' (' . $hostname . ')';
                $html .= "<ul><li id='" . $nodeId . "' data-jstree='{ \"type\" : \"device\"}'>" . html_escape($description) . ' (' . html_escape($hostname) . ")</li></ul>\n";
                $items[] = ['node_id' => $nodeId, 'id' => $id, 'label' => $label];
            }
        }

        return ['html' => $html, 'items' => $items];
    }

    if ($kind === 'graphs') {
        $conditions = ['gtg.local_graph_id > 0'];
        $params = [];
        if ($filter !== '') {
            $pattern = '%' . db_like_escape($filter) . '%';
            $conditions[] = '(gtg.title_cache LIKE ? OR gt.name LIKE ?)';
            $params[] = $pattern;
            $params[] = $pattern;
        }
        if ($siteIds !== []) {
            $conditions[] = 'h.site_id IN (' . implode(',', $siteIds) . ')';
        }
        if ($hostIds !== []) {
            $conditions[] = 'gl.host_id IN (' . implode(',', $hostIds) . ')';
        }
        $stmt = $db->prepare('SELECT gtg.local_graph_id AS id, gtg.title_cache AS title
            FROM graph_templates_graph AS gtg
            LEFT JOIN graph_templates AS gt ON gt.id = gtg.graph_template_id
            LEFT JOIN graph_local AS gl ON gtg.local_graph_id = gl.id
            LEFT JOIN host AS h ON gl.host_id = h.id
            WHERE ' . implode(' AND ', $conditions) . '
            ORDER BY gtg.title_cache
            LIMIT ' . ($limit * 4));
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $graph) {
            $id = (int) $graph['id'];
            if ($id < 1 || !is_graph_allowed($id)) {
                continue;
            }
            $title = (string) $graph['title'];
            $nodeId = 'tgraph:' . $id;
            $html .= "<ul><li id='" . $nodeId . "' data-jstree='{ \"type\": \"graph\" }'>" . html_escape($title) . '</li></ul>';
            $items[] = ['node_id' => $nodeId, 'id' => $id, 'label' => $title];
            if (count($items) >= $limit) {
                break;
            }
        }

        return ['html' => $html, 'items' => $items];
    }

    throw new InvalidArgumentException('Invalid available resource kind.');
}

/**
 * @return list<array{id: string, node_id: string, parent: string, position: int, kind: string, label: string, sort_type: string, host_grouping: string, depth: int}>
 */
function treeNodeWorkerItems(PDO $db, int $treeId): array
{
    $stmt = $db->prepare('SELECT gti.id, gti.parent, gti.position, gti.title, gti.local_graph_id, gti.host_id, gti.site_id,
            gti.host_grouping_type, gti.sort_children_type,
            h.description AS host_description, h.hostname AS host_hostname,
            s.name AS site_name,
            gtg.title_cache AS graph_title
        FROM graph_tree_items AS gti
        LEFT JOIN host AS h ON h.id = gti.host_id
        LEFT JOIN sites AS s ON s.id = gti.site_id
        LEFT JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gti.local_graph_id AND gti.local_graph_id > 0
        WHERE gti.graph_tree_id = ?
        ORDER BY gti.parent, gti.position, gti.id');
    $stmt->execute([$treeId]);
    $byParent = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $parent = (string) ($row['parent'] ?? '0');
        $byParent[$parent][] = $row;
    }
    $items = [];
    $visited = [];
    $walk = static function (string $parent, int $depth) use (&$walk, &$items, &$visited, $byParent): void {
        foreach ($byParent[$parent] ?? [] as $row) {
            $id = (string) $row['id'];
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $hostId = (int) $row['host_id'];
            $siteId = (int) $row['site_id'];
            $graphId = (int) $row['local_graph_id'];
            [$kind, $suffix, $label] = match (true) {
                $hostId > 0 => ['device', '_thost:' . $hostId, trim((string) ($row['host_description'] ?? '')) !== ''
                    ? (string) $row['host_description'] . ' (' . (string) ($row['host_hostname'] ?? '') . ')'
                    : 'Device #' . $hostId],
                $siteId > 0 => ['site', '_tsite:' . $siteId, trim((string) ($row['site_name'] ?? '')) !== ''
                    ? (string) $row['site_name']
                    : 'Site #' . $siteId],
                $graphId > 0 => ['graph', '_tgraph:' . $graphId, trim((string) ($row['graph_title'] ?? '')) !== ''
                    ? (string) $row['graph_title']
                    : 'Graph #' . $graphId],
                default => ['branch', '', (string) $row['title']],
            };
            $sortCode = (int) $row['sort_children_type'];
            $sortType = match ($sortCode) {
                TREE_ORDERING_NONE => 'manual',
                TREE_ORDERING_ALPHABETIC => 'alpha',
                TREE_ORDERING_NATURAL => 'natural',
                TREE_ORDERING_NUMERIC => 'numeric',
                default => 'inherit',
            };
            $hostGrouping = (int) $row['host_grouping_type'] === HOST_GROUPING_DATA_QUERY_INDEX ? 'hsdq' : 'hsgt';
            $items[] = [
                'id' => $id,
                'node_id' => 'tbranch:' . $id . $suffix,
                'parent' => $parent === '0' ? '#' : 'tbranch:' . $parent,
                'position' => (int) $row['position'],
                'kind' => $kind,
                'label' => $label,
                'sort_type' => $sortType,
                'host_grouping' => $hostGrouping,
                'depth' => $depth,
            ];
            if ($kind === 'branch') {
                $walk($id, $depth + 1);
            }
        }
    };
    $walk('0', 0);

    return $items;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > 65535
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, ['perform', 'items', 'available'], true)
        || !is_array($command['payload'] ?? null)) {
        throw new InvalidArgumentException('Invalid command.');
    }
    $db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
    if (!$db instanceof PDO) {
        throw new RuntimeException('Database unavailable.');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $actor = $command['actor'];
    $action = $command['action'];
    $treeId = $command['id'];
    $payload = $command['payload'];

    $nodeAction = null;
    $writes = false;
    if ($action === 'perform') {
        $nodeAction = is_string($payload['node_action'] ?? null) ? TreeNodeAction::tryFrom($payload['node_action']) : null;
        if ($nodeAction === null) {
            throw new InvalidArgumentException('Invalid tree node action.');
        }
        $writes = $nodeAction->writes();
    }
    if ($writes && (int) ($config['poller_id'] ?? 0) !== 1) {
        throw new RuntimeException('Primary database required.');
    }

    $_SESSION['sess_user_id'] = $actor;
    $db->beginTransaction();
    dataInputWorkerAuthorize($db, $actor, [8, 4]);
    if ($treeId > 0 && !is_tree_allowed($treeId)) {
        throw new DataInputWorkerDenied();
    }

    if ($action === 'available') {
        $kind = is_string($payload['kind'] ?? null) ? $payload['kind'] : '';
        $filter = is_string($payload['filter'] ?? null) ? $payload['filter'] : '';
        $siteIds = is_string($payload['site_id'] ?? null) ? $payload['site_id'] : '';
        $hostIds = is_string($payload['host_id'] ?? null) ? $payload['host_id'] : '';
        $result = treeNodeWorkerAvailable($db, $kind, $filter, $siteIds, $hostIds);
        $db->commit();
        $status = 'ok';
    } elseif ($action === 'items') {
        $result = ['items' => treeNodeWorkerItems($db, $treeId)];
        $db->commit();
        $status = 'ok';
    } else {
        assert($nodeAction instanceof TreeNodeAction);
        $nodeId = is_string($payload['node_id'] ?? null) ? $payload['node_id'] : '';
        $parent = is_string($payload['parent'] ?? null) ? $payload['parent'] : '#';
        $position = is_int($payload['position'] ?? null) ? $payload['position'] : 0;
        $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';
        $type = is_string($payload['type'] ?? null) ? $payload['type'] : '';

        if ($writes) {
            $lockQuery = $db->prepare('SELECT user_id, locked, modified_by FROM graph_tree WHERE id = ? FOR UPDATE');
            $lockQuery->execute([$treeId]);
            $lockedRow = $lockQuery->fetch(PDO::FETCH_ASSOC);
            $isAdmin = false;
            try {
                dataInputWorkerAuthorize($db, $actor, [8, 1]);
                $isAdmin = true;
            } catch (DataInputWorkerDenied) {
                $isAdmin = false;
            }
            if (!is_array($lockedRow) || (int) $lockedRow['locked'] !== 1 || (int) $lockedRow['modified_by'] !== $actor
                || ((int) $lockedRow['user_id'] !== $actor && !$isAdmin)) {
                throw new DataInputWorkerDenied();
            }

            $parsedNode = $nodeId === '#' ? ['leaf_id' => 0, 'host' => 0, 'graph' => 0, 'site' => 0] : api_tree_parse_node_data($nodeId);
            $parsedParent = $parent === '#' ? ['leaf_id' => 0] : api_tree_parse_node_data($parent);

            if ($nodeAction === TreeNodeAction::Copy) {
                if (!api_tree_branch_in_tree($treeId, $parsedParent['leaf_id']) || !api_tree_branch_in_tree($treeId, $parsedNode['leaf_id'])) {
                    throw new DataInputWorkerDenied();
                }
                if (!api_tree_is_header_branch($treeId, $parsedParent['leaf_id'])) {
                    throw new InvalidArgumentException('Invalid destination branch.');
                }
                if ((int) $parsedNode['host'] > 0) {
                    if (!is_device_allowed((int) $parsedNode['host'])) {
                        throw new DataInputWorkerDenied();
                    }
                    $hostStmt = $db->prepare("SELECT id FROM host WHERE id = ? AND COALESCE(deleted, '') = ''");
                    $hostStmt->execute([(int) $parsedNode['host']]);
                    if ($hostStmt->fetchColumn() === false) {
                        throw new InvalidArgumentException('Selected device does not exist.');
                    }
                } elseif ((int) $parsedNode['graph'] > 0) {
                    if (!is_graph_allowed((int) $parsedNode['graph'])) {
                        throw new DataInputWorkerDenied();
                    }
                    $graphStmt = $db->prepare('SELECT id FROM graph_local WHERE id = ?');
                    $graphStmt->execute([(int) $parsedNode['graph']]);
                    if ($graphStmt->fetchColumn() === false) {
                        throw new InvalidArgumentException('Selected graph does not exist.');
                    }
                } elseif ((int) $parsedNode['site'] > 0) {
                    $siteStmt = $db->prepare('SELECT id FROM sites WHERE id = ?');
                    $siteStmt->execute([(int) $parsedNode['site']]);
                    if ($siteStmt->fetchColumn() === false) {
                        throw new InvalidArgumentException('Selected site does not exist.');
                    }
                } else {
                    throw new InvalidArgumentException('Invalid tree node identifier.');
                }
            } elseif ($nodeAction === TreeNodeAction::Create) {
                if (!api_tree_branch_in_tree($treeId, $parsedNode['leaf_id'])) {
                    throw new DataInputWorkerDenied();
                }
                if (!api_tree_is_header_branch($treeId, $parsedNode['leaf_id'])) {
                    throw new InvalidArgumentException('Invalid destination branch.');
                }
            } elseif ($nodeAction === TreeNodeAction::Move) {
                if ((int) $parsedNode['leaf_id'] < 1 || !api_tree_branch_in_tree($treeId, $parsedNode['leaf_id'])
                    || !api_tree_branch_in_tree($treeId, $parsedParent['leaf_id'])) {
                    throw new DataInputWorkerDenied();
                }
                if (!api_tree_is_header_branch($treeId, $parsedParent['leaf_id'])
                    || api_tree_creates_cycle($treeId, (int) $parsedNode['leaf_id'], (int) $parsedParent['leaf_id'])) {
                    throw new InvalidArgumentException('Invalid destination branch.');
                }
            } elseif ($nodeAction === TreeNodeAction::Rename) {
                if (trim($text) === '') {
                    throw new InvalidArgumentException('Enter a valid branch title.');
                }
                if ((int) $parsedNode['leaf_id'] < 1 || !api_tree_branch_in_tree($treeId, $parsedNode['leaf_id'])) {
                    throw new DataInputWorkerDenied();
                }
                if ((int) $parsedNode['host'] > 0 || (int) $parsedNode['graph'] > 0 || (int) $parsedNode['site'] > 0) {
                    throw new InvalidArgumentException('Invalid tree branch.');
                }
            }
        }

        if ($nodeAction->namesBranchOnly()) {
            set_request_var('nodeid', $nodeId);
            if ($writes) {
                set_request_var('type', $type);
            }
        }
        ob_start();
        try {
            match ($nodeAction) {
                TreeNodeAction::Children => api_tree_get_node($treeId, $nodeId),
                TreeNodeAction::Copy => api_tree_copy_node($treeId, $nodeId, $parent, $position),
                TreeNodeAction::Create => api_tree_create_node($treeId, $nodeId, $position, $text),
                TreeNodeAction::Delete => api_tree_delete_node($treeId, $nodeId),
                TreeNodeAction::Move => api_tree_move_node($treeId, $nodeId, $parent, $position),
                TreeNodeAction::Rename => api_tree_rename_node($treeId, $nodeId, $text),
                TreeNodeAction::HostGrouping => get_host_sort_type(),
                TreeNodeAction::SetHostGrouping => set_host_sort_type(),
                TreeNodeAction::BranchOrder => get_branch_sort_type(),
                TreeNodeAction::SetBranchOrder => set_branch_sort_type(),
            };
            $body = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if ($writes) {
            if ($nodeAction === TreeNodeAction::Copy) {
                $copiedOk = str_starts_with($body, 'tbranch:');
                if (!$copiedOk && $body !== '') {
                    $decoded = json_decode($body, true);
                    $copiedOk = is_array($decoded) && is_string($decoded['id'] ?? null) && str_starts_with($decoded['id'], 'tbranch:');
                }
                if (!$copiedOk) {
                    throw new RuntimeException('Tree node copy was not confirmed.');
                }
            } elseif ($nodeAction === TreeNodeAction::Create) {
                $decoded = $body !== '' ? json_decode($body, true) : null;
                if (!is_array($decoded) || !is_string($decoded['id'] ?? null) || !str_starts_with($decoded['id'], 'tbranch:')) {
                    throw new RuntimeException('Tree branch creation was not confirmed.');
                }
            } elseif ($nodeAction === TreeNodeAction::Rename) {
                $decoded = $body !== '' ? json_decode($body, true) : null;
                if (!is_array($decoded) || ($decoded['result'] ?? null) !== 'true') {
                    throw new RuntimeException('Tree branch rename was not confirmed.');
                }
            } elseif ($nodeAction === TreeNodeAction::Move) {
                $movedParent = $db->prepare('SELECT parent FROM graph_tree_items WHERE id = ? AND graph_tree_id = ?');
                $movedParent->execute([(int) $parsedNode['leaf_id'], $treeId]);
                $actualParent = $movedParent->fetchColumn();
                if ($actualParent === false || (int) $actualParent !== (int) $parsedParent['leaf_id']) {
                    throw new RuntimeException('Tree node move was not confirmed.');
                }
            }
        }
        $db->commit();
        $result = ['body' => $body];
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'denied';
    $result = ['unauthenticated' => false];
} catch (InvalidArgumentException $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = 'invalid';
    $result = ['message' => $error->getMessage()];
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    cacti_log('ERROR: Tree node worker failed: ' . $error::class, false, 'WEBLOG');
}
if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
$envelope = is_array($command) ? $command : [];
echo TREE_NODE_MARKER . '=' . json_encode([
    'status' => $status,
    'actor' => $envelope['actor'] ?? null,
    'action' => $envelope['action'] ?? null,
    'request_id' => $envelope['id'] ?? null,
    'nonce' => $envelope['nonce'] ?? null,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
