<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Platform\Infrastructure\Legacy\LegacyRequestForgeryGuard;

/*
 * Cross-site request forgery protection for legacy pages, through Symfony's CSRF
 * token manager. docs/migrations/csrf-symfony.md describes the token IDs.
 */

/**
 * The session-bound token that a legacy page renders once for its forms and
 * same-origin AJAX requests.
 */
function kadupul_csrf_token(): string
{
    return LegacyRequestForgeryGuard::protection()->pageToken();
}

/**
 * The login form's token. It is checked with the browser's same-origin
 * evidence because an anonymous database session is never stored.
 */
function kadupul_csrf_login_token(): string
{
    return LegacyRequestForgeryGuard::protection()->loginToken();
}

/** Whether this request may reach page code; see LegacyRequestForgeryGuard::admits(). */
function kadupul_csrf_request_is_valid(): bool
{
    return LegacyRequestForgeryGuard::admits($_SERVER, $_POST, !empty($_SESSION['sess_user_id']), LegacyRequestForgeryGuard::protection());
}

/** Issue a new page token, for example when the session ID changes at login. */
function kadupul_csrf_reset(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        LegacyRequestForgeryGuard::protection()->resetPageToken();
    }
}

/**
 * Refuse a request with an unsafe method and no valid token before any page
 * code runs, then make sure the session holds a page token while it is still
 * open, because some pages close the session before they render.
 */
function kadupul_csrf_enforce(): void
{
    global $config;

    if (empty($config['is_web'])) {
        return;
    }

    if (!kadupul_csrf_request_is_valid()) {
        csrf_error_callback($config['url_path'] ?? null);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        kadupul_csrf_token();
    }
}

/**
 * @param ?string $urlPath The installation's url_path; plugin callers through
 *                         csrf_check() fall back to the URL_PATH that global.php
 *                         defines, and to the web root when neither is known.
 */
function csrf_error_callback(?string $urlPath = null): never
{
    $urlPath ??= defined('URL_PATH') ? URL_PATH : '/';
    $signedIn = !empty($_SESSION['sess_user_id']);

    // Move the visitor to a new session identifier and discard the stored
    // session under the old one. The session data carries over.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (defined('KADUPUL_INSTALLER_WEB') && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        http_response_code(403);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        print json_encode(['error' => 'csrf_expired', 'token' => kadupul_csrf_token()], JSON_THROW_ON_ERROR);
        exit;
    }

    // A client returning other cookies but no session cookie may be stuck
    // in a login loop. Keep the usual login redirect for a first visit.
    $sessionName = session_name();
    if (!$signedIn && !empty($_COOKIE) && is_string($sessionName) && $sessionName !== '' && !isset($_COOKIE[$sessionName])) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: private, no-store');
        print __('The browser did not return the session cookie. Enable cookies and check the configured URL path and cookie domain.') . PHP_EOL;
        exit;
    }

    raise_message('csrf_timeout');
    if (!$signedIn && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
        // With nobody signed in, send the browser to the fixed login entry
        // under the installation's url_path, where the page's own gate would
        // have shown the login form (or, with guest access, admitted the
        // guest again after a GET). No return target and none of the posted
        // data is carried.
        $redirect = $urlPath . 'login.php';
        $status = 303;
    } else {
        $redirect = validate_redirect_url($_SERVER['REQUEST_URI'] ?? '');
        $status = 302;
    }
    $path = parse_url($redirect, PHP_URL_PATH);
    cacti_log('CSRF: Refused a request without a valid token, redirecting to ' . (is_string($path) ? $path : 'index.php'), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
    header('Location: ' . $redirect, true, $status);
    exit;
}

/*
 * Deprecated csrf-magic functions, kept so that third-party plugins written for
 * csrf-magic keep working. They carry the Symfony page token.
 */

/** @deprecated Use kadupul_csrf_token(). */
function csrf_get_tokens(): string
{
    return kadupul_csrf_token();
}

/** @deprecated Kadupul checks every unsafe request before page code runs. */
function csrf_check($fatal = true): bool
{
    $valid = kadupul_csrf_request_is_valid();

    if (!$valid && $fatal) {
        csrf_error_callback();
    }

    return $valid;
}

/** @deprecated csrf-magic configuration has no effect. */
function csrf_conf($key, $value): void {}

/** @deprecated csrf-magic start-up has no effect. */
function csrf_startup(): void {}

/** @deprecated Pages are no longer rewritten; the buffer is returned unchanged. */
function csrf_ob_handler($buffer, $flags = null)
{
    return $buffer;
}

/**
 * Refuse a state-changing action that arrives by a method other than POST,
 * except a GET the browser does not mark as coming from another site.
 *
 * csrf-magic validates the token before page dispatch for every POST. These
 * actions change data, and the pages and plugins that use them still send
 * them as GET links or same-origin XHR, so a same-origin GET stays allowed.
 * Actions a page lists in cacti_require_post_actions() stay POST-only there.
 */
