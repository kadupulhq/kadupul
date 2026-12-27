<?php
/*
  +-------------------------------------------------------------------------+
  | Copyright (C) 2004-2026 The Cacti Group                                 |
  | Copyright (C) 2026 The Kadupul project and contributors                 |
  |                                                                         |
  | This program is free software; you can redistribute it and/or           |
  | modify it under the terms of the GNU General Public License             |
  | as published by the Free Software Foundation; either version 2          |
  | of the License, or (at your option) any later version.                  |
  |                                                                         |
  | This program is distributed in the hope that it will be useful,         |
  | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
  | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
  | GNU General Public License for more details.                            |
  +-------------------------------------------------------------------------+
  | Cacti: The Complete RRDTool-based Graphing Solution                     |
  +-------------------------------------------------------------------------+
  | This code is designed, written, and maintained by the Cacti Group. See  |
  | about.php and/or the AUTHORS file for specific developer information.   |
  +-------------------------------------------------------------------------+
  | http://www.cacti.net/                                                   |
  +-------------------------------------------------------------------------+
*/

require_once($config['include_path'] .'/vendor/csrf/csrf-conf.php');

/* cross site request forgery library */
function csrf_startup() {
	global $config;

	if ($config['is_web']) {
		/* If you need to debug CSRF, uncomment the following line */
		//csrf_conf('log_file', dirname(read_config_option('path_cactilog')) . '/csrf.log');
		$secret = '';

		$external_secret = !empty($config['path_csrf_secret']);
		if ($external_secret) {
			$secret = cacti_csrf_read_external_secret($config['path_csrf_secret']);

			/* 1.2.31 kept serving pages when the secret file was unusable, so
			 * fall back to the database secret and tell the operator once. */
			if (!cacti_csrf_secret_is_valid($secret) && !cacti_csrf_install_pending()) {
				$external_secret = false;
				$secret          = read_config_option('csrf_secret', true);

				/* A database session stores nothing for an anonymous visitor, so a
				 * per-session bootstrap secret would differ between the login form
				 * and its POST. Store a database secret as the installer does. */
				if (!cacti_csrf_secret_is_valid($secret)) {
					set_config_option('csrf_secret', csrf_generate_secret());
					$secret = read_config_option('csrf_secret', true);
				}

				/* The session flag is lost the same way, so a settings marker
				 * also limits the warning to one an hour. */
				if (empty($_SESSION['cacti_csrf_external_secret_warned']) && (int) read_config_option('csrf_external_secret_warned', true) < time() - 3600) {
					/* The session bootstrap below takes over when the database secret could not be stored. */
					$selected = (cacti_csrf_secret_is_valid($secret) ? 'the database secret' : 'the session bootstrap secret');

					cacti_log('WARNING: The configured external CSRF secret is unavailable or invalid, using ' . $selected . ' instead', false, 'SYSTEM');
					$_SESSION['cacti_csrf_external_secret_warned'] = true;
					set_config_option('csrf_external_secret_warned', time());
				}
			}
		} else {
			$secret = read_config_option('csrf_secret', true);
		}

		/* Bootstrap clean installs without writing beneath the document root. */
		if (!cacti_csrf_secret_is_valid($secret) && (!$external_secret || cacti_csrf_install_pending())) {
			if (empty($_SESSION['cacti_bootstrap_csrf_secret'])) {
				$_SESSION['cacti_bootstrap_csrf_secret'] = csrf_generate_secret();
			}

			$secret = $_SESSION['cacti_bootstrap_csrf_secret'];
		}

		if (!cacti_csrf_secret_is_valid($secret)) {
			http_response_code(500);
			die('ERROR: The configured external Cacti CSRF secret is unavailable or invalid.');
		}

		csrf_conf('secret', $secret);
		csrf_conf('hash', 'sha256');
		csrf_conf('url_path', $config['url_path']);
		csrf_conf('rewrite-js', $config['url_path'] . 'include/vendor/csrf/csrf-magic.js');
		csrf_conf('callback', 'csrf_error_callback');
		csrf_conf('expires', 7200);
	} else {
		csrf_conf('disable',true);
	}
}

function cacti_csrf_install_pending() {
	global $config;

	return defined('IN_CACTI_INSTALL') ||
		(defined('CACTI_VERSION') && isset($config['cacti_db_version']) && $config['cacti_db_version'] !== CACTI_VERSION);
}

