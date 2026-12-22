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
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionMutation;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const USER_ADMIN_MARKER = 'KADUPUL_USER_ADMIN_RESULT';

require_once __DIR__ . '/worker-identity.php';

$command = \Kadupul\LegacyWorker\read_identity_command(USER_ADMIN_MARKER, ['find', 'save_general', 'save_realms', 'save_settings', 'update_policy', 'change_permissions', 'select', 'apply', 'plugin_save']);
$useMain = \Kadupul\LegacyWorker\uses_main_database($command);

\Kadupul\LegacyWorker\forward_browser_request($command);

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php';

if ($useMain && !require __DIR__ . '/worker-main-database.php') {
    \Kadupul\LegacyWorker\fail_identity_command(USER_ADMIN_MARKER);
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

/**
 * The record a write is for, if it still has the revision its page was opened with.
 *
 * @param array<mixed> $payload
 * @return array<string, mixed>
 */
function kadupul_user_admin_unchanged(int $id, array $payload): array
{
    $row = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', [$id]);
    if (!cacti_sizeof($row)) {
        throw new UserAdminNotFound('User not found.');
    }
    $expected = is_string($payload['expected_revision'] ?? null) ? $payload['expected_revision'] : '';
    if (!hash_equals(kadupul_user_admin_revision($row), $expected)) {
        throw new UserAdminConflict('The User changed since you opened this page. Reload before retrying.');
    }

    return $row;
}

/** Why a bulk action leaves an account as it is, or null when it does not. */
function kadupul_user_admin_protection(string $operation, int $id, int $actorId, int $adminUserId): ?string
{
    [$ofActor, $ofAdministrator] = match ($operation) {
        'delete' => ['You are not allowed to delete the current login account.', 'You are not allowed to delete the primary administrator account.'],
        'disable' => ['You are not allowed to disable the current login account.', 'You are not allowed to disable the primary administrator account.'],
        'batch-copy' => ['You are not allowed to overwrite the current login account.', 'You are not allowed to overwrite the primary administrator account.'],
        default => [null, null],
    };

    return match (true) {
        $id === $actorId => $ofActor,
        $adminUserId > 0 && $id === $adminUserId => $ofAdministrator,
        // user_remove() keeps these accounts and reports it only as message 21.
        $operation === 'delete' && (is_template_account($id) || $id === (int) get_guest_account()) => 'User delete not permitted for designated template or guest user.',
        default => null,
    };
}

/**
 * A bulk action skips protected accounts and changes the others. A selection of protected accounts alone is refused.
 *
 * @param array<int, array<string, mixed>> $rows by id
 * @return array{array<int, array<string, mixed>>, list<array{id: int, name: string, message: string}>} the accounts to change, and those skipped
 */
function kadupul_user_admin_unprotected(string $operation, array $rows, int $actorId, int $adminUserId): array
{
    $skipped = [];
    foreach ($rows as $id => $row) {
        $message = kadupul_user_admin_protection($operation, $id, $actorId, $adminUserId);
        if ($message !== null) {
            $skipped[] = ['id' => $id, 'name' => (string) ($row['username'] ?? ''), 'message' => $message];
            unset($rows[$id]);
        }
    }
    if ($rows === [] && $skipped !== []) {
        throw new UserAdminRejected($skipped[0]['message']);
    }

    return [$rows, $skipped];
}

$actorId = $command['actor'];
$payload = $command['payload'];
$workerSession = \Kadupul\LegacyWorker\resume_browser_session(
    $command,
    $actorId,
    allowed: $useMain && in_array($command['action'], ['save_general', 'save_settings'], true),
    name: $cacti_session_name ?? 'Cacti',
    database: !empty($cacti_db_session),
    online: ($config['connection'] ?? 'online') === 'online',
);
$_SESSION['sess_user_id'] = $actorId;

$status = 'failed';
$result = [];

try {
    if ($workerSession['id'] !== '' && !$workerSession['open']) {
        throw new RuntimeException('Administrator session could not be resumed.');
    }
    \Kadupul\LegacyWorker\require_user_administrator($actorId);

    $adminUserId = (int) read_config_option('admin_user');

    if ($command['action'] === 'find') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $requestedTab = is_string($payload['tab'] ?? null) && in_array($payload['tab'], UserAdminEdit::TABS, true)
            ? $payload['tab']
            : 'general';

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
                'realm_sections' => $requestedTab === 'realms' ? \Kadupul\LegacyWorker\realm_sections(false, $id) : [],
                ...\Kadupul\LegacyWorker\permission_tab(false, $row, $requestedTab, $payload['filters'] ?? null),
                'setting_sections' => $requestedTab === 'settings'
                    ? \Kadupul\LegacyWorker\principal_setting_sections(\Kadupul\LegacyWorker\stored_user_settings($id))
                    : [],
            ];
        }
    } elseif ($command['action'] === 'save_general') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $oldPassword = '';
        $oldRealm = 0;
        $history = '-1';
        if ($id > 0) {
            $current = kadupul_user_admin_unchanged($id, $payload);
            $oldPassword = (string) ($current['password'] ?? '');
            $oldRealm = (int) ($current['realm'] ?? 0);
            $history = (string) ($current['password_history'] ?? '-1');
        }

        $authRealms = kadupul_user_admin_auth_realms();
        $submittedRealm = is_numeric($data['realm'] ?? null) ? (int) $data['realm'] : $oldRealm;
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

        $save = \Kadupul\LegacyWorker\plugin_changed_row('user_admin_setup_sql_save', $save) ?? throw new UserAdminRejected('Invalid User submission.');
        $savedId = (int) sql_save($save, 'user_auth');
        if ($savedId < 1) {
            throw new RuntimeException('Failed to persist user account.');
        }

        if (($save['enabled'] ?? '') !== 'on' || ($save['must_change_password'] ?? '') === 'on' || ($save['locked'] ?? '') === 'on') {
            cacti_auth_revoke_user_credentials($savedId);
        } elseif ($save['password'] !== $oldPassword) {
            if ($workerSession['open'] && $savedId === $actorId) {
                auth_session_bind_credentials($savedId);
            }
            db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$savedId]);
        }

        $status = 'ok';
        $result = ['saved_id' => $savedId];
    } elseif ($command['action'] === 'save_realms') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        kadupul_user_admin_unchanged($id, $payload);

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
        kadupul_user_admin_unchanged($id, $payload);

        $_POST = array_replace(
            ['id' => (string) $id],
            \Kadupul\LegacyWorker\posted_settings($GLOBALS['settings_user'] ?? null, $payload['settings'] ?? null),
        );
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
        $col = is_string($payload['policy_column'] ?? null) ? $payload['policy_column'] : '';
        $val = is_int($payload['policy_value'] ?? null) ? $payload['policy_value'] : 0;
        if (!in_array($col, ['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'], true) || !in_array($val, [1, 2], true)) {
            throw new UserAdminRejected('Select a valid default policy.');
        }
        kadupul_user_admin_unchanged($id, $payload);
        if (!PermissionMutation::write("UPDATE `user_auth` SET `$col` = ? WHERE `id` = ?", [$val, $id], false, $id)) {
            throw new RuntimeException('Policy update could not be persisted.');
        }
        $status = 'ok';
    } elseif ($command['action'] === 'change_permissions') {
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        $kind = is_string($payload['perm_kind'] ?? null) ? $payload['perm_kind'] : '';
        $op = is_string($payload['operation'] ?? null) ? $payload['operation'] : '';
        $itemIds = is_array($payload['item_ids'] ?? null) ? $payload['item_ids'] : [];

        kadupul_user_admin_unchanged($id, $payload);

        $flag = match ($kind) {
            'groups' => 'associate_groups',
            'graphs' => 'associate_graph',
            'devices' => 'associate_host',
            'templates' => 'associate_template',
            'trees' => 'associate_tree',
            default => throw new UserAdminRejected('Invalid permission type.'),
        };
        \Kadupul\LegacyWorker\change_associations(false, $id, $flag, $op, $itemIds);
        $status = 'ok';
    } elseif ($command['action'] === 'plugin_save') {
        if (!\Kadupul\LegacyWorker\submit_plugin_form('user_admin_user_save', $payload)) {
            throw new UserAdminRejected('Invalid User submission.');
        }
        $id = is_int($payload['id'] ?? null) ? $payload['id'] : 0;
        if ($id > 0) {
            reset_user_perms($id);
        }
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

        $skipped = [];
        if ($op === 'delete') {
            [$rows, $skipped] = kadupul_user_admin_unprotected($op, $rows, $actorId, $adminUserId);
            foreach (array_keys($rows) as $uid) {
                \Kadupul\LegacyWorker\remove_principal(false, $uid, static fn() => user_remove($uid));
            }
        } elseif ($op === 'enable') {
            foreach (array_keys($rows) as $uid) {
                user_enable($uid);
            }
        } elseif ($op === 'disable') {
            [$rows, $skipped] = kadupul_user_admin_unprotected($op, $rows, $actorId, $adminUserId);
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
            [$rows, $skipped] = kadupul_user_admin_unprotected($op, $rows, $actorId, $adminUserId);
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
        $result = ['skipped' => $skipped];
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

$ended = \Kadupul\LegacyWorker\end_browser_session($workerSession, $status === 'ok', static function () use ($command, $payload, $actorId): void {
    if ($command['action'] === 'save_settings' && (int) ($payload['id'] ?? 0) === $actorId) {
        unset($_SESSION['sess_user_language'], $_SESSION['sess_user_config_array'], $_SESSION['selected_theme']);
    }
});
if (!$ended) {
    $status = 'failed';
    $result = [];
}

\Kadupul\LegacyWorker\finish_identity_command(USER_ADMIN_MARKER, $status, $result);
