<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AuthenticationHookInventory;

// Pins every plugin hook the login, logout, password-change and profile flows
// fire, and the inventory that lists them. ADR 0010 forbids adding, renaming or
// reordering one while those flows move to Symfony Security, so a new call site
// here must be a deliberate change to this list and to the inventory.

const FUNCTION_NAME = 'api_plugin_hook_function';
const ACTION = 'api_plugin_hook';
/** Files read in full: any hook call in them belongs to the authentication surface. */
const AUTH_FILES = [
    'auth_login.php' => [
        'custom_login' => FUNCTION_NAME,
        'login_title' => FUNCTION_NAME,
        'login_before' => FUNCTION_NAME,
        'login_realms' => FUNCTION_NAME,
        'login_after' => ACTION,
    ],
    'login.php' => [],
    'logout.php' => [
        'custom_logout_message' => FUNCTION_NAME,
    ],
    'auth_changepassword.php' => [
        'custom_password' => FUNCTION_NAME,
        'change_password_title' => FUNCTION_NAME,
    ],
    'auth_profile.php' => [],
    'lib/auth_profile.php' => [
        'auth_profile_update_data' => FUNCTION_NAME,
        'auth_profile_reset' => ACTION,
        'auth_profile_reset_value' => FUNCTION_NAME,
        'auth_profile_save' => ACTION,
    ],
    'bin/legacy-account-profile.php' => [
        'auth_profile_tabs' => FUNCTION_NAME,
        'auth_profile_run_action' => FUNCTION_NAME,
    ],
    'include/auth.php' => [
        'auth_alternate_realms' => FUNCTION_NAME,
        'custom_denied' => FUNCTION_NAME,
    ],
    'include/session.php' => [],
    'lib/ldap.php' => [],
];
/** lib/auth.php also holds the permission code, so only the login-related hooks are pinned. */
const LIB_AUTH = [
    'copy_user' => FUNCTION_NAME,
    'user_remove' => FUNCTION_NAME,
    'login_process' => FUNCTION_NAME,
    'login_options_navigate' => FUNCTION_NAME,
    // auth_end_session() owns the teardown for logout.php and server-side logouts.
    'logout_pre_session_destroy' => ACTION,
    'logout_post_session_destroy' => ACTION,
];
/** Hooks the login flow reaches through shared helpers. */
const HELPER_HOOKS = [
    'lib/functions.php' => [
        'get_template_account' => FUNCTION_NAME,
        'nav_login_before' => ACTION,
        'nav_login_after' => ACTION,
    ],
];

test('authentication files fire only the listed hooks', function (): void {
    foreach (AUTH_FILES as $file => $expected) {
        expect(sorted(hooks($file)))->toBe(sorted($expected), $file);
    }
});

test('lib auth fires the listed login hooks', function (): void {
    $found = hooks('lib/auth.php');
    foreach (LIB_AUTH as $name => $kind) {
        expect($found[$name] ?? null)->toBe($kind, 'lib/auth.php ' . $name);
    }
    expect(array_diff_key($found, LIB_AUTH))->toBe([], 'lib/auth.php fires a hook this list does not know');
});

test('helpers still fire the listed hooks', function (): void {
    foreach (HELPER_HOOKS as $file => $expected) {
        $found = hooks($file);
        foreach ($expected as $name => $kind) {
            expect($found[$name] ?? null)->toBe($kind, $file . ' ' . $name);
        }
    }
});

test('inventory lists every pinned hook', function (): void {
    $document = file_get_contents(dirname(__DIR__, 2) . '/docs/migrations/authentication-inventory.md');
    expect($document)->toBeString();
    $names = array_merge(
        ...array_values(array_map('array_keys', AUTH_FILES)),
        ...[array_keys(LIB_AUTH)],
        ...array_values(array_map('array_keys', HELPER_HOOKS)),
    );
    expect($names)->toHaveCount(count(array_unique($names)), 'a hook is pinned under two files');
    foreach ($names as $name) {
        expect($document)->toMatch('/^\| `' . preg_quote($name, '/') . '` \| (fn|action) \|/m', $name);
    }
});

/** @return array<string, string> hook name => the function that fires it */
function hooks(string $file): array
{
    $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    expect($source)->toBeString($file);
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    $found = [];
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || $token[0] !== T_STRING || !in_array($token[1], [FUNCTION_NAME, ACTION], true)) {
            continue;
        }
        $name = $tokens[$index + 2] ?? null;
        if (($tokens[$index + 1] ?? null) === '(' && is_array($name) && $name[0] === T_CONSTANT_ENCAPSED_STRING) {
            $found[trim($name[1], '\'"')] = $token[1];
        }
    }

    return $found;
}

/**
 * @param array<string, string> $hooks
 * @return array<string, string>
 */
function sorted(array $hooks): array
{
    ksort($hooks);

    return $hooks;
}