/**
 * Read a packager-managed CSRF secret from outside the Cacti document root.
 */
function cacti_csrf_read_external_secret($path) {
	$path = cacti_csrf_external_secret_path($path);
	if (!cacti_csrf_external_path_is_safe($path) || !is_file($path)) {
		return '';
	}

	$secret = @file_get_contents($path, false, null, 0, 4097);
	if (!is_string($secret)) {
		return '';
	}

	$secret = cacti_csrf_parse_secret_contents($secret);

	return cacti_csrf_secret_is_valid($secret) ? $secret : '';
}

function cacti_csrf_secret_is_valid($secret) {
	return is_string($secret) && strlen($secret) >= 32 && strlen($secret) <= 4096;
}

/**
 * Decode the wrapper written by older refresh_csrf.php versions while also
 * accepting packager-managed raw secrets.
 */
function cacti_csrf_parse_secret_contents($secret) {
	if (!is_string($secret)) {
		return '';
	}

	$secret = trim($secret);
	if (preg_match('/^<\?php\s+\$secret\s*=\s*[\'\"]([a-f0-9]{32,})[\'\"]\s*;?\s*$/i', $secret, $matches)) {
		return $matches[1];
	}

	/* Never silently use an unparsable PHP wrapper as the secret value. */
	if (strpos($secret, '<?') === 0) {
		return '';
	}

	return $secret;
}

/**
 * Preserve the installer's historical support for a configured directory.
 */
function cacti_csrf_external_secret_path($path) {
	if (!is_string($path) || $path === '') {
		return $path;
	}

	if (is_dir($path)) {
		$directory = realpath($path);
		$filename = 'csrf-secret.php';
	} else {
		$directory = realpath(dirname($path));
		$filename = basename($path);
	}

	return $directory === false ? $path : $directory . DIRECTORY_SEPARATOR . $filename;
}

/**
 * Ensure an external secret resolves to a pre-existing directory outside the
 * Cacti document root.
 */
function cacti_csrf_external_path_is_safe($path) {
	global $config;
	$path = cacti_csrf_external_secret_path($path);

	if (!is_string($path) || $path === '') {
		return false;
	}

	$base_path = realpath($config['base_path']);
	$secret_dir = realpath(dirname($path));
	if ($base_path === false || $secret_dir === false) {
		return false;
	}

	$base_prefix = rtrim(str_replace('\\', '/', $base_path), '/') . '/';
	$secret_prefix = rtrim(str_replace('\\', '/', $secret_dir), '/') . '/';
	if (stripos($secret_prefix, $base_prefix) === 0) {
		return false;
	}

	if (file_exists($path)) {
		$secret_path = realpath($path);
		if ($secret_path === false) {
			return false;
		}

		$secret_path = str_replace('\\', '/', $secret_path);
		if (stripos($secret_path, $base_prefix) === 0) {
			return false;
		}
	}

	return true;
}

function cacti_session_cookie_failure($write_log = true): never {
	global $config;

	if ($write_log) {
		cacti_log('ERROR: Browser did not return the Cacti session cookie during CSRF validation; verify url_path and cacti_cookie_domain.', false, 'AUTH');
		csrf_log(__FUNCTION__, 'Session cookie missing; refusing to redirect into a login loop');
	}

	while (ob_get_level()) {
		ob_end_clean();
	}

	http_response_code(403);
	header('Content-Type: text/plain; charset=UTF-8');
	print __('The browser did not return the Cacti session cookie. Ensure cookies are enabled and verify the configured URL path and cookie domain.') . PHP_EOL;
	print __('Return to Cacti: %s', $config['url_path'] . 'index.php') . PHP_EOL;
	exit;
}

