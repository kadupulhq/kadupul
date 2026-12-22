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
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionMutation;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const USER_GROUP_MARKER = 'KADUPUL_USER_GROUP_RESULT';

require_once __DIR__ . '/worker-identity.php';

$command = \Kadupul\LegacyWorker\read_identity_command(USER_GROUP_MARKER, ['find', 'save_general', 'save_realms', 'save_settings', 'update_policy', 'change_permissions', 'select', 'apply', 'plugin_save']);
$useMain = \Kadupul\LegacyWorker\uses_main_database($command);

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/user_group_admin.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php';

if ($useMain && !require __DIR__ . '/worker-main-database.php') {
    \Kadupul\LegacyWorker\fail_identity_command(USER_GROUP_MARKER);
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

/**
 * The record a write is for, if it still has the revision its page was opened with.
 *
 * @param array<mixed> $payload
 * @return array<string, mixed>
 */
function kadupul_user_group_unchanged(int $id, array $payload): array
{
    $row = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
    if (!cacti_sizeof($row)) {
        throw new UserGroupNotFound('User Group not found.');
    }
    $expected = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
    if (!hash_equals(kadupul_user_group_revision($row), $expected)) {
        throw new UserGroupConflict('The User Group changed since you opened this page. Reload before retrying.');
    }

    return $row;
}

/** @return array<string, string> */
function kadupul_user_group_settings(int $id): array
{
    $stored = [];
    foreach (db_fetch_assoc_prepared('SELECT name, value FROM settings_user_group WHERE group_id = ?', [$id]) as $row) {
        if (is_string($row['name'] ?? null)) {
            $stored[$row['name']] = (string) ($row['value'] ?? '');
        }
    }

    return $stored;
}

$actorId = $command['actor'];
$payload = $command['payload'];
$_SESSION['sess_user_id'] = $actorId;

$status = 'failed';
$result = [];

try {
    \Kadupul\LegacyWorker\require_user_administrator($actorId);

    if ($command['action'] === 'find') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $requestedTab = is_string($payload['tab'] ?? null) && in_array($payload['tab'], UserGroupEdit::TABS, true)
            ? $payload['tab']
            : 'general';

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
                'realm_sections' => $requestedTab === 'realms' ? \Kadupul\LegacyWorker\realm_sections(true, $id) : [],
                ...\Kadupul\LegacyWorker\permission_tab(true, $row, $requestedTab, $payload['filters'] ?? null),
                'setting_sections' => $requestedTab === 'settings'
                    ? \Kadupul\LegacyWorker\principal_setting_sections(kadupul_user_group_settings($id))
                    : [],
            ];
        }
    } elseif ($command['action'] === 'save_general') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if ($id > 0) {
            kadupul_user_group_unchanged($id, $payload);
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
        $save = \Kadupul\LegacyWorker\plugin_changed_row('user_group_admin_setup_sql_save', $save) ?? throw new UserGroupRejected('Invalid User Group submission.');
        $savedId = (int) sql_save($save, 'user_auth_group');
        if ($savedId < 1) {
            throw new RuntimeException('Failed to persist User Group.');
        }
        reset_group_perms($savedId);

        $status = 'ok';
        $result = ['saved_id' => $savedId];
    } elseif ($command['action'] === 'save_realms') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        kadupul_user_group_unchanged($id, $payload);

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
        kadupul_user_group_unchanged($id, $payload);

        $settings_user = $GLOBALS['settings_user'] ?? null;
        $submitted = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        // Every value is checked before the first is stored.
        $writes = [];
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
                            $writes[$subName] = ($submitted[$subName] ?? '') === 'on' ? 'on' : '';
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
                    $writes[$fName] = $val;
                }
            }
        }
        foreach ($writes as $name => $value) {
            user_group_execute_child(
                $id,
                'REPLACE INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)',
                [$id, $name, $value],
            );
        }
        reset_group_perms($id);
        $status = 'ok';
    } elseif ($command['action'] === 'update_policy') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $col = is_string($payload['policy_column'] ?? null) ? $payload['policy_column'] : '';
        $val = is_int($payload['policy_value'] ?? null) ? $payload['policy_value'] : 0;
        if (!in_array($col, ['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'], true) || !in_array($val, [1, 2], true)) {
            throw new UserGroupRejected('Select a valid default policy.');
        }
        kadupul_user_group_unchanged($id, $payload);
        if (!PermissionMutation::write("UPDATE `user_auth_group` SET `$col` = ? WHERE `id` = ?", [$val, $id], true, $id)) {
            throw new RuntimeException('Group policy update could not be persisted.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'change_permissions') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $kind = is_string($payload['perm_kind'] ?? null) ? $payload['perm_kind'] : '';
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $itemIds = is_array($payload['item_ids'] ?? null) ? $payload['item_ids'] : [];

        kadupul_user_group_unchanged($id, $payload);

        $flag = match ($kind) {
            'members' => 'associate_member',
            'graphs' => 'associate_graph',
            'devices' => 'associate_host',
            'templates' => 'associate_template',
            'trees' => 'associate_tree',
            default => throw new UserGroupRejected('Invalid permission type.'),
        };
        \Kadupul\LegacyWorker\change_associations(true, $id, $flag, $op, $itemIds);
        $status = 'ok';
    } elseif ($command['action'] === 'plugin_save') {
        if (!\Kadupul\LegacyWorker\submit_plugin_form('user_group_admin_save', $payload)) {
            throw new UserGroupRejected('Invalid User Group submission.');
        }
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
                \Kadupul\LegacyWorker\remove_principal(true, $gid, static function () use ($gid): void {
                    user_group_remove($gid);
                    api_plugin_hook_function('user_group_remove', $gid);
                });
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

\Kadupul\LegacyWorker\finish_identity_command(USER_GROUP_MARKER, $status, $result);
