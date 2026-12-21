<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionAssociations;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionMutation;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionRealms;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const USER_GROUP_MARKER = 'KADUPUL_USER_GROUP_RESULT';

require_once __DIR__ . '/worker-io.php';

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 131_072, 16);
} catch (Throwable) {
    echo USER_GROUP_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

$allowedActions = ['find', 'save_general', 'save_realms', 'save_settings', 'update_policy', 'change_permissions', 'select', 'apply'];
if (!is_array($command)
    || !is_int($command['actor'] ?? null)
    || $command['actor'] < 1
    || !is_string($command['action'] ?? null)
    || !in_array($command['action'], $allowedActions, true)
    || !is_array($command['payload'] ?? null)) {
    echo USER_GROUP_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

$useMain = ($command['database'] ?? 'web') === 'main';
if ($useMain) {
    define('KADUPUL_WORKER_USE_REMOTE_MAIN_DB', true);
}
define('KADUPUL_USER_GROUP_ADMIN_LIBRARY_ONLY', true);

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/user_group_admin.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php';

if ($useMain && isset($rdatabase_hostname) && $rdatabase_hostname !== '' && ($config['poller_id'] ?? 1) > 1) {
    if (($config['connection'] ?? 'online') !== 'online') {
        \Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...));
        echo USER_GROUP_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
        exit(1);
    }
    $remote = is_object($remote_db_cnn_id ?? null)
        ? $remote_db_cnn_id
        : db_connect_real(
            $rdatabase_hostname,
            $rdatabase_username,
            $rdatabase_password,
            $rdatabase_default,
            $rdatabase_type,
            $rdatabase_port,
            $rdatabase_retries ?? 2,
            $rdatabase_ssl,
            $rdatabase_ssl_key,
            $rdatabase_ssl_cert,
            $rdatabase_ssl_ca,
        );
    if (!is_object($remote)) {
        \Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...));
        echo USER_GROUP_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
        exit(1);
    }
    $database_default = $rdatabase_default;
    $database_hostname = $rdatabase_hostname;
    $database_username = $rdatabase_username;
    $database_password = $rdatabase_password;
    $database_port = $rdatabase_port;
    $database_ssl = $rdatabase_ssl;
    $database_ssl_key = $rdatabase_ssl_key;
    $database_ssl_cert = $rdatabase_ssl_cert;
    $database_ssl_ca = $rdatabase_ssl_ca;
    $database_sessions["$database_hostname:$database_port:$database_default"] = $remote;
}

