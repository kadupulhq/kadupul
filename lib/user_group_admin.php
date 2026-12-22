<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * The bulk actions of bin/legacy-user-group-admin.php. Symfony serves the User
 * Group pages.
 */

function user_group_disable($id)
{
    db_execute_prepared("UPDATE user_auth_group SET enabled = '' WHERE id = ?", array($id));

    reset_group_perms($id);
}

function user_group_enable($id)
{
    db_execute_prepared("UPDATE user_auth_group SET enabled = 'on' WHERE id = ?", array($id));

    reset_group_perms($id);
}

function user_group_remove($id)
{
    // A new member can commit between discovery and the group lock. Retry
    // outside the rolled-back unit rather than acquiring a user out of order.
    $known = array();
    $retry_error = null;
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $unit = auth_membership_begin(array('user_auth', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_auth_group_perms', 'user_auth_two_factor_policy'));
        $finished = false;
        try {
            $discovered = auth_membership_rows($unit['db'], 'SELECT user_id FROM user_auth_group_members WHERE group_id = ?', array($id));
            $known = array_unique(array_merge($known, array_column($discovered, 'user_id')));
            auth_membership_lock_users($known, false, $unit['db']);
            if (!isset(auth_membership_lock_groups(array($id), $unit['db'])[$id])) {
                auth_membership_finish($unit, false);
                return;
            }
            $lock = $unit['db']->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $users = array_column(auth_membership_rows($unit['db'], 'SELECT user_id FROM user_auth_group_members WHERE group_id = ?' . $lock, array($id)), 'user_id');
            if (array_diff($users, $known)) {
                $known = array_unique(array_merge($known, $users));
                auth_membership_finish($unit, false);
                $finished = true;
                if (!$unit['owned']) {
                    throw new RuntimeException('Concurrent membership change requires retry outside caller transaction');
                }
                continue;
            }
            foreach (array('user_auth_group_members', 'user_auth_group_realm', 'user_auth_group_perms', 'user_auth_two_factor_policy') as $table) {
                auth_membership_execute($unit['db'], 'DELETE FROM ' . $table . ' WHERE group_id = ?', array($id));
            }
            auth_membership_execute($unit['db'], 'DELETE FROM user_auth_group WHERE id = ?', array($id));
            auth_membership_reset_users($unit, $users, false);
            auth_membership_finish($unit, true);
            return;
        } catch (Throwable $error) {
            if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1020 && $unit['db']->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                // A successful read refreshes PDO's server transaction status:
                // MariaDB may have aborted the transaction on the failed read.
                try {
                    $unit['db']->query('SELECT 1')->closeCursor();
                } catch (Throwable $status_error) {
                    throw $error;
                }
            }
            if (!$finished && $unit['db']->inTransaction()) {
                auth_membership_finish($unit, false);
            }
            // MariaDB can require a transaction restart when the locking read
            // encounters a row inserted after the discovery snapshot.
            if ($unit['owned'] && !$unit['db']->inTransaction() && $error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1020) {
                $retry_error = $error;
                continue;
            }
            throw $error;
        }
    }
    throw $retry_error ?? new RuntimeException('Group membership changed repeatedly during removal');
}

function user_group_copy($id, $prefix = 'New Group', ?string &$validation_error = null)
{
    static $count = 1;
    $name = $prefix . ' ' . $count;
    $validation_error = null;
    if (strlen($name) > 20) {
        $validation_error = __('The copied Group Name must not exceed 20 characters, including the numeric suffix.');
        return false;
    }

    // A copied group gets the same character rule as an edited one. The caller
    // checks the prefix, and only this function sees the generated name.
    if (!preg_match('/^[A-Za-z0-9._\\\\@ -]+$/', $name)) {
        return false;
    }

    $unit = null;
    try {
        $unit = auth_membership_begin(array('user_auth_group', 'user_auth_group_perms', 'user_auth_group_realm'));
        $db = $unit['db'];
        if (!isset(auth_membership_lock_groups(array($id), $db)[(int) $id])) {
            throw new RuntimeException('Copy source group is unavailable');
        }
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $fields = array('description', 'graph_settings', 'login_opts', 'show_tree', 'show_list', 'show_preview', 'policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates', 'enabled');
        $source = auth_membership_rows($db, 'SELECT ' . implode(', ', $fields) . ' FROM user_auth_group WHERE id = ?' . $lock, array($id));
        if (count($source) !== 1) {
            throw new RuntimeException('Copy source group is unavailable');
        }
        $perms = auth_membership_rows($db, 'SELECT item_id, type FROM user_auth_group_perms WHERE group_id = ? ORDER BY item_id, type' . $lock, array($id));
        $realms = auth_membership_rows($db, 'SELECT realm_id FROM user_auth_group_realm WHERE group_id = ? ORDER BY realm_id' . $lock, array($id));
        $values = array_merge(array($name), array_values($source[0]));
        $columns = array_merge(array('name'), $fields);
        auth_membership_execute($db, 'INSERT INTO user_auth_group (' . implode(', ', $columns) . ') VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')', $values);
        $group_id = $db->lastInsertId();
        if (!is_string($group_id) || !ctype_digit($group_id) || (float) $group_id < 1 || (float) $group_id > 4294967295) {
            throw new RuntimeException('Copied group identity was not confirmed');
        }
        $stored = auth_membership_rows($db, 'SELECT ' . implode(', ', $columns) . ' FROM user_auth_group WHERE id = ?', array($group_id));
        if (count($stored) !== 1 || array_values($stored[0]) !== $values) {
            throw new RuntimeException('Copied group policy was not confirmed');
        }
        foreach ($perms as $permission) {
            auth_membership_execute($db, 'INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (?, ?, ?)', array($group_id, $permission['item_id'], $permission['type']));
        }
        foreach ($realms as $realm) {
            auth_membership_execute($db, 'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (?, ?)', array($group_id, $realm['realm_id']));
        }
        if (auth_membership_rows($db, 'SELECT item_id, type FROM user_auth_group_perms WHERE group_id = ? ORDER BY item_id, type', array($group_id)) !== $perms || auth_membership_rows($db, 'SELECT realm_id FROM user_auth_group_realm WHERE group_id = ? ORDER BY realm_id', array($group_id)) !== $realms) {
            throw new RuntimeException('Copied group grants were not confirmed');
        }
        auth_membership_finish($unit, true);
        $count++;
        return true;
    } catch (Throwable $error) {
        if ($unit !== null && $unit['db']->inTransaction()) {
            try {
                auth_membership_finish($unit, false);
            } catch (Throwable $cleanup_error) {
                throw $error;
            }
        }
        return false;
    }
}
