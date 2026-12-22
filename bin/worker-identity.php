<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Steps that the account profile, user and user group workers share: the
// command, the browser session, the administrator check and the permission and
// settings tabs. The name is not legacy-*.php, so the worker runner refuses to
// start it as a worker.

namespace Kadupul\LegacyWorker;

use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionAssociations;
use Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionRealms;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/worker-io.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require_once __DIR__ . '/../src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php';

/**
 * Reads the command and checks its shape, or ends the worker as failed.
 *
 * @param list<string> $actions
 * @return array{actor: int, action: string, payload: array<mixed>, database?: mixed, session_id?: mixed, session_path?: mixed, server?: mixed}
 */
function read_identity_command(string $marker, array $actions): array
{
    try {
        $command = read_json_command(STDIN, 131_072, 16);
    } catch (\Throwable) {
        fail_identity_command($marker);
    }
    if (!is_array($command)
        || !is_int($command['actor'] ?? null)
        || $command['actor'] < 1
        || !is_string($command['action'] ?? null)
        || !in_array($command['action'], $actions, true)
        || !is_array($command['payload'] ?? null)) {
        fail_identity_command($marker);
    }

    return $command;
}

/** @param array<mixed> $command */
function uses_main_database(array $command): bool
{
    return ($command['database'] ?? 'web') === 'main';
}

