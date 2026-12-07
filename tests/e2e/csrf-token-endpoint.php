<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The server side of tests/e2e/csrf-token.spec.js, for PHP's built-in server
 * only. GET renders a page the way a legacy page does: the session-bound
 * Symfony token in <meta name="csrf-token"> and the csrfToken variable, with
 * include/csrf.js, jQuery and include/layout.js under the nonce CSP. Any other
 * request reports what the real bootstrap check decided, using the same
 * session, so the browser's submissions are judged by production code.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
require $root . '/include/vendor/autoload.php';
require $root . '/lib/headers_secure.php';
require $root . '/include/csrf.php';

$sessions = sys_get_temp_dir() . '/kadupul-csrf-e2e';
if (!is_dir($sessions)) {
    mkdir($sessions, 0700);
}
session_save_path($sessions);
session_name('KadupulCsrfE2e');
session_start();
$_SESSION['sess_user_id'] = 1;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' && !isset($_GET['probe'])) {
    $nonce = CactiSecureHeaders::getNonce();
    // csp=off drops the policy, whose base-uri, form-action and connect-src
    // would otherwise stop the foreign destinations before include/csrf.js
    // decides; the script must withhold the token without that help.
    if (($_GET['csp'] ?? '') !== 'off') {
        header('Content-Security-Policy: ' . CactiSecureHeaders::buildCspPolicy('nonce', $nonce, ''));
    }
    header('Cache-Control: no-store');
    if (isset($_GET['rotate'])) {
        kadupul_csrf_reset();
    }
    $token = kadupul_csrf_token();
    $self = 'http://' . htmlspecialchars((string) $_SERVER['HTTP_HOST'], ENT_QUOTES);
    $attribute = 'nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '"';
    $base = isset($_GET['base']) ? '<base href="' . htmlspecialchars((string) $_GET['base'], ENT_QUOTES) . '">' : '';
    print '<!DOCTYPE html><html><head>' . $base
        . "<meta name='csrf-token' content='" . htmlspecialchars($token, ENT_QUOTES) . "'>"
        . '<script ' . $attribute . '>var csrfToken=' . json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';var csrfMagicToken=csrfToken;'
        . 'window.violations=[];document.addEventListener("securitypolicyviolation",function(e){violations.push(e.violatedDirective);});</script>'
        // Absolute URLs, so that a foreign <base> cannot move the scripts.
        . '<script ' . $attribute . ' src="' . $self . '/include/csrf.js"></script>'
        . '<script ' . $attribute . ' src="' . $self . '/include/js/jquery.js"></script>'
        // pace.js replaces window.XMLHttpRequest after include/csrf.js, as on every page.
        . '<script ' . $attribute . ' src="' . $self . '/include/js/pace.js"></script>'
        . '</head><body><div id="main">' . ($_GET['markup'] ?? '') . '</div></body></html>';
    exit;
}

// Report the decision; a token in the query string must never count.
header('Content-Type: application/json');
header('Cache-Control: no-store');
print json_encode([
    'method' => $method,
    'valid' => kadupul_csrf_request_is_valid(),
    'field' => $_POST['_csrf_token'] ?? null,
    'header' => $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null,
    'query' => $_SERVER['QUERY_STRING'] ?? '',
]);