function csrf_error_callback(): never {
	$session_name = session_name();

	// A clean browser may return no cookies when it rejects a mis-scoped session
	// cookie. Refuse the redirect loop in that case as well, but only write the
	// diagnostic log when the client returned some other cookie so anonymous
	// cookie-less requests cannot amplify cacti.log.
	if ($session_name !== '' && !isset($_COOKIE[$session_name])) {
		cacti_session_cookie_failure(!empty($_COOKIE));
	}

	// Resolve session fixation for PHP 5.4
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_regenerate_id();
	}

	// The installer posts steps with Ajax. Following a redirect would turn
	// the rejected step into a GET that the wizard treats as a success.
	if (defined('IN_CACTI_INSTALL') && !empty($GLOBALS['auth_json'])) {
		while (ob_get_level()) {
			ob_end_clean();
		}

		http_response_code(403);
		header('Content-Type: text/plain; charset=UTF-8');
		header('Cache-Control: no-store');
		print __('This request has expired. Reload this page in your browser before trying again.') . PHP_EOL;
		exit;
	}

	raise_message('csrf_timeout');
	ob_end_clean();
	header('Location: ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	csrf_log(__FUNCTION__, 'Timeout, redirecting to ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	exit;
}

/**
 * Reject a state change that is not a POST, except a GET from Cacti's own site.
 * csrf-magic validates the token before page dispatch for every POST request.
 *
 * 1.2.31 accepted these actions by GET, and links, bookmarks and scripts still
 * send them that way. No 1.2.31 link used another method, and link prefetch
 * uses GET, so HEAD, PUT, DELETE and PATCH stay refused. Pass $strict for a step
 * 1.2.31 already refused without a token, which stays refused from anywhere.
 */
function csrf_require_post($strict = false) {
	$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';

	if ($method === 'POST' || ($method === 'GET' && !$strict && !csrf_request_is_cross_site())) {
		return;
	}

	header('Allow: POST');
	http_response_code(405);
	exit;
}

/**
 * Whether the browser marked this request as coming from another site.
 *
 * Sec-Fetch-Site decides whenever a browser sends it, because a page can not set
 * it. Browsers without it fall back to the Origin and Referer hosts. A request
 * with none of these, such as a bookmark, a script or a Remote Data Collector
 * call, is not cross-site.
 */
function csrf_request_is_cross_site() {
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
 * Whether a URL names this server.
 *
 * The host is compared with the server-configured name, as
 * validate_redirect_url() does, because the Host header is client input. Only
 * the host name is compared: TLS ending at a reverse proxy changes the scheme
 * and often the port, and a browser that tells ports apart sends
 * Sec-Fetch-Site, so it never reaches this comparison.
 */
function csrf_request_host_matches($url) {
	$source = parse_url($url, PHP_URL_HOST);
	$target = isset($_SERVER['SERVER_NAME']) ? csrf_strip_host_port($_SERVER['SERVER_NAME']) : '';

	if (!is_string($source) || $source === '' || $target === '') {
		return false;
	}

	return strtolower(trim($source, '[]')) === strtolower(trim($target, '[]'));
}

/**
 * Strips a trailing :port from a host, the way parse_url() reports it.
 *
 * A bracketed IPv6 host keeps its brackets, with or without a port:
 * [::1] and [::1]:8443 both return [::1]. A bare IPv6 address, such as the
 * SERVER_NAME Apache and nginx report without brackets when the Host header
 * carries no port, has more than one colon and none of them is a port
 * separator, so it is returned unchanged; stripping the trailing :digits
 * there would eat the last hextet instead of a port.
 */
function csrf_strip_host_port($host) {
	if (preg_match('/^(\[[0-9A-Fa-f:]+\])(?::\d+)?$/', $host, $matches)) {
		return $matches[1];
	}

	if (substr_count($host, ':') > 1) {
		return $host;
	}

	return preg_replace('/:\d+$/', '', $host);
}

include_once($config['include_path'] . '/vendor/csrf/csrf-magic.php');

/**
 * Print the CSRF token field for a hand-written POST form. It is the field the
 * output handler adds to POST forms that stay on this site, so a form that
 * prints it works the same with or without the rewrite.
 *
 * The name is prefixed. Plugin hook files are included later, from
 * api_plugin_hook(), and a plugin that declares csrf_field() would otherwise
 * be unable to load.
 */
function cacti_csrf_field() {
	if (!empty($GLOBALS['csrf']['disable'])) {
		return;
	}

	print "<input type='hidden' name='" . htmlspecialchars($GLOBALS['csrf']['input-name'], ENT_QUOTES, 'UTF-8') .
		"' value=\"" . htmlspecialchars(csrf_get_tokens(), ENT_QUOTES, 'UTF-8') . '"' .
		($GLOBALS['csrf']['xhtml'] ? ' /' : '') . '>';
}