function fail_identity_command(string $marker): never
{
    end_output_buffers(ob_end_clean(...));
    echo $marker . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

/**
 * Prints the result as the only output and ends the worker.
 *
 * @param array<string, mixed> $result
 */
function finish_identity_command(string $marker, string $status, array $result): never
{
    if (!end_output_buffers(ob_end_clean(...))) {
        $status = 'failed';
        $result = [];
    }
    echo $marker . '=' . json_encode(['status' => $status] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    exit($status === 'ok' ? 0 : 1);
}

/**
 * Gives the bootstrap the browser's address, agent and scheme.
 *
 * @param array<mixed> $command
 */
function forward_browser_request(array $command): void
{
    $server = is_array($command['server'] ?? null) ? $command['server'] : [];
    foreach (['HTTPS', 'REMOTE_ADDR', 'HTTP_USER_AGENT'] as $key) {
        if (is_string($server[$key] ?? null) && !str_contains($server[$key], "\0")) {
            $_SERVER[$key] = $server[$key];
        }
    }
}

/**
 * Opens the browser session that the command names, if it belongs to the actor.
 * The caller decides which actions may open it, and must refuse a command that
 * names a session which did not open.
 *
 * @param array<mixed> $command
 * @param string $name the configured session name
 * @param bool $database whether sessions are stored in the database
 * @param bool $online whether the main server answers, without which its sessions cannot be read
 * @return array{id: string, open: bool, database: bool} database: whether this session is stored in the database
 */
function resume_browser_session(array $command, int $actorId, bool $allowed, string $name, bool $database, bool $online): array
{
    $session = ['id' => is_string($command['session_id'] ?? null) ? $command['session_id'] : '', 'open' => false, 'database' => false];
    if (!$allowed
        || preg_match('/\A[a-zA-Z0-9,-]{22,256}\z/D', $session['id']) !== 1
        || session_status() !== PHP_SESSION_NONE) {
        return $session;
    }
    if ($database) {
        if (!db_table_exists('sessions') || !$online) {
            return $session;
        }
        defined('KADUPUL_BROWSER_COMPATIBILITY') || define('KADUPUL_BROWSER_COMPATIBILITY', true);
        require_once __DIR__ . '/../include/session.php';
        $session['database'] = true;
        restore_session_client($session['id']);
    } elseif (is_string($command['session_path'] ?? null) && $command['session_path'] !== '') {
        session_save_path($command['session_path']);
    }
    session_name($name);
    session_id($session['id']);
    if (@session_start(['use_strict_mode' => false, 'use_cookies' => false])) {
        if ((int) ($_SESSION['sess_user_id'] ?? 0) === $actorId) {
            $session['open'] = true;
        } else {
            session_abort();
        }
    }

    return $session;
}

/** The database handler stores the client with the session, so a command without one keeps the stored client. */
function restore_session_client(string $sessionId): void
{
    if (isset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REMOTE_ADDR'])) {
        return;
    }
    $stored = db_fetch_row_prepared('SELECT user_agent, remote_addr FROM sessions WHERE id = ?', [$sessionId]);
    foreach (['HTTP_USER_AGENT' => 'user_agent', 'REMOTE_ADDR' => 'remote_addr'] as $key => $column) {
        if (!isset($_SERVER[$key]) && is_string($stored[$column] ?? null) && $stored[$column] !== '') {
            $_SERVER[$key] = $stored[$column];
        }
    }
}

/**
 * Writes the resumed session back after a successful command, and drops its
 * changes after any other.
 *
 * @param array{id: string, open: bool, database: bool} $session
 * @param \Closure(): void $beforeWrite what the worker still changes in the session
 * @return bool false when the session could not be written, so the command failed
 */
function end_browser_session(array $session, bool $succeeded, \Closure $beforeWrite): bool
{
    if (!$session['open'] || session_status() !== PHP_SESSION_ACTIVE) {
        return true;
    }
    if (!$succeeded) {
        @session_abort();

        return true;
    }
    try {
        $beforeWrite();
        BrowserWorkerSession::close();

        return !$session['database'] || cacti_db_session_write_confirmed($session['id']);
    } catch (\Throwable) {
        return false;
    }
}

/**
 * The view and policy columns that users and user groups share, as their revisions record them.
 *
 * @param array<string, mixed> $row
 * @return array<string, int|string>
 */
function access_revision_fields(array $row, string $shownDefault): array
{
    $fields = ['graph_settings' => (string) ($row['graph_settings'] ?? '')];
    foreach (['show_tree', 'show_list', 'show_preview'] as $view) {
        $fields[$view] = (string) ($row[$view] ?? $shownDefault);
    }
    foreach (['login_opts', 'policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'] as $option) {
        $fields[$option] = (int) ($row[$option] ?? 1);
    }

    return $fields;
}

/**
 * User and user group administration needs an enabled, unlocked account with
 * console access that holds realm 1 itself: a group cannot grant realm 1.
 */
function require_user_administrator(int $actorId): void
{
    $actor = db_fetch_row_prepared('SELECT id, enabled, locked FROM user_auth WHERE id = ?', [$actorId]);
    $directRealm = db_fetch_cell_prepared('SELECT 1 FROM user_auth_realm WHERE user_id = ? AND realm_id = 1', [$actorId]);
    if (!cacti_sizeof($actor)
        || ($actor['enabled'] ?? '') !== 'on'
        || ($actor['locked'] ?? '') === 'on'
        || !$directRealm
        || !is_realm_allowed(8, $actorId)) {
        throw new \RuntimeException('Access denied.');
    }
}

/**
 * The realms tab, by role. A group never grants realm 1, so its tab leaves that realm out.
 *
 * @return list<array{title: string, items: list<array{id: int, label: string, checked: bool}>}>
 */
function realm_sections(bool $group, int $id): array
{
    $realms = $GLOBALS['user_auth_realms'] ?? null;
    $roles = $GLOBALS['user_auth_roles'] ?? null;
    $selected = PermissionRealms::selected($group, $id);
    if (!is_array($roles) || !is_array($realms)) {
        // Saving a form without realms would remove every one that is granted.
        throw new \RuntimeException('The realm definitions are unavailable.');
    }
    if ($group) {
        unset($realms[1]);
    }
    $item = static fn(int $realm): array => [
        'id' => $realm,
        'label' => (string) $realms[$realm],
        'checked' => isset($selected[$realm]),
    ];

    $sections = [];
    $categorized = [];
    foreach ($roles as $role => $roleRealms) {
        if (!is_string($role) || !is_array($roleRealms)) {
            continue;
        }
        $items = [];
        foreach ($roleRealms as $realm) {
            if (isset($realms[(int) $realm])) {
                $categorized[(int) $realm] = true;
                $items[] = $item((int) $realm);
            }
        }
        if ($items !== []) {
            $sections[] = ['title' => $role, 'items' => $items];
        }
    }
    $others = [];
    foreach (array_keys($realms) as $realm) {
        if (!isset($categorized[(int) $realm])) {
            $others[] = $item((int) $realm);
        }
    }
    if ($others !== []) {
        $sections[] = ['title' => __('Other Realms'), 'items' => $others];
    }
    $links = external_link_realms($selected);
    if ($links !== []) {
        $sections[] = ['title' => __('External Link Permissions'), 'items' => $links];
    }

    return $sections;
}

/**
 * Every external link has a realm of its own, 10000 above its id. Saving the
 * realms of a user or group replaces all of them, so each link has to be offered.
 *
 * @param array<int|string, mixed> $selected by realm that the user or group holds
 * @return list<array{id: int, label: string, checked: bool}>
 */
function external_link_realms(array $selected): array
{
    $places = ['CONSOLE' => __('Console'), 'TAB' => __('Top Tab'), 'FRONT' => __('Bottom Console'), 'FRONTTOP' => __('Top Console')];
    $items = [];
    foreach (db_fetch_assoc('SELECT id, title, style, extendedstyle FROM external_links ORDER BY sortorder') as $link) {
        $realm = (int) $link['id'] + 10000;
        $title = (string) $link['title'];
        if ($link['style'] === 'CONSOLE') {
            $title = ((string) $link['extendedstyle'] === '' ? __('External Links') : $link['extendedstyle']) . '/' . $title;
        } else {
            $title = ucfirst($title);
        }
        $items[] = ['id' => $realm, 'label' => ($places[$link['style']] ?? $link['style']) . ': ' . $title, 'checked' => isset($selected[$realm])];
    }

    return $items;
}

/**
 * The rows and default policy of a permission or membership tab. Any other tab has neither.
 *
 * @param array<string, mixed> $record the user or user group
 * @param mixed $filters the submitted list filters
 * @return array{permission_items: list<array<string, mixed>>, has_next_items: bool, policy_column: string, policy_value: int}
 */
function permission_tab(bool $group, array $record, string $tab, mixed $filters): array
{
    $id = (int) $record['id'];
    $filters = is_array($filters) ? $filters : [];
    [$permissions, $owner] = $group ? ['user_auth_group_perms', 'group_id'] : ['user_auth_perms', 'user_id'];
    $exception = "LEFT JOIN $permissions AS p ON p.$owner = ? AND p.type = ? AND p.item_id =";

    [$type, $policyColumn] = match ($tab) {
        'permsg' => [1, 'policy_graphs'],
        'permstr' => [2, 'policy_trees'],
        'permsd' => [3, 'policy_hosts'],
        'permste' => [4, 'policy_graph_templates'],
        default => [0, ''],
    };
    $query = match ($tab) {
        'permsgr' => [
            'SELECT g.id, g.name, g.description AS detail, m.user_id AS associated
             FROM user_auth_group AS g
             LEFT JOIN user_auth_group_members AS m ON m.group_id = g.id AND m.user_id = ?
             WHERE 1 = 1',
            ['g.name', 'g.description'],
            'm.user_id',
            'g.name, g.id',
        ],
        'members' => [
            'SELECT u.id, u.username AS name, u.full_name AS detail, m.group_id AS associated
             FROM user_auth AS u
             LEFT JOIN user_auth_group_members AS m ON m.user_id = u.id AND m.group_id = ?
             WHERE 1 = 1',
            ['u.username', 'u.full_name'],
            'm.group_id',
            'u.username, u.id',
        ],
        'permsg' => [
            "SELECT gtg.local_graph_id AS id, gtg.title_cache AS name, COALESCE(gt.name, '') AS detail, p.item_id AS associated
             FROM graph_templates_graph AS gtg
             INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
             LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id
             $exception gtg.local_graph_id
             WHERE gtg.local_graph_id > 0",
            ['gtg.title_cache'],
            'p.item_id',
            'gtg.title_cache, gtg.local_graph_id',
        ],
        'permsd' => [
            "SELECT h.id, h.description AS name, h.hostname AS detail, p.item_id AS associated
             FROM host AS h
             $exception h.id
             WHERE h.deleted = ''",
            ['h.description', 'h.hostname'],
            'p.item_id',
            'h.description, h.id',
        ],
        'permste' => [
            "SELECT gt.id, gt.name, '' AS detail, p.item_id AS associated
             FROM graph_templates AS gt
             $exception gt.id
             WHERE 1 = 1",
            ['gt.name'],
            'p.item_id',
            'gt.name, gt.id',
        ],
        'permstr' => [
            "SELECT tr.id, tr.name, '' AS detail, p.item_id AS associated
             FROM graph_tree AS tr
             $exception tr.id
             WHERE 1 = 1",
            ['tr.name'],
            'p.item_id',
            'tr.name, tr.id',
        ],
        default => null,
    };
    if ($query === null) {
        return ['permission_items' => [], 'has_next_items' => false, 'policy_column' => '', 'policy_value' => 1];
    }

    [$rows, $more] = permission_page($type === 0 ? [$id] : [$id, $type], $filters, ...$query);
    $policy = $type === 0 ? 1 : (int) ($record[$policyColumn] ?? 1);
    $access = [];
    if ($tab === 'permsg') {
        require_once __DIR__ . '/worker-graph-access.php';
        $graphIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $access = $group ? group_graph_access($id, $graphIds) : user_graph_access($id, $graphIds);
    }

    $items = [];
    foreach ($rows as $row) {
        $associated = $row['associated'] !== null;
        $items[] = [
            'id' => (int) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'detail' => (string) ($row['detail'] ?? ''),
            'associated' => $associated,
        ] + match (true) {
            $type === 0 => ['effective' => $associated ? __('Member') : __('Non-Member')],
            $tab === 'permsg' => $access[(int) $row['id']] ?? ['effective' => __('Unknown'), 'reason' => ''],
            // A policy of 1 grants everything but its exceptions, and 2 grants only them.
            default => ['effective' => $associated === ($policy !== 1) ? __('Granted') : __('Restricted'), 'reason' => ''],
        };
    }

    return ['permission_items' => $items, 'has_next_items' => $more, 'policy_column' => $policyColumn, 'policy_value' => $policy];
}

/**
 * One page of at most 30 rows, and whether another follows.
 *
 * @param list<int> $params for the joins of $select
 * @param array<mixed> $filters
 * @param list<string> $searched the columns that a text filter matches
 * @param string $associated the column that is NULL on a row that is not associated
 * @return array{list<array<string, mixed>>, bool}
 */
function permission_page(array $params, array $filters, string $select, array $searched, string $associated, string $order): array
{
    $search = is_string($filters['filter'] ?? null) ? trim($filters['filter']) : '';
    $page = is_int($filters['page'] ?? null) && $filters['page'] >= 1 ? $filters['page'] : 1;
    $limit = 30;

    if ($search !== '') {
        $select .= ' AND (' . implode(' LIKE ? OR ', $searched) . ' LIKE ?)';
        array_push($params, ...array_fill(0, count($searched), '%' . $search . '%'));
    }
    if (($filters['associated'] ?? '') === 'true') {
        $select .= " AND $associated IS NOT NULL";
    }
    $rows = db_fetch_assoc_prepared("$select ORDER BY $order LIMIT " . ($limit + 1) . ' OFFSET ' . (($page - 1) * $limit), $params);

    return [array_slice($rows, 0, $limit), count($rows) > $limit];
}

/**
 * Adds or removes permission exceptions or memberships through the request that lib/ reads.
 *
 * @param string $flag the submitted field that names the kind of item
 * @param array<mixed> $itemIds
 */
function change_associations(bool $group, int $id, string $flag, string $operation, array $itemIds): void
{
    $_POST = [
        'id' => (string) $id,
        $flag => '1',
        'drp_action' => $operation === 'add' ? '1' : '2',
    ];
    foreach ($itemIds as $itemId) {
        if (is_int($itemId) && $itemId > 0) {
            $_POST['chk_' . $itemId] = 'on';
        }
    }
    $_REQUEST = $_POST;
    // It undoes a refused change and reports it only as message 2.
    unset($_SESSION['sess_messages'][2]);
    PermissionAssociations::apply($group, array_keys($_POST));
    if (isset($_SESSION['sess_messages'][2])) {
        throw new \RuntimeException('Permission change could not be persisted.');
    }
}

/**
 * Lets plugins change the row about to be saved, or refuse it by raising an error field.
 *
 * @param array<string, mixed> $save
 * @return array<string, mixed>|null null when a plugin refused
 */
function plugin_changed_row(string $hook, array $save): ?array
{
    unset($_SESSION['sess_error_fields']);
    $save = api_plugin_hook_function($hook, $save);

    return is_error_message() ? null : $save;
}

/**
 * Gives a plugin the form that it posted to the old page, as the request it was.
 *
 * @param array<mixed> $payload
 * @return bool false when the plugin raised an error field
 */
function submit_plugin_form(string $hook, array $payload): bool
{
    $_GET = is_array($payload['query'] ?? null) ? $payload['query'] : [];
    $_POST = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $_REQUEST = array_replace($_GET, $_POST);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    unset($_SESSION['sess_error_fields']);
    api_plugin_hook($hook);

    return !is_error_message();
}

/**
 * Applies a bulk action to one record after another. A failure ends it, and
 * $changed then holds the records that were already changed.
 *
 * @param array<int, array<string, mixed>> $rows by id
 * @param \Closure(int, array<string, mixed>): mixed $change
 * @param list<int> $changed
 */
function change_each(array $rows, \Closure $change, array &$changed): void
{
    foreach ($rows as $id => $row) {
        $change($id, $row);
        $changed[] = $id;
    }
}

/**
 * What a bulk action that did not succeed had done before it stopped.
 *
 * @param list<int> $changed
 * @param list<array{id: int, name: string, message: string}> $skipped
 * @return array{changed?: list<int>, skipped?: list<array{id: int, name: string, message: string}>}
 */
function unfinished_selection(string $status, array $changed, array $skipped): array
{
    return $status === 'ok' || ($changed === [] && $skipped === []) ? [] : ['changed' => $changed, 'skipped' => $skipped];
}

/** Enables or disables a user or user group, and fails when the database did not store it. */
function set_enabled(bool $group, int $id, bool $enabled): void
{
    match (true) {
        $group && $enabled => user_group_enable($id),
        $group => user_group_disable($id),
        $enabled => user_enable($id),
        default => user_disable($id),
    };
    if ((string) db_fetch_cell_prepared('SELECT enabled FROM ' . ($group ? 'user_auth_group' : 'user_auth') . ' WHERE id = ?', [$id]) !== ($enabled ? 'on' : '')) {
        throw new \RuntimeException('The database did not store the change.');
    }
}

/**
 * Runs the steps of one write. When a step refuses, or the database refuses a
 * statement, none of them stays stored.
 *
 * @param list<string> $tables that the steps write
 * @param \Closure(\PDO): mixed $steps throws to refuse
 */
function all_or_nothing(array $tables, \Closure $steps): void
{
    $unit = auth_membership_begin($tables);
    try {
        $steps($unit['db']);
        auth_membership_finish($unit, true);
    } catch (\Throwable $error) {
        auth_membership_finish($unit, false);
        throw $error;
    }
}

/**
 * Stores the settings of an account, all or none. Like removing or copying an
 * account it takes the row of the account first: two such changes then wait for
 * each other and do not end in a deadlock.
 *
 * It has to be the last write of a command, because no statement that fails
 * after it is tried again.
 *
 * @param \Closure(): mixed $steps throws to refuse
 */
function store_account_settings(int $userId, \Closure $steps): void
{
    // Without it the settings functions of lib/ go on after a statement that failed.
    define('KADUPUL_THROW_DATABASE_ERRORS', true);
    all_or_nothing(['user_auth', 'settings_user'], static function (\PDO $db) use ($userId, $steps): void {
        auth_membership_lock_users([$userId], true, $db);
        $steps();
    });
}

/**
 * Replaces the realms of a user or user group, all or none, while the record is locked against its removal.
 *
 * @param array<int, int> $realmIds
 */
function replace_realms(bool $group, int $id, array $realmIds): void
{
    [$parent, $table, $owner] = $group
        ? ['user_auth_group', 'user_auth_group_realm', 'group_id']
        : ['user_auth', 'user_auth_realm', 'user_id'];
    all_or_nothing([$parent, $table], static function (\PDO $db) use ($group, $id, $realmIds, $table, $owner): void {
        if ($group) {
            isset(auth_membership_lock_groups([$id], $db)[$id]) || throw new \RuntimeException('The User Group was removed.');
        } else {
            auth_membership_lock_users([$id], true, $db);
        }
        auth_membership_execute($db, "DELETE FROM $table WHERE $owner = ?", [$id]);
        foreach ($realmIds as $realmId) {
            auth_membership_execute($db, "REPLACE INTO $table ($owner, realm_id) VALUES (?, ?)", [$id, $realmId]);
        }
    });
}

/**
 * Runs a change that plugins hear of once it is committed: a listener that
 * fails must not report the change as failed.
 *
 * @param \Closure(): mixed $change the change and its listeners
 * @param \Closure(): bool $stored whether the database holds the change
 */
function survive_listeners(string $what, \Closure $change, \Closure $stored): void
{
    try {
        $change();
    } catch (\Throwable $error) {
        if (!$stored()) {
            throw $error;
        }
        cacti_log('WARNING: A plugin listener failed after a ' . $what . ' (' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'AUTH');
    }
}

/** @param \Closure(): mixed $remove the removal of a user or user group, and its listeners */
function remove_principal(bool $group, int $id, \Closure $remove): void
{
    survive_listeners(
        ($group ? 'User Group' : 'User') . ' was removed',
        $remove,
        static fn(): bool => (string) db_fetch_cell_prepared('SELECT COUNT(*) FROM ' . ($group ? 'user_auth_group' : 'user_auth') . ' WHERE id = ?', [$id]) === '0',
    );
}

/** The permission epoch of an account, which every copy onto it advances; '' without the account. */
function account_epoch(string $username, int $realm): string
{
    return (string) db_fetch_cell_prepared('SELECT reset_perms FROM user_auth WHERE username = ? AND realm = ?', [$username, $realm]);
}

/**
 * Copies an account onto a new or an existing one.
 *
 * @param array<string, string> $overrides
 */
function copy_account(string $source, int $sourceRealm, string $target, int $targetRealm, bool $overwrite, array $overrides = []): void
{
    $before = account_epoch($target, $targetRealm);
    $copied = null;
    survive_listeners(
        'User was copied',
        static function () use ($source, $sourceRealm, $target, $targetRealm, $overwrite, $overrides, &$copied): void {
            $copied = user_copy($source, $target, $sourceRealm, $targetRealm, $overwrite, $overrides);
        },
        static function () use ($target, $targetRealm, $before): bool {
            // An account that cannot be read is not known to be copied.
            $after = account_epoch($target, $targetRealm);

            return $after !== '' && $after !== $before;
        },
    );
    if ($copied === false) {
        throw new \RuntimeException('User copy failed.');
    }
}

/** @return array<string, string> an account's own settings, without its session binding */
function stored_user_settings(int $userId): array
{
    $stored = [];
    foreach (db_fetch_assoc_prepared('SELECT name, value FROM settings_user WHERE user_id = ?', [$userId]) as $row) {
        if (is_string($row['name'] ?? null) && $row['name'] !== 'auth_credential_generation') {
            $stored[$row['name']] = (string) ($row['value'] ?? '');
        }
    }

    return $stored;
}

/**
 * The settings tab of a user or user group. It leaves out passwords and any control it cannot draw.
 *
 * @param array<string, string> $stored
 * @return list<array{key: string, title: string, fields: list<array<string, mixed>>}>
 */
function principal_setting_sections(array $stored): array
{
    return setting_sections($GLOBALS['settings_user'] ?? null, static function (string $name, string $method, array $field) use ($stored): ?array {
        $control = setting_control($method, $field, $stored);
        if ($method === 'textbox_password' || ($control === null && !in_array($method, ['textbox', 'font'], true))) {
            return null;
        }
        $control ??= ['kind' => 'text', 'choices' => [], 'items' => []];

        return [
            'name' => $name,
            'label' => setting_label($name, $field),
            'kind' => $control['kind'],
            'value' => $stored[$name] ?? setting_default($field),
            'max_length' => setting_max_length($field),
            'choices' => $control['choices'],
            'items' => $control['items'],
        ];
    });
}

/**
 * The user settings that a form offers: the fonts only while the system does not set them.
 *
 * @param mixed $settings the settings_user definitions
 * @return array<mixed>
 */
function offered_settings(mixed $settings): array
{
    $settings = is_array($settings) ? $settings : [];
    if ((int) read_config_option('font_method') === 1) {
        unset($settings['fonts']);
    }

    return $settings;
}

/**
 * The user settings that a save writes. Of a section that the form leaves out
 * it takes only what was submitted: the rest was not cleared, but never shown.
 *
 * @param mixed $settings the settings_user definitions
 * @param mixed $submitted
 * @return array<mixed>
 */
function saved_settings(mixed $settings, mixed $submitted): array
{
    $settings = is_array($settings) ? $settings : [];
    foreach (array_diff_key($settings, offered_settings($settings)) as $section => $definitions) {
        $settings[$section] = array_intersect_key(is_array($definitions) ? $definitions : [], is_array($submitted) ? $submitted : []);
    }

    return $settings;
}

/**
 * User settings by section, without empty sections, spacers, hidden fields and the session binding.
 *
 * @param mixed $settings the settings_user definitions
 * @param \Closure(string, string, array<mixed>): ?array<string, mixed> $draw what to show for a name, method and definition, or null to leave the field out
 * @return list<array{key: string, title: string, fields: list<array<string, mixed>>}>
 */
function setting_sections(mixed $settings, \Closure $draw): array
{
    $titles = $GLOBALS['tabs_graphs'] ?? null;
    $sections = [];
    foreach (offered_settings($settings) as $key => $definitions) {
        if (!is_string($key) || !is_array($definitions)) {
            continue;
        }
        $fields = [];
        foreach ($definitions as $name => $field) {
            if (!is_string($name) || $name === 'auth_credential_generation' || !is_array($field)) {
                continue;
            }
            $method = is_string($field['method'] ?? null) ? $field['method'] : 'textbox';
            $drawn = in_array($method, ['spacer', 'hidden'], true) ? null : $draw($name, $method, $field);
            if ($drawn !== null) {
                $fields[] = $drawn;
            }
        }
        if ($fields !== []) {
            $title = is_array($titles) && is_scalar($titles[$key] ?? null) ? (string) $titles[$key] : ucfirst($key);
            $sections[] = ['key' => $key, 'title' => $title, 'fields' => $fields];
        }
    }

    return $sections;
}

/**
 * The control of one setting, with its choices or checkboxes.
 *
 * @param array<mixed> $field
 * @param array<string, string> $stored
 * @return array{kind: string, choices: array<int|string, string>, items: list<array{name: string, label: string, checked: bool}>}|null
 *     null for a method that has no control but a text box
 */
function setting_control(string $method, array $field, array $stored): ?array
{
    $choices = [];
    $items = [];
    if ($method === 'checkbox_group' && is_array($field['items'] ?? null)) {
        foreach ($field['items'] as $name => $item) {
            if (is_string($name) && is_array($item)) {
                $items[] = [
                    'name' => $name,
                    'label' => setting_label($name, $item),
                    'checked' => ($stored[$name] ?? setting_default($item)) === 'on',
                ];
            }
        }
    } elseif ($method === 'drop_array' && is_array($field['array'] ?? null)) {
        $choices = array_replace(setting_none_choice($field), scalar_choices($field['array']));
    } elseif ($method === 'drop_language') {
        $choices = scalar_choices(get_installed_locales());
    } elseif ($method === 'drop_sql' && is_string($field['sql'] ?? null) && $field['sql'] !== '') {
        $choices = setting_none_choice($field);
        foreach (db_fetch_assoc($field['sql']) as $row) {
            if (isset($row['id'], $row['name']) && is_scalar($row['id']) && is_scalar($row['name'])) {
                $choices[(string) $row['id']] = (string) $row['name'];
            }
        }
    } elseif ($method === 'drop_color') {
        $choices['0'] = __('None');
        foreach (db_fetch_assoc('SELECT id, name, hex FROM colors ORDER BY hex') as $row) {
            $hex = '#' . (string) ($row['hex'] ?? '');
            $choices[(string) $row['id']] = trim((string) ($row['name'] ?? '')) !== '' ? (string) $row['name'] . ' (' . $hex . ')' : $hex;
        }
    } elseif ($method !== 'checkbox') {
        return null;
    }

    return [
        'kind' => in_array($method, ['checkbox', 'checkbox_group'], true) ? $method : 'select',
        'choices' => $choices,
        'items' => $items,
    ];
}

/**
 * @param array<mixed> $field
 * @return array<int|string, string>
 */
function setting_none_choice(array $field): array
{
    return is_scalar($field['none_value'] ?? null) ? ['0' => (string) $field['none_value']] : [];
}

/**
 * @param array<mixed> $values
 * @return array<int|string, string>
 */
function scalar_choices(array $values): array
{
    return array_map(strval(...), array_filter($values, is_scalar(...)));
}

/** @param array<mixed> $field */
function setting_label(string $name, array $field): string
{
    return is_scalar($field['friendly_name'] ?? null) ? (string) $field['friendly_name'] : $name;
}

/** @param array<mixed> $field */
function setting_default(array $field): string
{
    return is_scalar($field['default'] ?? null) ? (string) $field['default'] : '';
}

/** @param array<mixed> $field */
function setting_max_length(array $field): int
{
    return is_numeric($field['max_length'] ?? null) && (int) $field['max_length'] > 0 ? (int) $field['max_length'] : 255;
}

/**
 * Submitted settings as the browser form posts them: a checkbox that is not on
 * is absent, and the session binding is never accepted.
 *
 * @param mixed $settings the settings_user definitions
 * @param mixed $submitted
 * @return array<string, string>
 */
function posted_settings(mixed $settings, mixed $submitted): array
{
    $checkboxes = [];
    foreach (is_array($settings) ? $settings : [] as $definitions) {
        foreach (is_array($definitions) ? $definitions : [] as $name => $field) {
            if (!is_string($name) || !is_array($field)) {
                continue;
            }
            $method = $field['method'] ?? '';
            if ($method === 'checkbox') {
                $checkboxes[$name] = true;
            } elseif ($method === 'checkbox_group' && is_array($field['items'] ?? null)) {
                $checkboxes += array_fill_keys(array_filter(array_keys($field['items']), is_string(...)), true);
            }
        }
    }

    $posted = [];
    foreach (is_array($submitted) ? $submitted : [] as $name => $value) {
        if (is_string($name) && $name !== 'auth_credential_generation' && is_scalar($value)
            && (!isset($checkboxes[$name]) || (string) $value === 'on')) {
            $posted[$name] = (string) $value;
        }
    }

    return $posted;
}