function csrf_refuse_cross_site_actions()
{
    static $actions = array(
        'delete_node', 'gt_remove', 'query_remove', 'remove', 'change_leaf',
        'create_node', 'rename_node', 'move_node', 'copy_node',
        'item_remove', 'item_moveup', 'item_movedown',
        'item_remove_gsv', 'item_remove_dssv',
        'item_moveup_gsv', 'item_moveup_dssv',
        'item_movedown_gsv', 'item_movedown_dssv',
        'moveup', 'movedown',
        'tree_up', 'tree_down', 'move_page_up', 'move_page_down', 'delete_page',
        'rrd_add', 'rrd_remove',
        'logout_everywhere', 'clear_user_settings', 'reset_default',
        'ajax_dnd', 'lock', 'unlock', 'sortasc', 'sortdesc', 'set_branch_sort', 'set_host_sort',
        'ajax_reports', 'update_timespan',
        'runall', 'ds_disable', 'ds_enable',
        'query_reload', 'ajax_save', 'ajax_save_filter',
        'reindex', 'gt_add', 'query_add', 'query_change', 'query_verbose',
        'ping_host', 'enable_debug', 'disable_debug', 'repopulate',
        'item_add_gt', 'item_remove_gt', 'item_add_dq', 'item_remove_dq',
        'ping', 'restart', 'remall', 'arcall', 'send_test', 'perm_remove',
        'clear_poller_cache', 'rebuild_resource_cache', 'clear_logfile', 'purge_logfile', 'clear_user_log',
        'field_remove', 'ds_remove', 'template_remove', 'input_remove', 'send',
        'purge_data_source_statistics', 'rebuild_snmpagent_cache',
        'purge', 'qedit', 'spikesave',
    );

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $action = $_REQUEST['action'] ?? '';

    if ($method === 'POST' || !is_string($action)) {
        return;
    }

    // Breadcrumbs link back to a confirmation page by GET, so 'actions' only
    // changes data once selected_items arrives. A tree branch's hide flag
    // (process_tree_settings()) stores the expanded state with any action.
    if (!in_array($action, $actions, true) && ($action !== 'actions' || !isset($_REQUEST['selected_items'])) && !isset($_REQUEST['hide'])) {
        return;
    }

    csrf_refuse_cross_site_get();
}

/**
 * Refuse this request unless it is a POST or a GET the browser does not mark
 * as coming from another site.
 *
 * For pages that change data because of a request variable other than
 * 'action', which the central action list can not see.
 */
function csrf_refuse_cross_site_get()
{
    $method = $_SERVER['REQUEST_METHOD'] ?? '';

    if ($method === 'POST' || ($method === 'GET' && !csrf_request_is_cross_site())) {
        return;
    }

    header('Allow: POST');
    http_response_code(405);
    exit;
}

/**
 * Whether the browser marked this request as coming from another site.
 *
 * Sec-Fetch-Site decides whenever a browser sends it, because a page can not
 * set it. Browsers without it fall back to the Origin and Referer hosts. A
 * request with none of these, such as a bookmark, a script or a Remote Data
 * Collector call, is not cross-site.
 */
function csrf_request_is_cross_site()
{
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return !in_array(strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE'])), array('same-origin', 'none'), true);
    }

    foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $header) {
        if (isset($_SERVER[$header]) && $_SERVER[$header] !== '' && !csrf_request_host_matches($_SERVER[$header])) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the browser shows that this request came from this site.
 *
 * Stricter than csrf_request_is_cross_site(): a request without evidence,
 * such as one with no Sec-Fetch-Site, Origin or Referer, or a navigation the
 * browser reports as 'none', is not treated as same-site. Use it before a GET
 * side effect that a cross-site request must never trigger, such as ending
 * the session; refuse or ask for confirmation otherwise.
 */
function csrf_request_is_same_origin()
{
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE'])) === 'same-origin';
    }

    $evidence = false;
    foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $header) {
        if (isset($_SERVER[$header]) && $_SERVER[$header] !== '') {
            if (!csrf_request_host_matches($_SERVER[$header])) {
                return false;
            }
            $evidence = true;
        }
    }

    return $evidence;
}

/**
 * Whether a URL names this server.
 *
 * The host is compared with the server-configured name, as
 * validate_redirect_url() does, because the Host header is client input.
 * Only the host name is compared: TLS ending at a reverse proxy changes the
 * scheme and often the port, and a browser that tells ports apart sends
 * Sec-Fetch-Site, so it never reaches this comparison.
 */
function csrf_request_host_matches($url)
{
    $source = parse_url($url, PHP_URL_HOST);
    $target = isset($_SERVER['SERVER_NAME']) ? csrf_strip_host_port($_SERVER['SERVER_NAME']) : '';

    if (!is_string($source) || $source === '' || $target === '') {
        return false;
    }

    return strtolower(trim($source, '[]')) === strtolower(trim($target, '[]'));
}

/**
 * Strip a trailing :port from a host, the way parse_url() reports it.
 *
 * A bracketed IPv6 host keeps its brackets, with or without a port. A bare
 * IPv6 address, as Apache and nginx report SERVER_NAME when the Host header
 * carries no port, has more than one colon and none of them separates a
 * port, so it is returned unchanged.
 */
function csrf_strip_host_port($host)
{
    if (preg_match('/^(\[[0-9A-Fa-f:]+\])(?::\d+)?$/', $host, $matches)) {
        return $matches[1];
    }

    if (substr_count($host, ':') > 1) {
        return $host;
    }

    return preg_replace('/:\d+$/', '', $host);
}
