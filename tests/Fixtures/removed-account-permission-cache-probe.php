<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Runs the real bootstrap in a disposable worker root.
// - bootstrap: resumes the session, then asks is_realm_allowed() for a realm.
// - logout: resumes the session, takes include/auth.php's logout.php path and
//   renders html_common_header(), whose realm flags the logout page embeds.
// - direct: starts without a signed-in user, so the bootstrap does not consult
//   the permission epoch, then makes the first is_user_perms_valid() call of
//   the request with the given stored epoch.
if (PHP_SAPI !== 'cli' || !isset($argv[3]) || !in_array($argv[3], ['bootstrap', 'logout', 'direct'], true)) {
    exit(2);
}
// A browser request, as the console handoff worker runs one, so the database
// session backend resumes the session too.
define('KADUPUL_BROWSER_COMPATIBILITY', true);
session_save_path($argv[1]);
if ($argv[3] !== 'direct') {
    session_id($argv[2]);
}
$_SERVER['SCRIPT_NAME'] = $argv[3] === 'logout' ? '/fixture/logout.php' : '/fixture/user_group_admin.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
chdir(dirname(__DIR__) . '/include');
ob_start();
register_shutdown_function(static function (): void {
    $output = (string) ob_get_clean();
    print json_encode(['output' => $output, 'perms_valid' => $GLOBALS['removedAccountProbeValid'] ?? null, 'session_user' => $_SESSION['sess_user_id'] ?? null,
        'cached_realms' => array_keys($_SESSION['sess_user_realms'] ?? []), 'realm' => $GLOBALS['removedAccountProbeRealm'] ?? null], JSON_THROW_ON_ERROR);
});
if ($argv[3] === 'logout') {
    require dirname(__DIR__) . '/include/auth.php';
    require_once dirname(__DIR__) . '/lib/headers_secure.php';
    html_common_header('Logout');
} elseif ($argv[3] === 'direct') {
    require dirname(__DIR__) . '/include/global.php';
    $_SESSION['sess_user_perms_key'] = (int) ($argv[4] ?? -1);
    $GLOBALS['removedAccountProbeValid'] = is_user_perms_valid(42);
} else {
    require dirname(__DIR__) . '/include/global.php';
    $GLOBALS['removedAccountProbeRealm'] = is_realm_allowed(1);
}
