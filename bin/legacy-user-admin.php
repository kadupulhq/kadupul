<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionAssociations;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionMutation;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionRealms;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const USER_ADMIN_MARKER = 'KADUPUL_USER_ADMIN_RESULT';

require_once __DIR__ . '/worker-io.php';

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 131_072, 16);
} catch (Throwable) {
    echo USER_ADMIN_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

$allowedActions = ['find', 'save_general', 'save_realms', 'save_settings', 'update_policy', 'change_permissions', 'select', 'apply'];
if (!is_array($command)
    || !is_int($command['actor'] ?? null)
    || $command['actor'] < 1
    || !is_string($command['action'] ?? null)
    || !in_array($command['action'], $allowedActions, true)
    || !is_array($command['payload'] ?? null)) {
    echo USER_ADMIN_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

$useMain = ($command['database'] ?? 'web') === 'main';
if ($useMain) {
    define('KADUPUL_WORKER_USE_REMOTE_MAIN_DB', true);
}
define('KADUPUL_USER_ADMIN_LIBRARY_ONLY', true);

$forwardedServer = is_array($command['server'] ?? null) ? $command['server'] : [];
foreach (['HTTPS', 'REMOTE_ADDR', 'HTTP_USER_AGENT'] as $serverKey) {
    if (is_string($forwardedServer[$serverKey] ?? null) && !str_contains($forwardedServer[$serverKey], "\0")) {
        $_SERVER[$serverKey] = $forwardedServer[$serverKey];
    }
}

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/user_admin.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php';

if ($useMain && isset($rdatabase_hostname) && $rdatabase_hostname !== '' && ($config['poller_id'] ?? 1) > 1) {
    if (($config['connection'] ?? 'online') !== 'online') {
        \Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...));
        echo USER_ADMIN_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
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
        echo USER_ADMIN_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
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
function kadupul_user_admin_revision(array $row): string
{
    $uid = (int) ($row['id'] ?? 0);
    $realms = array_column(db_fetch_assoc_prepared('SELECT realm_id FROM user_auth_realm WHERE user_id = ? ORDER BY realm_id', [$uid]), 'realm_id');
    $groups = array_column(db_fetch_assoc_prepared('SELECT group_id FROM user_auth_group_members WHERE user_id = ? ORDER BY group_id', [$uid]), 'group_id');
    $perms = db_fetch_assoc_prepared('SELECT item_id, type FROM user_auth_perms WHERE user_id = ? ORDER BY type, item_id', [$uid]);

    $snapshot = [
        'id' => $uid,
        'username' => (string) ($row['username'] ?? ''),
        'realm' => (int) ($row['realm'] ?? 0),
        'full_name' => (string) ($row['full_name'] ?? ''),
        'email_address' => (string) ($row['email_address'] ?? ''),
        'enabled' => (string) ($row['enabled'] ?? ''),
        'locked' => (string) ($row['locked'] ?? ''),
        'must_change_password' => (string) ($row['must_change_password'] ?? ''),
        'password_change' => (string) ($row['password_change'] ?? ''),
        'graph_settings' => (string) ($row['graph_settings'] ?? ''),
        'show_tree' => (string) ($row['show_tree'] ?? ''),
        'show_list' => (string) ($row['show_list'] ?? ''),
        'show_preview' => (string) ($row['show_preview'] ?? ''),
        'login_opts' => (int) ($row['login_opts'] ?? 1),
        'policy_graphs' => (int) ($row['policy_graphs'] ?? 1),
        'policy_trees' => (int) ($row['policy_trees'] ?? 1),
        'policy_hosts' => (int) ($row['policy_hosts'] ?? 1),
        'policy_graph_templates' => (int) ($row['policy_graph_templates'] ?? 1),
        'pw_hash_digest' => hash('sha256', (string) ($row['password'] ?? '')),
        'realms' => $realms,
        'groups' => $groups,
        'perms' => $perms,
    ];

    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
}

/** @return array<int, string> */
function kadupul_user_admin_auth_realms(): array
{
    $authRealms = $GLOBALS['auth_realms'] ?? null;

    $choices = [];
    if (is_array($authRealms)) {
        foreach ($authRealms as $rk => $rv) {
            if (is_numeric($rk)) {
                $label = is_array($rv) && is_scalar($rv['name'] ?? null) ? (string) $rv['name'] : (is_scalar($rv) ? (string) $rv : (string) $rk);
                $choices[(int) $rk] = $label;
            }
        }
    }
    if ($choices === []) {
        $choices = [0 => 'Local', 2 => 'Web Basic', 3 => 'LDAP'];
    }

    return $choices;
}

$actorId = $command['actor'];
$payload = $command['payload'];
$workerSessionOpen = false;
$workerDbSession = false;
$workerSessionId = is_string($command['session_id'] ?? null) ? $command['session_id'] : '';
if ($useMain
    && in_array($command['action'], ['save_general', 'save_settings'], true)
    && $workerSessionId !== ''
    && preg_match('/\A[a-zA-Z0-9,-]{22,256}\z/D', $workerSessionId) === 1
    && session_status() === PHP_SESSION_NONE) {
    $sessionBackendReady = true;
    if (!empty($cacti_db_session)) {
        if (db_table_exists('sessions') && ($config['connection'] ?? 'online') === 'online') {
            defined('KADUPUL_BROWSER_COMPATIBILITY') || define('KADUPUL_BROWSER_COMPATIBILITY', true);
            require_once __DIR__ . '/../include/session.php';
            $workerDbSession = true;
            if (!isset($_SERVER['HTTP_USER_AGENT']) || !isset($_SERVER['REMOTE_ADDR'])) {
                $existingSessionMeta = db_fetch_row_prepared('SELECT user_agent, remote_addr FROM sessions WHERE id = ?', [$workerSessionId]);
                if (!isset($_SERVER['HTTP_USER_AGENT']) && is_string($existingSessionMeta['user_agent'] ?? null) && $existingSessionMeta['user_agent'] !== '') {
                    $_SERVER['HTTP_USER_AGENT'] = $existingSessionMeta['user_agent'];
                }
                if (!isset($_SERVER['REMOTE_ADDR']) && is_string($existingSessionMeta['remote_addr'] ?? null) && $existingSessionMeta['remote_addr'] !== '') {
                    $_SERVER['REMOTE_ADDR'] = $existingSessionMeta['remote_addr'];
                }
            }
        } else {
            $sessionBackendReady = false;
        }
    } elseif (is_string($command['session_path'] ?? null) && $command['session_path'] !== '') {
        session_save_path($command['session_path']);
    }
    if ($sessionBackendReady) {
        session_name($cacti_session_name ?? 'Cacti');
        session_id($workerSessionId);
        if (@session_start(['use_strict_mode' => false, 'use_cookies' => false])) {
            if ((int) ($_SESSION['sess_user_id'] ?? 0) === $actorId) {
                $workerSessionOpen = true;
            } else {
                session_abort();
            }
        }
    }
}
$_SESSION['sess_user_id'] = $actorId;

$status = 'failed';
$result = [];

try {
    if ($workerSessionId !== '' && !$workerSessionOpen) {
        throw new RuntimeException('Administrator session could not be resumed.');
    }
    $actorRow = db_fetch_row_prepared('SELECT id, enabled, locked FROM user_auth WHERE id = ?', [$actorId]);
    $directRealm1 = db_fetch_cell_prepared('SELECT 1 FROM user_auth_realm WHERE user_id = ? AND realm_id = 1', [$actorId]);
    if (!cacti_sizeof($actorRow)
        || ($actorRow['enabled'] ?? '') !== 'on'
        || ($actorRow['locked'] ?? '') === 'on'
        || !$directRealm1
        || !is_realm_allowed(8, $actorId)) {
        throw new RuntimeException('Access denied.');
    }

    $adminUserId = (int) read_config_option('admin_user');

    if ($command['action'] === 'find') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $requestedTab = is_string($payload['tab'] ?? null) && in_array($payload['tab'], UserAdminEdit::TABS, true)
            ? $payload['tab']
            : 'general';
        $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
        $search = is_string($filters['filter'] ?? null) ? trim($filters['filter']) : '';
        $page = is_int($filters['page'] ?? null) && $filters['page'] >= 1 ? $filters['page'] : 1;
        $associatedOnly = ($filters['associated'] ?? '') === 'true';
        $limit = 30;
        $offset = ($page - 1) * $limit;

        $authRealms = kadupul_user_admin_auth_realms();

        if ($id === 0) {
            $status = 'ok';
            $result = [
                'id' => 0,
                'current_tab' => 'general',
                'username' => '',
                'full_name' => '',
                'email_address' => '',
                'realm' => 0,
                'enabled' => true,
                'locked' => false,
                'has_password' => false,
                'must_change_password' => false,
                'password_change' => true,
                'graph_settings' => true,
                'show_tree' => true,
                'show_list' => true,
                'show_preview' => true,
                'login_opts' => 1,
                'is_primary_admin' => false,
                'is_template_account' => false,
                'auth_realms' => $authRealms,
                'revision' => '',
                'realm_sections' => [],
                'permission_items' => [],
                'has_next_items' => false,
                'policy_column' => '',
                'policy_value' => 1,
                'setting_sections' => [],
            ];
        } else {
            $row = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
            if (!cacti_sizeof($row)) {
                throw new UserAdminNotFound('User not found.');
            }

            $isPrimaryAdmin = $adminUserId > 0 && $id === $adminUserId;
            $isTemplate = !$isPrimaryAdmin && (bool) is_template_account($id);
            $revision = kadupul_user_admin_revision($row);

            $realmSections = [];
            if ($requestedTab === 'realms') {
                $user_auth_realms = $GLOBALS['user_auth_realms'] ?? null;
                $user_auth_roles = $GLOBALS['user_auth_roles'] ?? null;
                $selectedRealms = PermissionRealms::selected(false, $id);
                $categorized = [];
                if (is_array($user_auth_roles ?? null) && is_array($user_auth_realms ?? null)) {
                    foreach ($user_auth_roles as $roleName => $roleRealmIds) {
                        if (!is_string($roleName) || !is_array($roleRealmIds)) {
                            continue;
                        }
                        $items = [];
                        foreach ($roleRealmIds as $rid) {
                            $ridInt = (int) $rid;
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
                        if (!isset($categorized[$ridInt])) {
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

            if ($requestedTab === 'permsgr') {
                $params = [$id];
                $where = 'WHERE 1 = 1';
                if ($search !== '') {
                    $where .= ' AND (g.name LIKE ? OR g.description LIKE ?)';
                    $params[] = '%' . $search . '%';
                    $params[] = '%' . $search . '%';
                }
                if ($associatedOnly) {
                    $where .= ' AND m.user_id IS NOT NULL';
                }
                $rows = db_fetch_assoc_prepared(
                    "SELECT g.id, g.name, g.description, g.enabled, m.user_id AS member_user
                     FROM user_auth_group AS g
                     LEFT JOIN user_auth_group_members AS m ON m.group_id = g.id AND m.user_id = ?
                     $where
                     ORDER BY g.name, g.id
                     LIMIT " . ($limit + 1) . ' OFFSET ' . $offset,
                    $params,
                );
                if (count($rows) > $limit) {
                    $hasNextItems = true;
                    $rows = array_slice($rows, 0, $limit);
                }
                foreach ($rows as $gr) {
                    $permissionItems[] = [
                        'id' => (int) $gr['id'],
                        'name' => (string) ($gr['name'] ?? ''),
                        'detail' => (string) ($gr['description'] ?? ''),
                        'associated' => $gr['member_user'] !== null,
                        'effective' => $gr['member_user'] !== null ? __('Member') : __('Non-Member'),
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
                            LEFT JOIN user_auth_perms AS p ON p.user_id = ? AND p.type = ? AND p.item_id = gtg.local_graph_id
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
                            LEFT JOIN user_auth_perms AS p ON p.user_id = ? AND p.type = ? AND p.item_id = h.id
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
                            LEFT JOIN user_auth_perms AS p ON p.user_id = ? AND p.type = ? AND p.item_id = gt.id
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
                            LEFT JOIN user_auth_perms AS p ON p.user_id = ? AND p.type = ? AND p.item_id = tr.id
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
                    $graphAccess = \Kadupul\LegacyWorker\user_graph_access($id, array_map(static fn(array $pr): int => (int) $pr['id'], $rows));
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
                foreach (db_fetch_assoc_prepared('SELECT name, value FROM settings_user WHERE user_id = ?', [$id]) as $sr) {
                    if (is_string($sr['name'] ?? null) && $sr['name'] !== 'auth_credential_generation') {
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

            $status = 'ok';
            $result = [
                'id' => $id,
                'current_tab' => $requestedTab,
                'username' => (string) ($row['username'] ?? ''),
                'full_name' => (string) ($row['full_name'] ?? ''),
                'email_address' => (string) ($row['email_address'] ?? ''),
                'realm' => (int) ($row['realm'] ?? 0),
                'enabled' => ($row['enabled'] ?? '') === 'on',
                'locked' => ($row['locked'] ?? '') === 'on',
                'has_password' => ((string) ($row['password'] ?? '')) !== '',
                'must_change_password' => ($row['must_change_password'] ?? '') === 'on',
                'password_change' => ($row['password_change'] ?? '') === 'on',
                'graph_settings' => ($row['graph_settings'] ?? '') === 'on',
                'show_tree' => ($row['show_tree'] ?? '') === 'on',
                'show_list' => ($row['show_list'] ?? '') === 'on',
                'show_preview' => ($row['show_preview'] ?? '') === 'on',
                'login_opts' => (int) ($row['login_opts'] ?? 1),
                'is_primary_admin' => $isPrimaryAdmin,
                'is_template_account' => $isTemplate,
                'auth_realms' => $authRealms,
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

        $oldPassword = '';
        $oldRealm = 0;
        $history = '-1';
        if ($id > 0) {
            $current = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
            if (!cacti_sizeof($current)) {
                throw new UserAdminNotFound('User not found.');
            }
            if ($expectedRevision === null || !hash_equals(kadupul_user_admin_revision($current), $expectedRevision)) {
                throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
            }
            $oldPassword = (string) ($current['password'] ?? '');
            $oldRealm = (int) ($current['realm'] ?? 0);
            $history = (string) ($current['password_history'] ?? '-1');
        }

        $authRealms = kadupul_user_admin_auth_realms();
        $submittedRealm = is_numeric($data['realm'] ?? null) ? (int) $data['realm'] : 0;
        if (!isset($authRealms[$submittedRealm])) {
            throw new UserAdminRejected('Select a valid Authentication Realm.', 'realm');
        }

        if ($id > 0 && $adminUserId === $id) {
            $realm = $oldRealm;
        } elseif ($id > 0 && is_template_account($id)) {
            $realm = 0;
        } else {
            $realm = $submittedRealm;
        }

        $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
        $dup = db_fetch_row_prepared('SELECT id FROM user_auth WHERE realm = ? AND username = ? AND id != ?', [$realm, $username, $id]);
        if (cacti_sizeof($dup)) {
            throw new UserAdminRejected('A User with that User Name already exists in the selected realm.', 'username');
        }

        $pw = is_string($data['password'] ?? null) ? $data['password'] : '';
        $pwConfirm = is_string($data['password_confirm'] ?? null) ? $data['password_confirm'] : '';
        if ($pw !== $pwConfirm) {
            throw new UserAdminRejected('Your passwords do not match.', 'password_confirm');
        }
        if ($pw === '') {
            if ($realm === 0 && ($id === 0 || $oldRealm !== 0 || $oldPassword === '')) {
                throw new UserAdminRejected('Set a password for this Local realm account.', 'password');
            }
            $passwordToStore = $oldPassword;
        } else {
            if ($realm === 0) {
                $policyCheck = secpass_check_pass($pw);
                if ($policyCheck !== 'ok') {
                    throw new UserAdminRejected((string) $policyCheck, 'password');
                }
                if ($id > 0 && !secpass_check_history($id, $pw)) {
                    throw new UserAdminRejected('You cannot use a previously entered password.', 'password');
                }
                $keep = (int) read_config_option('secpass_history');
                if ($oldPassword !== '' && $keep > 0) {
                    $hashes = ($history === '' || $history === '-1') ? [] : explode('|', $history);
                    while (count($hashes) > $keep - 1) {
                        array_shift($hashes);
                    }
                    $hashes[] = $oldPassword;
                    $history = implode('|', $hashes);
                }
            }
            $passwordToStore = compat_password_hash($pw, PASSWORD_DEFAULT);
        }

        $mustChange = !empty($data['must_change_password']);
        $allowChange = !empty($data['password_change']);
        if ($mustChange && !$allowChange) {
            throw new UserAdminRejected('Allow User to Change Password must be enabled when Must Change Password at Next Login is set.', 'password_change');
        }

        $loginOpts = is_numeric($data['login_opts'] ?? null) ? (int) $data['login_opts'] : 1;
        if (!in_array($loginOpts, [1, 2, 3], true)) {
            throw new UserAdminRejected('Select a valid Login Option.', 'login_opts');
        }

        if ($id > 0 && $adminUserId === $id) {
            $enabled = 'on';
        } elseif ($id > 0 && is_template_account($id)) {
            $enabled = '';
        } elseif ($id > 0 && $id === $actorId && empty($data['enabled'])) {
            throw new UserAdminRejected('You are not allowed to disable the current login account.', 'enabled');
        } else {
            $enabled = !empty($data['enabled']) ? 'on' : '';
        }

        $locked = ($id > 0 && $id !== $actorId && $id !== $adminUserId && !empty($data['locked'])) ? 'on' : '';

        $save = [
            'id' => $id,
            'username' => $username,
            'full_name' => is_string($data['full_name'] ?? null) ? trim($data['full_name']) : '',
            'email_address' => is_string($data['email_address'] ?? null) ? trim($data['email_address']) : '',
            'password' => $passwordToStore,
            'realm' => $realm,
            'enabled' => $enabled,
            'locked' => $locked,
            'must_change_password' => $mustChange ? 'on' : '',
            'password_change' => $allowChange ? 'on' : '',
            'graph_settings' => !empty($data['graph_settings']) ? 'on' : '',
            'show_tree' => !empty($data['show_tree']) ? 'on' : '',
            'show_list' => !empty($data['show_list']) ? 'on' : '',
            'show_preview' => !empty($data['show_preview']) ? 'on' : '',
            'login_opts' => $loginOpts,
            'password_history' => $history,
            'reset_perms' => random_int(1, 2_147_483_647),
        ];
        if ($locked === '') {
            $save['failed_attempts'] = 0;
        }

        $save = api_plugin_hook_function('user_admin_setup_sql_save', $save);
        $savedId = (int) sql_save($save, 'user_auth');
        if ($savedId < 1) {
            throw new RuntimeException('Failed to persist user account.');
        }

        if (($save['enabled'] ?? '') !== 'on' || ($save['must_change_password'] ?? '') === 'on' || ($save['locked'] ?? '') === 'on') {
            cacti_auth_revoke_user_credentials($savedId);
        } elseif ($save['password'] !== $oldPassword) {
            if ($workerSessionOpen && $savedId === $actorId) {
                auth_session_bind_credentials($savedId);
            }
            db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$savedId]);
        }

        $status = 'ok';
        $result = ['saved_id' => $savedId];
    } elseif ($command['action'] === 'save_realms') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $current = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserAdminNotFound('User not found.');
        }
        if (!hash_equals(kadupul_user_admin_revision($current), $expectedRevision)) {
            throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
        }

        $realmIds = [];
        if (is_array($payload['realm_ids'] ?? null)) {
            foreach ($payload['realm_ids'] as $rid) {
                if (is_int($rid) && $rid > 0) {
                    $realmIds[$rid] = $rid;
                }
            }
        }
        if ($id === $actorId && !isset($realmIds[1])) {
            throw new UserAdminRejected('You cannot remove User Management permission from your own active account.');
        }

        db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', [$id]);
        foreach ($realmIds as $rid) {
            db_execute_prepared('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [$id, $rid]);
        }
        reset_user_perms($id);
        $status = 'ok';
    } elseif ($command['action'] === 'save_settings') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $current = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserAdminNotFound('User not found.');
        }
        if (!hash_equals(kadupul_user_admin_revision($current), $expectedRevision)) {
            throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
        }

        $settings_user = $GLOBALS['settings_user'] ?? null;
        $checkboxNames = [];
        if (is_array($settings_user ?? null)) {
            foreach ($settings_user as $tabFields) {
                if (!is_array($tabFields)) {
                    continue;
                }
                foreach ($tabFields as $fName => $fDef) {
                    if (!is_string($fName) || !is_array($fDef)) {
                        continue;
                    }
                    $fMethod = $fDef['method'] ?? '';
                    if ($fMethod === 'checkbox') {
                        $checkboxNames[$fName] = true;
                    } elseif ($fMethod === 'checkbox_group' && is_array($fDef['items'] ?? null)) {
                        foreach (array_keys($fDef['items']) as $subKey) {
                            if (is_string($subKey)) {
                                $checkboxNames[$subKey] = true;
                            }
                        }
                    }
                }
            }
        }
        $_POST = ['id' => (string) $id];
        if (is_array($payload['settings'] ?? null)) {
            foreach ($payload['settings'] as $sk => $sv) {
                if (!is_string($sk) || $sk === 'auth_credential_generation' || !is_scalar($sv)) {
                    continue;
                }
                $svStr = (string) $sv;
                if (isset($checkboxNames[$sk])) {
                    if ($svStr === 'on') {
                        $_POST[$sk] = 'on';
                    }
                } else {
                    $_POST[$sk] = $svStr;
                }
            }
        }
        $_REQUEST = $_POST;
        $_SESSION['sess_error_fields'] = [];
        save_user_settings($id);
        reset_user_perms($id);
        if (!empty($_SESSION['sess_error_fields'])) {
            throw new UserAdminRejected('One or more User Settings contain invalid values.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'update_policy') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $col = is_string($payload['policy_column'] ?? null) ? $payload['policy_column'] : '';
        $val = is_int($payload['policy_value'] ?? null) ? $payload['policy_value'] : 0;
        if (!in_array($col, ['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'], true) || !in_array($val, [1, 2], true)) {
            throw new UserAdminRejected('Select a valid default policy.');
        }
        $current = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserAdminNotFound('User not found.');
        }
        if (!hash_equals(kadupul_user_admin_revision($current), $expectedRevision)) {
            throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
        }
        if (!PermissionMutation::write("UPDATE `user_auth` SET `$col` = ? WHERE `id` = ?", [$val, $id], false, $id)) {
            throw new RuntimeException('Policy update could not be persisted.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'change_permissions') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $expectedRevision = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
        $kind = is_string($payload['perm_kind'] ?? null) ? $payload['perm_kind'] : '';
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $itemIds = is_array($payload['item_ids'] ?? null) ? $payload['item_ids'] : [];

        $current = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
        if (!cacti_sizeof($current)) {
            throw new UserAdminNotFound('User not found.');
        }
        if (!hash_equals(kadupul_user_admin_revision($current), $expectedRevision)) {
            throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
        }

        $flag = match ($kind) {
            'groups' => 'associate_groups',
            'graphs' => 'associate_graph',
            'devices' => 'associate_host',
            'templates' => 'associate_template',
            'trees' => 'associate_tree',
            default => throw new UserAdminRejected('Invalid permission type.'),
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
        PermissionAssociations::apply(false, array_keys($_POST));
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
        $ids = is_array($payload['ids'] ?? null) ? $payload['ids'] : [];
        $items = [];
        foreach ($ids as $rawId) {
            if (!is_int($rawId) || $rawId < 1) {
                throw new UserAdminRejected('Invalid User selection.');
            }
            $row = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$rawId]);
            if (!cacti_sizeof($row)) {
                throw new UserAdminNotFound('One or more selected Users no longer exist.');
            }
            $items[] = [
                'id' => $rawId,
                'name' => (string) ($row['username'] ?? ''),
                'revision' => kadupul_user_admin_revision($row),
            ];
        }
        $templateUsers = [];
        foreach (db_fetch_assoc('SELECT id, username FROM user_auth WHERE realm = 0 ORDER BY username, id') as $tu) {
            $templateUsers[(int) $tu['id']] = (string) $tu['username'];
        }
        $status = 'ok';
        $result = [
            'items' => $items,
            'realms' => kadupul_user_admin_auth_realms(),
            'template_users' => $templateUsers,
        ];
    } elseif ($command['action'] === 'apply') {
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $revisions = is_array($payload['revisions'] ?? null) ? $payload['revisions'] : [];
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];

        $rows = [];
        foreach ($revisions as $rawId => $expectedRev) {
            $uid = (int) $rawId;
            if ($uid < 1 || !is_string($expectedRev)) {
                throw new UserAdminRejected('Invalid User selection.');
            }
            $row = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$uid]);
            if (!cacti_sizeof($row)) {
                throw new UserAdminNotFound('One or more selected Users no longer exist.');
            }
            if (!hash_equals(kadupul_user_admin_revision($row), $expectedRev)) {
                throw new UserAdminConflict('One or more selected Users changed since you opened this page.');
            }
            $rows[$uid] = $row;
        }

        if ($op === 'delete') {
            foreach (array_keys($rows) as $uid) {
                if ($uid === $actorId) {
                    throw new UserAdminRejected('You are not allowed to delete the current login account.');
                }
                if ($adminUserId > 0 && $uid === $adminUserId) {
                    throw new UserAdminRejected('You are not allowed to delete the primary administrator account.');
                }
            }
            foreach (array_keys($rows) as $uid) {
                user_remove($uid);
            }
        } elseif ($op === 'enable') {
            foreach (array_keys($rows) as $uid) {
                user_enable($uid);
            }
        } elseif ($op === 'disable') {
            foreach (array_keys($rows) as $uid) {
                if ($uid === $actorId) {
                    throw new UserAdminRejected('You are not allowed to disable the current login account.');
                }
                if ($adminUserId > 0 && $uid === $adminUserId) {
                    throw new UserAdminRejected('You are not allowed to disable the primary administrator account.');
                }
            }
            foreach (array_keys($rows) as $uid) {
                user_disable($uid);
            }
        } elseif ($op === 'copy') {
            $sourceRow = reset($rows);
            if (!is_array($sourceRow)) {
                throw new UserAdminRejected('Select a single User to copy.');
            }
            $newUsername = is_string($options['new_username'] ?? null) ? trim($options['new_username']) : '';
            $newFullname = is_string($options['new_fullname'] ?? null) ? trim($options['new_fullname']) : '';
            $newRealm = is_numeric($options['new_realm'] ?? null) ? (int) $options['new_realm'] : 0;
            $authRealms = kadupul_user_admin_auth_realms();
            if ($newUsername === '' || mb_strlen($newUsername, 'UTF-8') > UserAdminEdit::USERNAME_MAX_LENGTH || preg_match(UserAdminEdit::USERNAME_PATTERN, $newUsername) !== 1) {
                throw new UserAdminRejected('Enter a valid New User Name.', 'new_username');
            }
            if (mb_strlen($newFullname, 'UTF-8') > UserAdminEdit::FULL_NAME_MAX_LENGTH) {
                throw new UserAdminRejected('New Full Name must not exceed 100 characters.', 'new_fullname');
            }
            if (!isset($authRealms[$newRealm])) {
                throw new UserAdminRejected('Select a valid Authentication Realm.', 'new_realm');
            }
            if (cacti_sizeof(db_fetch_row_prepared('SELECT id FROM user_auth WHERE username = ? AND realm = ?', [$newUsername, $newRealm]))) {
                throw new UserAdminRejected('A User with that User Name already exists in the selected realm.', 'new_username');
            }
            if (user_copy((string) $sourceRow['username'], $newUsername, (int) $sourceRow['realm'], $newRealm, false, ['full_name' => $newFullname]) === false) {
                throw new RuntimeException('User copy failed.');
            }
        } elseif ($op === 'batch-copy') {
            $templateId = is_numeric($options['template_user'] ?? null) ? (int) $options['template_user'] : 0;
            $templateRow = db_fetch_row_prepared('SELECT id, username, realm FROM user_auth WHERE id = ? AND realm = 0', [$templateId]);
            if (!cacti_sizeof($templateRow)) {
                throw new UserAdminRejected('Select a valid local Template User.', 'template_user');
            }
            foreach (array_keys($rows) as $uid) {
                if ($uid === $actorId) {
                    throw new UserAdminRejected('You are not allowed to overwrite the current login account.');
                }
                if ($adminUserId > 0 && $uid === $adminUserId) {
                    throw new UserAdminRejected('You are not allowed to overwrite the primary administrator account.');
                }
            }
            foreach ($rows as $uid => $targetRow) {
                if (user_copy((string) $templateRow['username'], (string) $targetRow['username'], 0, (int) $targetRow['realm'], true) === false) {
                    throw new RuntimeException('Batch user copy failed.');
                }
                reset_user_perms($uid);
            }
        } else {
            throw new UserAdminRejected('Unsupported User operation.');
        }
        $status = 'ok';
    }
} catch (UserAdminNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (UserAdminConflict $error) {
    $status = 'conflict';
    $result = ['message' => $error->getMessage()];
} catch (UserAdminRejected $error) {
    $status = 'rejected';
    $result = ['message' => $error->getMessage(), 'field' => $error->field, 'parameters' => $error->parameters];
} catch (Throwable) {
    $status = 'failed';
}

if ($workerSessionOpen && session_status() === PHP_SESSION_ACTIVE) {
    if ($status === 'ok') {
        try {
            if ($command['action'] === 'save_settings' && (int) ($payload['id'] ?? 0) === $actorId) {
                unset($_SESSION['sess_user_language'], $_SESSION['sess_user_config_array'], $_SESSION['selected_theme']);
            }
            if (!class_exists(\Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession::class)) {
                require_once __DIR__ . '/../src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php';
            }
            \Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession::close();
            if ($workerDbSession && !cacti_db_session_write_confirmed($workerSessionId)) {
                throw new RuntimeException('Database session write was not confirmed.');
            }
        } catch (Throwable) {
            $status = 'failed';
            $result = [];
        }
    } else {
        @session_abort();
    }
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
echo USER_ADMIN_MARKER . '=' . json_encode(['status' => $status] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
