<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Every anonymous visitor shares the guest account, so Edit Profile must not
 * let one of them rewrite what the others see.
 */

require_once dirname(__DIR__, 3) . '/Helpers/AuthEntryProbe.php';

function guest_profile_scenario(string $page, array $session): array
{
    return array(
        'page' => $page,
        'guest_account' => true,
        'session' => $session,
        'config' => array('auth_method' => 1, 'guest_user' => 'guest'),
        'users' => array(
            array('id' => 1, 'username' => 'admin', 'realm' => 0, 'enabled' => 'on', 'locked' => '', 'password' => 'stored-hash'),
            array('id' => 3, 'username' => 'guest', 'realm' => 0, 'enabled' => 'on', 'locked' => '', 'password' => ''),
        ),
        'realm_filenames' => array('auth_profile.php' => -1, 'graph_view.php' => -1),
    );
}

test('an anonymous visitor is sent to the login page instead of the guest profile', function () {
    $result = auth_entry_probe_run(guest_profile_scenario('auth_profile.php', array()));

    expect($result['events'])->toContain('login_page')
        ->and($result['session'])->not->toHaveKey('sess_user_id')
        ->and($result['page_continued'])->toBeFalse();
});

test('a guest session loses its credentials on the profile page', function () {
    $result = auth_entry_probe_run(guest_profile_scenario('auth_profile.php', array('sess_user_id' => '3')));

    expect($result['events'])->toContain('session_destroy')
        ->and($result['events'])->toContain('login_page')
        ->and($result['session'])->not->toHaveKey('sess_user_id')
        ->and($result['page_continued'])->toBeFalse();
});

test('a signed-in user still reaches their own profile', function () {
    $result = auth_entry_probe_run(guest_profile_scenario('auth_profile.php', array('sess_user_id' => 1)));

    expect($result['page_continued'])->toBeTrue()
        ->and($result['session']['sess_user_id'])->toBe(1)
        ->and($result['events'])->not->toContain('login_page');
});

test('guest pages other than the profile still admit anonymous visitors', function () {
    $result = auth_entry_probe_run(guest_profile_scenario('graph_view.php', array()));

    expect($result['page_continued'])->toBeTrue()
        ->and((string) $result['session']['sess_user_id'])->toBe('3');
});

/*
 * A guest page still belongs to a realm. Neither the guest account nor a
 * signed-in user may open it without that realm.
 */
function guest_page_realm_scenario(array $session, array $realms): array
{
    $scenario = guest_profile_scenario('graph_view.php', $session);
    $scenario['realm_filenames'] = array('graph_view.php' => 7);
    $scenario['realms'] = $realms;

    return $scenario;
}

test('a signed-in user without the page realm is refused on a guest page', function () {
    $result = auth_entry_probe_run(guest_page_realm_scenario(array('sess_user_id' => 1), array(array(3, 7))));

    expect($result['page_continued'])->toBeFalse()
        ->and($result['events'])->toContain('error_page');
});

test('the guest account without the page realm is refused on a guest page', function () {
    $result = auth_entry_probe_run(guest_page_realm_scenario(array(), array(array(1, 7))));

    expect($result['page_continued'])->toBeFalse()
        ->and($result['events'])->toContain('error_page');
});

test('the page realm admits the guest account and signed-in users on a guest page', function (array $session, int $user_id) {
    $result = auth_entry_probe_run(guest_page_realm_scenario($session, array(array($user_id, 7))));

    expect($result['page_continued'])->toBeTrue()
        ->and((int) $result['session']['sess_user_id'])->toBe($user_id);
})->with(array(
    'guest' => array(array(), 3),
    'signed-in user' => array(array('sess_user_id' => 1), 1),
));