/** @param array<string, mixed> $row */
function kadupul_user_group_revision(array $row): string
{
    $gid = (int) ($row['id'] ?? 0);
    $realms = array_column(db_fetch_assoc_prepared('SELECT realm_id FROM user_auth_group_realm WHERE group_id = ? ORDER BY realm_id', [$gid]), 'realm_id');
    $members = array_column(db_fetch_assoc_prepared('SELECT user_id FROM user_auth_group_members WHERE group_id = ? ORDER BY user_id', [$gid]), 'user_id');
    $perms = db_fetch_assoc_prepared('SELECT item_id, type FROM user_auth_group_perms WHERE group_id = ? ORDER BY type, item_id', [$gid]);

    $snapshot = [
        'id' => $gid,
        'name' => (string) ($row['name'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'enabled' => (string) ($row['enabled'] ?? ''),
        'graph_settings' => (string) ($row['graph_settings'] ?? ''),
        'show_tree' => (string) ($row['show_tree'] ?? '1'),
        'show_list' => (string) ($row['show_list'] ?? '1'),
        'show_preview' => (string) ($row['show_preview'] ?? '1'),
        'login_opts' => (int) ($row['login_opts'] ?? 1),
        'policy_graphs' => (int) ($row['policy_graphs'] ?? 1),
        'policy_trees' => (int) ($row['policy_trees'] ?? 1),
        'policy_hosts' => (int) ($row['policy_hosts'] ?? 1),
        'policy_graph_templates' => (int) ($row['policy_graph_templates'] ?? 1),
        'realms' => $realms,
        'members' => $members,
        'perms' => $perms,
    ];

    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
}

$actorId = $command['actor'];
$payload = $command['payload'];
$_SESSION['sess_user_id'] = $actorId;

$status = 'failed';
$result = [];

try {
    $actorRow = db_fetch_row_prepared('SELECT id, enabled, locked FROM user_auth WHERE id = ?', [$actorId]);
    $directRealm1 = db_fetch_cell_prepared('SELECT 1 FROM user_auth_realm WHERE user_id = ? AND realm_id = 1', [$actorId]);
    if (!cacti_sizeof($actorRow)
        || ($actorRow['enabled'] ?? '') !== 'on'
        || ($actorRow['locked'] ?? '') === 'on'
        || !$directRealm1
        || !is_realm_allowed(8, $actorId)) {
        throw new RuntimeException('Access denied.');
    }

    if ($command['action'] === 'find') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $requestedTab = is_string($payload['tab'] ?? null) && in_array($payload['tab'], UserGroupEdit::TABS, true)
            ? $payload['tab']
            : 'general';
        $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
        $search = is_string($filters['filter'] ?? null) ? trim($filters['filter']) : '';
        $page = is_int($filters['page'] ?? null) && $filters['page'] >= 1 ? $filters['page'] : 1;
        $associatedOnly = ($filters['associated'] ?? '') === 'true';
        $limit = 30;
        $offset = ($page - 1) * $limit;

        if ($id === 0) {
            $status = 'ok';
            $result = [
                'id' => 0,
                'current_tab' => 'general',
                'name' => '',
                'description' => '',
                'enabled' => true,
                'graph_settings' => true,
                'show_tree' => '1',
                'show_list' => '1',
                'show_preview' => '1',
                'login_opts' => 1,
                'revision' => '',
                'realm_sections' => [],
                'permission_items' => [],
                'has_next_items' => false,
                'policy_column' => '',
                'policy_value' => 1,
                'setting_sections' => [],
            ];
        } else {
            $row = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
            if (!cacti_sizeof($row)) {
                throw new UserGroupNotFound('User Group not found.');
            }

            $revision = kadupul_user_group_revision($row);

            $realmSections = [];
            if ($requestedTab === 'realms') {
                $user_auth_realms = $GLOBALS['user_auth_realms'] ?? null;
                $user_auth_roles = $GLOBALS['user_auth_roles'] ?? null;
                $selectedRealms = PermissionRealms::selected(true, $id);
                $categorized = [];
                if (is_array($user_auth_roles ?? null) && is_array($user_auth_realms ?? null)) {
                    foreach ($user_auth_roles as $roleName => $roleRealmIds) {
                        if (!is_string($roleName) || !is_array($roleRealmIds)) {
                            continue;
                        }
                        $items = [];
                        foreach ($roleRealmIds as $rid) {
                            $ridInt = (int) $rid;
                            if ($ridInt === 1) {
                                // Direct UsersGroups (realm 1) is never granted via group membership.
                                $categorized[1] = true;
                                continue;
                            }
                            if (isset($user_auth_realms[$ridInt])) {
                                $categorized[$ridInt] = true;
                                $items[] = [
                                    'id' => $ridInt,
                                    'label' => (string) $user_auth_realms[$ridInt],
                                    'checked' => isset($selectedRealms[$ridInt]) || isset($selectedRealms[(string) $ridInt]),
                                ];
                            }
                        }
                        if ($items !== []) {
                            $realmSections[] = ['title' => $roleName, 'items' => $items];
                        }
                    }
                    $otherItems = [];
                    foreach ($user_auth_realms as $rid => $rLabel) {
                        $ridInt = (int) $rid;
                        if ($ridInt !== 1 && !isset($categorized[$ridInt])) {
                            $otherItems[] = [
                                'id' => $ridInt,
                                'label' => (string) $rLabel,
                                'checked' => isset($selectedRealms[$ridInt]) || isset($selectedRealms[(string) $ridInt]),
                            ];
                        }
                    }
                    if ($otherItems !== []) {
                        $realmSections[] = ['title' => __('Other Realms'), 'items' => $otherItems];
                    }
                }
            }

            $permissionItems = [];
            $hasNextItems = false;
            $policyColumn = '';
            $policyValue = 1;

            if ($requestedTab === 'members') {
                $params = [$id];
                $where = 'WHERE 1 = 1';
                if ($search !== '') {
                    $where .= ' AND (u.username LIKE ? OR u.full_name LIKE ?)';
                    $params[] = '%' . $search . '%';
                    $params[] = '%' . $search . '%';
                }
                if ($associatedOnly) {
                    $where .= ' AND m.group_id IS NOT NULL';
                }
                $rows = db_fetch_assoc_prepared(
                    "SELECT u.id, u.username, u.full_name, m.group_id AS member_group
                     FROM user_auth AS u
                     LEFT JOIN user_auth_group_members AS m ON m.user_id = u.id AND m.group_id = ?
                     $where
                     ORDER BY u.username, u.id
                     LIMIT " . ($limit + 1) . ' OFFSET ' . $offset,
                    $params,
                );
                if (count($rows) > $limit) {
                    $hasNextItems = true;
                    $rows = array_slice($rows, 0, $limit);
                }
                foreach ($rows as $ur) {
                    $permissionItems[] = [
                        'id' => (int) $ur['id'],
                        'name' => (string) ($ur['username'] ?? ''),
                        'detail' => (string) ($ur['full_name'] ?? ''),
                        'associated' => $ur['member_group'] !== null,
                        'effective' => $ur['member_group'] !== null ? __('Member') : __('Non-Member'),
                    ];
                }
            } elseif (in_array($requestedTab, ['permsg', 'permsd', 'permste', 'permstr'], true)) {
                [$permType, $policyColumn] = match ($requestedTab) {
                    'permsg' => [1, 'policy_graphs'],
                    'permstr' => [2, 'policy_trees'],
                    'permsd' => [3, 'policy_hosts'],
                    'permste' => [4, 'policy_graph_templates'],
                };
                $policyValue = (int) ($row[$policyColumn] ?? 1);
                $params = [$id, $permType];
                if ($requestedTab === 'permsg') {
                    $where = 'WHERE gtg.local_graph_id > 0';
                    if ($search !== '') {
                        $where .= ' AND gtg.title_cache LIKE ?';
                        $params[] = '%' . $search . '%';
                    }
                    if ($associatedOnly) {
                        $where .= ' AND p.item_id IS NOT NULL';
                    }
                    $sql = "SELECT gtg.local_graph_id AS id, gtg.title_cache AS name, COALESCE(gt.name, '') AS detail, p.item_id AS exception_id
                            FROM graph_templates_graph AS gtg
                            INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
                            LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id
                            LEFT JOIN user_auth_group_perms AS p ON p.group_id = ? AND p.type = ? AND p.item_id = gtg.local_graph_id
                            $where
                            ORDER BY gtg.title_cache, gtg.local_graph_id
                            LIMIT " . ($limit + 1) . ' OFFSET ' . $offset;
                } elseif ($requestedTab === 'permsd') {
                    $where = "WHERE h.deleted = ''";
                    if ($search !== '') {
                        $where .= ' AND (h.description LIKE ? OR h.hostname LIKE ?)';
                        $params[] = '%' . $search . '%';
                        $params[] = '%' . $search . '%';
                    }
                    if ($associatedOnly) {
                        $where .= ' AND p.item_id IS NOT NULL';
                    }
                    $sql = "SELECT h.id, h.description AS name, h.hostname AS detail, p.item_id AS exception_id
                            FROM host AS h
                            LEFT JOIN user_auth_group_perms AS p ON p.group_id = ? AND p.type = ? AND p.item_id = h.id
                            $where
                            ORDER BY h.description, h.id
                            LIMIT " . ($limit + 1) . ' OFFSET ' . $offset;
                } elseif ($requestedTab === 'permste') {
                    $where = 'WHERE 1 = 1';
                    if ($search !== '') {
                        $where .= ' AND gt.name LIKE ?';
                        $params[] = '%' . $search . '%';
                    }
                    if ($associatedOnly) {
                        $where .= ' AND p.item_id IS NOT NULL';
                    }
                    $sql = "SELECT gt.id, gt.name, '' AS detail, p.item_id AS exception_id
                            FROM graph_templates AS gt
                            LEFT JOIN user_auth_group_perms AS p ON p.group_id = ? AND p.type = ? AND p.item_id = gt.id
                            $where
                            ORDER BY gt.name, gt.id
                            LIMIT " . ($limit + 1) . ' OFFSET ' . $offset;
                } else {
                    $where = 'WHERE 1 = 1';
                    if ($search !== '') {
                        $where .= ' AND tr.name LIKE ?';
                        $params[] = '%' . $search . '%';
                    }
                    if ($associatedOnly) {
                        $where .= ' AND p.item_id IS NOT NULL';
                    }
                    $sql = "SELECT tr.id, tr.name, '' AS detail, p.item_id AS exception_id
                            FROM graph_tree AS tr
                            LEFT JOIN user_auth_group_perms AS p ON p.group_id = ? AND p.type = ? AND p.item_id = tr.id
                            $where
                            ORDER BY tr.name, tr.id
                            LIMIT " . ($limit + 1) . ' OFFSET ' . $offset;
                }

                $rows = db_fetch_assoc_prepared($sql, $params);
                if (count($rows) > $limit) {
                    $hasNextItems = true;
                    $rows = array_slice($rows, 0, $limit);
                }
                $graphAccess = [];
                if ($requestedTab === 'permsg') {
                    require_once __DIR__ . '/worker-graph-access.php';
                    $graphAccess = \Kadupul\LegacyWorker\group_graph_access($id, array_map(static fn(array $pr): int => (int) $pr['id'], $rows));
                }
                foreach ($rows as $pr) {
                    $hasException = $pr['exception_id'] !== null;
                    $granted = $policyValue === 1 ? !$hasException : $hasException;
                    $access = $requestedTab === 'permsg'
                        ? $graphAccess[(int) $pr['id']] ?? ['effective' => __('Unknown'), 'reason' => '']
                        : ['effective' => $granted ? __('Granted') : __('Restricted'), 'reason' => ''];
                    $permissionItems[] = [
                        'id' => (int) $pr['id'],
                        'name' => (string) ($pr['name'] ?? ''),
                        'detail' => (string) ($pr['detail'] ?? ''),
                        'associated' => $hasException,
                        'effective' => $access['effective'],
                        'reason' => $access['reason'],
                    ];
                }
            }

            $settingSections = [];
            if ($requestedTab === 'settings') {
                $settings_user = $GLOBALS['settings_user'] ?? null;
                $tabs_graphs = $GLOBALS['tabs_graphs'] ?? null;
                $fontMethod = (int) read_config_option('font_method');
                $stored = [];
                foreach (db_fetch_assoc_prepared('SELECT name, value FROM settings_user_group WHERE group_id = ?', [$id]) as $sr) {
                    if (is_string($sr['name'] ?? null)) {
                        $stored[$sr['name']] = (string) ($sr['value'] ?? '');
                    }
                }
                if (is_array($settings_user ?? null)) {
                    foreach ($settings_user as $secKey => $secFields) {
                        if (!is_string($secKey) || !is_array($secFields)) {
                            continue;
                        }
                        if ($secKey === 'fonts' && $fontMethod === 1) {
                            continue;
                        }
                        $fieldsOut = [];
                        foreach ($secFields as $fName => $fDef) {
                            if (!is_string($fName) || $fName === 'auth_credential_generation' || !is_array($fDef)) {
                                continue;
                            }
                            $method = is_string($fDef['method'] ?? null) ? $fDef['method'] : 'textbox';
                            if (in_array($method, ['spacer', 'hidden', 'textbox_password'], true)) {
                                continue;
                            }
                            $defaultVal = is_scalar($fDef['default'] ?? null) ? (string) $fDef['default'] : '';
                            $curVal = $stored[$fName] ?? $defaultVal;
                            $kind = 'text';
                            $choices = [];
                            $items = [];
                            if ($method === 'checkbox') {
                                $kind = 'checkbox';
                            } elseif ($method === 'checkbox_group' && is_array($fDef['items'] ?? null)) {
                                $kind = 'checkbox_group';
                                foreach ($fDef['items'] as $subName => $subDef) {
                                    if (!is_string($subName) || !is_array($subDef)) {
                                        continue;
                                    }
                                    $subDefault = is_scalar($subDef['default'] ?? null) ? (string) $subDef['default'] : '';
                                    $subVal = $stored[$subName] ?? $subDefault;
                                    $items[] = [
                                        'name' => $subName,
                                        'label' => is_scalar($subDef['friendly_name'] ?? null) ? (string) $subDef['friendly_name'] : $subName,
                                        'checked' => $subVal === 'on',
                                    ];
                                }
                            } elseif ($method === 'drop_array' && is_array($fDef['array'] ?? null)) {
                                $kind = 'select';
                                if (isset($fDef['none_value']) && is_scalar($fDef['none_value'])) {
                                    $choices['0'] = (string) $fDef['none_value'];
                                }
                                foreach ($fDef['array'] as $ck => $cv) {
                                    if (is_scalar($cv)) {
                                        $choices[(string) $ck] = (string) $cv;
                                    }
                                }
                            } elseif ($method === 'drop_language') {
                                $kind = 'select';
                                foreach (get_installed_locales() as $lk => $lv) {
                                    if (is_scalar($lv)) {
                                        $choices[(string) $lk] = (string) $lv;
                                    }
                                }
                            } elseif ($method === 'drop_sql' && is_string($fDef['sql'] ?? null) && $fDef['sql'] !== '') {
                                $kind = 'select';
                                if (isset($fDef['none_value']) && is_scalar($fDef['none_value'])) {
                                    $choices['0'] = (string) $fDef['none_value'];
                                }
                                foreach (db_fetch_assoc($fDef['sql']) as $optRow) {
                                    if (isset($optRow['id'], $optRow['name']) && is_scalar($optRow['id']) && is_scalar($optRow['name'])) {
                                        $choices[(string) $optRow['id']] = (string) $optRow['name'];
                                    }
                                }
                            } elseif ($method === 'drop_color') {
                                $kind = 'select';
                                $choices['0'] = __('None');
                                foreach (db_fetch_assoc('SELECT id, name, hex FROM colors ORDER BY hex') as $cRow) {
                                    $cLabel = trim((string) ($cRow['name'] ?? '')) !== ''
                                        ? (string) $cRow['name'] . ' (#' . (string) $cRow['hex'] . ')'
                                        : '#' . (string) ($cRow['hex'] ?? '');
                                    $choices[(string) $cRow['id']] = $cLabel;
                                }
                            } elseif ($method !== 'textbox') {
                                continue;
                            }
                            $fieldsOut[] = [
                                'name' => $fName,
                                'label' => is_scalar($fDef['friendly_name'] ?? null) ? (string) $fDef['friendly_name'] : $fName,
                                'kind' => $kind,
                                'value' => $curVal,
                                'max_length' => is_numeric($fDef['max_length'] ?? null) && (int) $fDef['max_length'] > 0 ? (int) $fDef['max_length'] : 255,
                                'choices' => $choices,
                                'items' => $items,
                            ];
                        }
                        if ($fieldsOut !== []) {
                            $secTitle = is_array($tabs_graphs ?? null) && is_scalar($tabs_graphs[$secKey] ?? null)
                                ? (string) $tabs_graphs[$secKey]
                                : ucfirst($secKey);
                            $settingSections[] = ['key' => $secKey, 'title' => $secTitle, 'fields' => $fieldsOut];
                        }
                    }
                }
            }

            $showTree = in_array((string) ($row['show_tree'] ?? '1'), ['1', '2', '3'], true) ? (string) $row['show_tree'] : '1';
            $showList = in_array((string) ($row['show_list'] ?? '1'), ['1', '2', '3'], true) ? (string) $row['show_list'] : '1';
            $showPreview = in_array((string) ($row['show_preview'] ?? '1'), ['1', '2', '3'], true) ? (string) $row['show_preview'] : '1';

            $status = 'ok';
            $result = [
                'id' => $id,
                'current_tab' => $requestedTab,
                'name' => (string) ($row['name'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'enabled' => ($row['enabled'] ?? '') === 'on',
                'graph_settings' => ($row['graph_settings'] ?? '') === 'on',
                'show_tree' => $showTree,
                'show_list' => $showList,
                'show_preview' => $showPreview,
                'login_opts' => (int) ($row['login_opts'] ?? 1),
                'revision' => $revision,
                'realm_sections' => $realmSections,
                'permission_items' => $permissionItems,
                'has_next_items' => $hasNextItems,
                'policy_column' => $policyColumn,
                'policy_value' => $policyValue,
                'setting_sections' => $settingSections,
            ];
        }
    } elseif ($command['action'] === 'save_general') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : null;

        if ($id > 0) {
            $current = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
            if (!cacti_sizeof($current)) {
                throw new UserGroupNotFound('User Group not found.');
            }
            if ($expectedRevision === null || !hash_equals(kadupul_user_group_revision($current), $expectedRevision)) {
                throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
            }
        }

        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        $dup = db_fetch_row_prepared('SELECT id FROM user_auth_group WHERE name = ? AND id != ?', [$name, $id]);
        if (cacti_sizeof($dup)) {
            throw new UserGroupRejected('A User Group with that Group Name already exists.', 'name');
        }

        $showTree = is_scalar($data['show_tree'] ?? null) ? (string) $data['show_tree'] : '1';
        $showList = is_scalar($data['show_list'] ?? null) ? (string) $data['show_list'] : '1';
        $showPreview = is_scalar($data['show_preview'] ?? null) ? (string) $data['show_preview'] : '1';
        $loginOpts = is_numeric($data['login_opts'] ?? null) ? (int) $data['login_opts'] : 1;

        if (!in_array($showTree, ['1', '2', '3'], true)
            || !in_array($showList, ['1', '2', '3'], true)
            || !in_array($showPreview, ['1', '2', '3'], true)
            || !in_array($loginOpts, [1, 2, 3, 4], true)) {
            throw new UserGroupRejected('Select valid User Group display and login options.');
        }

        $save = [
            'id' => $id,
            'name' => $name,
            'description' => is_string($data['description'] ?? null) ? trim($data['description']) : '',
            'enabled' => !empty($data['enabled']) ? 'on' : '',
            'graph_settings' => !empty($data['graph_settings']) ? 'on' : '',
            'show_tree' => $showTree,
            'show_list' => $showList,
            'show_preview' => $showPreview,
            'login_opts' => $loginOpts,
        ];
        $save = api_plugin_hook_function('user_group_admin_setup_sql_save', $save);
        $savedId = (int) sql_save($save, 'user_auth_group');
        if ($savedId < 1) {
            throw new RuntimeException('Failed to persist User Group.');
        }
        reset_group_perms($savedId);

        $status = 'ok';
        $result = ['saved_id' => $savedId];
    } elseif ($command['action'] === 'save_realms') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $current = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserGroupNotFound('User Group not found.');
        }
        if (!hash_equals(kadupul_user_group_revision($current), $expectedRevision)) {
            throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
        }

        $realmIds = [];
        if (is_array($payload['realm_ids'] ?? null)) {
            foreach ($payload['realm_ids'] as $rid) {
                if (is_int($rid) && $rid > 0 && $rid !== 1) {
                    $realmIds[$rid] = $rid;
                }
            }
        }
        db_execute_prepared('DELETE FROM user_auth_group_realm WHERE group_id = ?', [$id]);
        foreach ($realmIds as $rid) {
            db_execute_prepared(
                'REPLACE INTO user_auth_group_realm (group_id, realm_id) SELECT id, ? FROM user_auth_group WHERE id = ?',
                [$rid, $id],
            );
        }
        reset_group_perms($id);
        $status = 'ok';
    } elseif ($command['action'] === 'save_settings') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $current = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserGroupNotFound('User Group not found.');
        }
        if (!hash_equals(kadupul_user_group_revision($current), $expectedRevision)) {
            throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
        }

        $settings_user = $GLOBALS['settings_user'] ?? null;
        $submitted = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        if (is_array($settings_user ?? null)) {
            foreach ($settings_user as $tabFields) {
                if (!is_array($tabFields)) {
                    continue;
                }
                foreach ($tabFields as $fName => $fDef) {
                    if (!is_string($fName) || $fName === 'auth_credential_generation' || !is_array($fDef)) {
                        continue;
                    }
                    $method = is_string($fDef['method'] ?? null) ? $fDef['method'] : 'textbox';
                    if (in_array($method, ['spacer', 'hidden', 'textbox_password'], true)) {
                        continue;
                    }
                    if ($method === 'checkbox_group' && is_array($fDef['items'] ?? null)) {
                        foreach ($fDef['items'] as $subName => $subDef) {
                            if (!is_string($subName) || $subName === 'auth_credential_generation' || !is_array($subDef)) {
                                continue;
                            }
                            $subVal = ($submitted[$subName] ?? '') === 'on' ? 'on' : '';
                            user_group_execute_child(
                                $id,
                                'REPLACE INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)',
                                [$id, $subName, $subVal],
                            );
                        }
                        continue;
                    }
                    if ($method === 'checkbox') {
                        $val = ($submitted[$fName] ?? '') === 'on' ? 'on' : '';
                    } elseif (array_key_exists($fName, $submitted) && is_scalar($submitted[$fName])) {
                        $val = (string) $submitted[$fName];
                        if (!settings_value_passes_filter($fName, $val, true)) {
                            throw new UserGroupRejected('One or more Group Settings contain invalid values.', $fName);
                        }
                    } else {
                        continue;
                    }
                    user_group_execute_child(
                        $id,
                        'REPLACE INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)',
                        [$id, $fName, $val],
                    );
                }
            }
        }
        reset_group_perms($id);
        $status = 'ok';
    } elseif ($command['action'] === 'update_policy') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $col = is_string($payload['policy_column'] ?? null) ? $payload['policy_column'] : '';
        $val = is_int($payload['policy_value'] ?? null) ? $payload['policy_value'] : 0;
        if (!in_array($col, ['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'], true) || !in_array($val, [1, 2], true)) {
            throw new UserGroupRejected('Select a valid default policy.');
        }
        $current = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserGroupNotFound('User Group not found.');
        }
        if (!hash_equals(kadupul_user_group_revision($current), $expectedRevision)) {
            throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
        }
        if (!PermissionMutation::write("UPDATE `user_auth_group` SET `$col` = ? WHERE `id` = ?", [$val, $id], true, $id)) {
            throw new RuntimeException('Group policy update could not be persisted.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'change_permissions') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $kind = is_string($payload['perm_kind'] ?? null) ? $payload['perm_kind'] : '';
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $itemIds = is_array($payload['item_ids'] ?? null) ? $payload['item_ids'] : [];

        $current = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserGroupNotFound('User Group not found.');
        }
        if (!hash_equals(kadupul_user_group_revision($current), $expectedRevision)) {
            throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
        }

        $flag = match ($kind) {
            'members' => 'associate_member',
            'graphs' => 'associate_graph',
            'devices' => 'associate_host',
            'templates' => 'associate_template',
            'trees' => 'associate_tree',
            default => throw new UserGroupRejected('Invalid permission type.'),
        };
        $_POST = [
            'id' => (string) $id,
            $flag => '1',
            'drp_action' => $op === 'add' ? '1' : '2',
        ];
        foreach ($itemIds as $iid) {
            if (is_int($iid) && $iid > 0) {
                $_POST['chk_' . $iid] = 'on';
            }
        }
        $_REQUEST = $_POST;
        PermissionAssociations::apply(true, array_keys($_POST));
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
        $ids = is_array($payload['ids'] ?? null) ? $payload['ids'] : [];
        $items = [];
        foreach ($ids as $rawId) {
            if (!is_int($rawId) || $rawId < 1) {
                throw new UserGroupRejected('Invalid User Group selection.');
            }
            $row = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$rawId]);
            if (!cacti_sizeof($row)) {
                throw new UserGroupNotFound('One or more selected User Groups no longer exist.');
            }
            $items[] = [
                'id' => $rawId,
                'name' => (string) ($row['name'] ?? ''),
                'revision' => kadupul_user_group_revision($row),
            ];
        }
        $status = 'ok';
        $result = ['items' => $items];
    } elseif ($command['action'] === 'apply') {
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $revisions = is_array($payload['revisions'] ?? null) ? $payload['revisions'] : [];
        $groupPrefix = is_string($payload['group_prefix'] ?? null) ? trim($payload['group_prefix']) : 'New Group';

        $rows = [];
        foreach ($revisions as $rawId => $expectedRev) {
            $gid = (int) $rawId;
            if ($gid < 1 || !is_string($expectedRev)) {
                throw new UserGroupRejected('Invalid User Group selection.');
            }
            $row = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$gid]);
            if (!cacti_sizeof($row)) {
                throw new UserGroupNotFound('One or more selected User Groups no longer exist.');
            }
            if (!hash_equals(kadupul_user_group_revision($row), $expectedRev)) {
                throw new UserGroupConflict('One or more selected User Groups changed since you opened this page.');
            }
            $rows[$gid] = $row;
        }

        if ($op === 'delete') {
            foreach (array_keys($rows) as $gid) {
                user_group_remove($gid);
                api_plugin_hook_function('user_group_remove', $gid);
            }
        } elseif ($op === 'enable') {
            foreach (array_keys($rows) as $gid) {
                user_group_enable($gid);
            }
        } elseif ($op === 'disable') {
            foreach (array_keys($rows) as $gid) {
                user_group_disable($gid);
            }
        } elseif ($op === 'copy') {
            foreach (array_keys($rows) as $gid) {
                $validationError = null;
                if (!user_group_copy($gid, $groupPrefix, $validationError)) {
                    if ($validationError !== null) {
                        throw new UserGroupRejected($validationError, 'group_prefix');
                    }
                    throw new RuntimeException('User Group copy failed.');
                }
            }
        } else {
            throw new UserGroupRejected('Unsupported User Group operation.');
        }
        $status = 'ok';
    }
} catch (UserGroupNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (UserGroupConflict $error) {
    $status = 'conflict';
    $result = ['message' => $error->getMessage()];
} catch (UserGroupRejected $error) {
    $status = 'rejected';
    $result = ['message' => $error->getMessage(), 'field' => $error->field, 'parameters' => $error->parameters];
} catch (Throwable) {
    $status = 'failed';
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
echo USER_GROUP_MARKER . '=' . json_encode(['status' => $status] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
