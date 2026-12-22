<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * A live session caches its realms and tree permissions and drops the cache
 * only when user_auth.reset_perms changes. Deleting a group must therefore
 * reset the members it had, or a user keeps revoked access until they log out.
 * UserAdminWorkerNativeTest and UserGroupAdminWorkerNativeTest cover the
 * membership, policy and permission changes of the two pages.
 */

require_once dirname(__DIR__, 3) . '/Helpers/AdminActionProbe.php';

test('deleting a group resets the members it had', function () {
    $result = admin_action_probe_run(array(
        'page' => 'lib/user_group_admin.php',
        'functions' => array('user_group_remove'),
        'answers' => array(
            array('cell', '/SELECT id FROM user_auth_group WHERE id = \? FOR UPDATE/', 5, array(5)),
            array('assoc', '/SELECT user_id FROM user_auth_group_members WHERE group_id = \?(?: FOR UPDATE)?/', array(array('user_id' => 42), array('user_id' => 43)), array(5)),
        ),
        'call' => 'user_group_remove(5)',
    ));

    $deleted = admin_action_probe_writes($result, '/^DELETE FROM user_auth_group_members/');

    expect(array_column($result['executed'], 'sql')[0])->toBe('BEGIN')
        ->and(array_column($result['executed'], 'sql')[count($result['executed']) - 1])->toBe('COMMIT')
        ->and($deleted)->toHaveCount(1)
        ->and($result['resets'])->toBe(array('user:42', 'user:43'));
});

test('deleting a group without members resets nobody', function () {
    $result = admin_action_probe_run(array(
        'page' => 'lib/user_group_admin.php',
        'functions' => array('user_group_remove'),
        'call' => 'user_group_remove(5)',
    ));

    expect($result['resets'])->toBe(array());
});
