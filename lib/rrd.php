<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once __DIR__ . '/graph_fonts.php';

define('RRD_NL', " \\\n");
define('MAX_FETCH_CACHE_SIZE', 5);

/**
 * Return the current instant through the application clock port.
 *
 * Legacy callers can omit the dependency and retain the system clock. Graph
 * rendering passes an injected clock so all relative times share one instant.
 *
 * @param \Kadupul\Platform\Application\Port\Clock|null $clock
 *
 * @return \DateTimeImmutable
 */
function rrdtool_clock_now(?\Kadupul\Platform\Application\Port\Clock $clock = null): \DateTimeImmutable
{
    static $systemClock = null;

    if ($clock !== null) {
        return $clock->now();
    }

    // This procedural file is also loaded by native/maintenance callers
    // without include/global.php, and therefore without Composer's autoloader.
    require_once __DIR__ . '/../src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php';
    \Kadupul\Platform\Infrastructure\Legacy\LegacyComponentAutoloader::register(dirname(__DIR__));

    $systemClock ??= new \Kadupul\Platform\Infrastructure\Symfony\SystemClock(new \Symfony\Component\Clock\NativeClock());

    return $systemClock->now();
}

/** Return the shared filesystem utility for procedural RRD callers.
 *
 * @return \Symfony\Component\Filesystem\Filesystem Lazily created filesystem utility.
 */
function rrdtool_filesystem(): \Symfony\Component\Filesystem\Filesystem
{
    require_once __DIR__ . '/../src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php';
    \Kadupul\Platform\Infrastructure\Legacy\LegacyComponentAutoloader::register(dirname(__DIR__));

    static $filesystem = null;

    return $filesystem ??= new \Symfony\Component\Filesystem\Filesystem();
}

/** Return the adapter for web request state used by local RRDtool processes.
 *
 * @return \Kadupul\Graphing\Infrastructure\Legacy\LegacyRrdWebContext
 */
function rrdtool_legacy_web_context(): \Kadupul\Graphing\Infrastructure\Legacy\LegacyRrdWebContext
{
    $class = \Kadupul\Graphing\Infrastructure\Legacy\LegacyRrdWebContext::class;
    if (!class_exists($class)) {
        require_once __DIR__ . '/../src/Graphing/Infrastructure/Legacy/LegacyRrdWebContext.php';
    }

    static $context = null;

    return $context ??= new $class();
}

/** Return the local RRDtool process owner used by persistent pipe callers.
 *
 * @return \Kadupul\Graphing\Infrastructure\Rrd\LocalRrdtool
 */
function rrdtool_local_processes(): \Kadupul\Graphing\Infrastructure\Rrd\LocalRrdtool
{
    $class = \Kadupul\Graphing\Infrastructure\Rrd\LocalRrdtool::class;
    if (!class_exists($class)) {
        require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/LocalRrdtool.php';
    }

    static $processes = null;

    return $processes ??= new $class();
}

function escape_command($command)
{
    // RRDtool reads one command per line, and continuation lines are folded
    // before this point, so a remaining CR or LF came from interpolated data.
    return str_replace(array("\r", "\n"), ' ', (string) $command);
    #return preg_replace("/(\\\$|`)/", "", $command); # current cacti code
    #TODO return preg_replace((\\\$(?=\w+|\*|\@|\#|\?|\-|\\\$|\!|\_|[0-9]|\(.*\))|`(?=.*(?=`)))","$2", $command);  #allow for a single $
}

/** Return the locale environment manager for legacy RRDtool and Rondi processes.
 *
 * @return \Kadupul\Graphing\Infrastructure\Rrd\RrdLocaleEnvironment
 */
function rrdtool_locale_environment(): \Kadupul\Graphing\Infrastructure\Rrd\RrdLocaleEnvironment
{
    require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/RrdLocaleEnvironment.php';

    static $environment = null;

    return $environment ??= new \Kadupul\Graphing\Infrastructure\Rrd\RrdLocaleEnvironment();
}

/** Return the allowlisted Kadupul BCP-47 locale tags.
 *
 * @return list<string>
 */
function rrdtool_known_locales(): array
{
    require_once __DIR__ . '/../src/Platform/Application/Locale/KnownLocales.php';

    return array_keys(\Kadupul\Platform\Application\Locale\KnownLocales::ALL);
}

/** Resolve the validated POSIX UTF-8 LC_TIME locale for RRDtool and Rondi.
 *
 * @param int|string $lang -1 for active CACTI_LOCALE, 'en' for neutral C, or a locale tag
 * @return string
 */
function rrdtool_time_locale($lang = -1): string
{
    $environment = rrdtool_locale_environment();
    $locale = $lang == -1 ? (defined('CACTI_LOCALE') && is_string(CACTI_LOCALE) ? CACTI_LOCALE : null) : (is_string($lang) ? $lang : null);

    return $environment::normalizeTimeLocale($locale, rrdtool_known_locales());
}

/** set the language environment variables for rrdtool functions
 * @param int|string $lang		- the desired language to set
 * @return void
 */
function rrdtool_set_language($lang = -1)
{
    rrdtool_locale_environment()->apply(rrdtool_time_locale($lang));
}

/** restore the default language environment variables after rrdtool functions
 * @return void
 */
function rrdtool_reset_language()
{
    rrdtool_locale_environment()->restore();
}

function rrd_init($output_to_term = true, $exclusive = false, $acknowledged = false, $lease_timeout = null, &$lease_busy = null)
{
    global $config;
    $lease_busy = false;

    $args = array_slice(func_get_args(), 0, 1);
    $function = rrdtool_uses_proxy() ? '__rrd_proxy_init' : '__rrd_init';
    if ($function !== '__rrd_init') {
        return call_user_func_array($function, $args);
    }

    $args = array($output_to_term, $acknowledged);
    require_once __DIR__ . '/rrd_maintenance.php';
    if ($exclusive && getenv('RRDCACHED_ADDRESS')) {
        cacti_log('ERROR: Disable RRDCACHED_ADDRESS before destructive RRD maintenance.');
        return false;
    }
    $lock = rrd_maintenance_acquire($exclusive, false, $lease_timeout, $lease_busy);
    if ($lock === false) {
        if ((!$lease_busy || $lease_timeout !== 0) && (empty($config['is_web']) || debounce_run_notification('rrd_initialization_failure', 1800))) {
            cacti_log($exclusive && ($config['cacti_server_os'] ?? '') === 'win32'
                ? 'ERROR: Destructive local RRD maintenance is unsupported on Windows; no changes were made.'
                : 'ERROR: Unable to coordinate local RRD writes with maintenance.');
        }
        return false;
    }

    $pipe = false;
    try {
        $pipe = call_user_func_array($function, $args);
        if (is_resource($pipe)) {
            rrd_maintenance_pipe($pipe, $lock, false, $exclusive);
        }
        return $pipe;
    } finally {
        if (!is_resource($pipe)) {
            rrd_maintenance_release($lock);
        }
    }
}

function __rrd_init($output_to_term = true, $acknowledged = false)
{
    global $config;

    /* set the rrdtool default font */
    $font = rrdtool_default_font();
    if (!empty($font)) {
        putenv('RRD_DEFAULT_FONT=' . $font);
    }

    rrdtool_set_language();
    if ($acknowledged && $config['cacti_server_os'] === 'win32') {
        rrdtool_reset_language();
        return true; // Boolean writes use the synchronous response-reading fallback.
    }
    static $shutdown_registered = false;
    if (!$shutdown_registered) {
        // Registered before the maintenance lease's handler, so a pipe left
        // open has its child reaped before the lease is released.
        register_shutdown_function(function () {
            rrdtool_local_processes()->closeAll();
        });
        $shutdown_registered = true;
    }
    if ($acknowledged) {
        $pipe = rrdtool_local_processes()->open(
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)),
            $streams,
            true
        );
        if (!is_resource($pipe)) {
            rrdtool_reset_language();
            return false;
        }
        stream_set_blocking($streams[0], false);
        stream_set_blocking($streams[1], false);
        $owned = & rrd_acknowledged_pipes();
        $owned[(int) $streams[0]] = array('write' => $streams[0], 'read' => $streams[1],
            'echo' => $output_to_term && empty($config['is_web']), 'failed' => false);
        return $streams[0];
    }

    // Descriptors replace the shell redirections "> /dev/null 2>&1" and, on
    // Windows, "> nul", which left stderr on the terminal.
    $descriptors = array(0 => array('pipe', 'r'));
    if (!$output_to_term) {
        $descriptors[1] = array('null');
        if ($config['cacti_server_os'] != 'win32') {
            $descriptors[2] = array('null');
        }
    }
    $pipe = rrdtool_local_processes()->open($descriptors, $streams);
    if (!is_resource($pipe)) {
        return false;
    }

    return $streams[0];
}

/**
 * Start `rrdtool -` without a shell. path_rrdtool names the executable itself,
 * so it is no longer split into words or expanded.
 */
function rrdtool_pipe_process($descriptors, &$streams)
{
    return proc_open(array(read_config_option('path_rrdtool'), '-'), $descriptors, $streams);
}

/** Native response pipes are owned by the same lifetime as their writer lease. */
function &rrd_acknowledged_pipes()
{
    static $pipes = array();
    return $pipes;
}

/**
 * An optional hrtime() deadline that caps every acknowledged command.  The
 * poller sets it so a hung writer cannot outlive the collection cycle.
 */
function &rrd_command_deadline()
{
    static $deadline = null;
    return $deadline;
}

/** Exchange one command without treating a successful write as persistence. */
function rrd_acknowledged_command($pipe, $command)
{
    global $config;
    $pipes = & rrd_acknowledged_pipes();
    $state = & $pipes[(int) $pipe];
    if ($state['failed']) {
        return array(false, '');
    }
    $timeout = max(1, min(3600, (int) ($config['rrd_command_timeout'] ?? 60)));
    $deadline = hrtime(true) + $timeout * 1000000000;
    $cap = rrd_command_deadline();
    if ($cap !== null && $cap < $deadline) {
        $deadline = $cap;
    }
    $input = escape_command($command) . "\r\n";
    $offset = 0;
    $output = '';
    $response_scan = 0;
    $write_failed = false;
    while (hrtime(true) < $deadline) {
        $read = array($state['read']);
        $write = !$write_failed && $offset < strlen($input) ? array($pipe) : array();
        $except = null;
        $selected = @stream_select($read, $write, $except, 0, 100000);
        if ($selected === false) {
            break;
        }
        if ($read) {
            $chunk = fread($state['read'], 8192);
            if ($chunk === false || ($chunk === '' && feof($state['read']))) {
                break;
            }
            $output .= $chunk;
            // Scan each completed response line once, including split terminators.
            $last_newline = strrpos($chunk, "\n");
            if ($last_newline !== false) {
                $end = strlen($output) - strlen($chunk) + $last_newline + 1;
                $lines = substr($output, $response_scan, $end - $response_scan);
                $response_scan = $end;
                if (preg_match('/^ERROR:[^\r\n]*\r?\n/m', $lines)) {
                    $state['failed'] = $write_failed || $offset !== strlen($input);
                    return array(false, $output);
                }
                if ($offset === strlen($input) && preg_match('/^OK(?: u:[^\r\n]+)?\r?\n/m', $lines)) {
                    return array(true, $output);
                }
            }
        }
        if ($write) {
            $written = @fwrite($pipe, substr($input, $offset, 8192));
            if ($written === false) {
                // Read the child's final diagnostic before treating EOF as failure.
                $write_failed = true;
            } else {
                $offset += $written;
            }
        }
    }
    $state['failed'] = true;
    rrdtool_local_processes()->terminate($pipe);
    cacti_log('ERROR: RRDtool response was unavailable or timed out; samples retained for retry.');
    return array(false, $output);
}

function __rrd_proxy_init($logopt = 'WEBLOG')
{
    $terminator = "_EOT_\r\n";

    $client_key = (string) read_config_option('rsa_public_key');
    if ($client_key === '') {
        cacti_log('CACTI2RRDP ERROR: This server has no RSA key pair to present to the RRDtool Proxy Server.', false, $logopt, POLLER_VERBOSITY_LOW);
        return false;
    }

    // Every reply is decrypted with the private half, so a session without a
    // matching one would connect and then fail on each command.
    if (!rrdtool_proxy_cipher()->isKeyPair($client_key, (string) read_config_option('rsa_private_key'))) {
        cacti_log('CACTI2RRDP ERROR: This server\'s RSA private key is missing or does not match its public key.', false, $logopt, POLLER_VERBOSITY_LOW);
        return false;
    }

    // Server #1 is the main proxy and #2 the backup; either is tried when the other fails.
    $suffixes = array(1 => '', 2 => '_backup');
    $order = (read_config_option('rrdp_load_balancing') == 'on' && random_int(1, 2) === 2) ? array(2, 1) : array(1, 2);
    $rrdp_socket = false;
    foreach ($order as $rrdp_id) {
        $rrdp_socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($rrdp_socket === false) {
            cacti_log('CACTI2RRDP ERROR: Unable to create socket to connect to RRDtool Proxy Server', false, $logopt, POLLER_VERBOSITY_LOW);
            return false;
        }
        // A socket whose connect failed is not reliably reusable, so each server gets its own.
        if (@socket_connect($rrdp_socket, (string) read_config_option('rrdp_server' . $suffixes[$rrdp_id]), (int) read_config_option('rrdp_port' . $suffixes[$rrdp_id]))) {
            break;
        }
        cacti_log('CACTI2RRDP ERROR: Unable to connect to RRDtool Proxy Server #' . $rrdp_id, false, $logopt, POLLER_VERBOSITY_LOW);
        socket_close($rrdp_socket);
        $rrdp_socket = false;
    }
    if ($rrdp_socket === false) {
        return false;
    }

    $request = $client_key . $terminator;
    if (!rrdtool_proxy_write($rrdp_socket, $request)) {
        cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Unable to send the client key.', false, $logopt, POLLER_VERBOSITY_LOW);
        socket_close($rrdp_socket);
        return false;
    }

    $rrdp_public_key = rrdtool_proxy_read_key($rrdp_socket, $logopt);
    if ($rrdp_public_key === false) {
        socket_close($rrdp_socket);
        return false;
    }

    try {
        $fingerprint = rrdtool_proxy_cipher()->fingerprint($rrdp_public_key);
    } catch (\Throwable $e) {
        cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - RRDtool Proxy Server #' . $rrdp_id . ' did not send an RSA public key.', false, $logopt, POLLER_VERBOSITY_LOW);
        socket_close($rrdp_socket);
        return false;
    }

    // Stored fingerprints are typed in by hand; case and surrounding blanks are not significant.
    $rrdp_fingerprint = strtolower(trim((string) read_config_option('rrdp_fingerprint' . $suffixes[$rrdp_id])));
    if ($rrdp_fingerprint === '' || !hash_equals($rrdp_fingerprint, strtolower($fingerprint))) {
        cacti_log('CACTI2RRDP ERROR: Mismatch RSA Fingerprint.', false, $logopt, POLLER_VERBOSITY_LOW);
        socket_close($rrdp_socket);
        return false;
    }

    $rrdproxy = array($rrdp_socket, $rrdp_public_key);

    /* set the rrdtool default font */
    $font = rrdtool_default_font();
    if ($font !== '') {
        // RRDProxy setenv joins the rest of the line as the value. The font
        // resolver validates this bounded Pango description before transport;
        // the bare-token restriction for proxy file paths does not apply here.
        $set = rrdtool_execute('setenv RRD_DEFAULT_FONT ' . $font, false, RRDTOOL_OUTPUT_BOOLEAN, $rrdproxy, $logopt);
        if ($set === null) {
            cacti_log('CACTI2RRDP ERROR: The RRDtool Proxy Server did not answer during session setup.', false, $logopt, POLLER_VERBOSITY_LOW);
            socket_close($rrdp_socket);
            return false;
        }
        if ($set === false) {
            cacti_log('CACTI2RRDP WARNING: The RRDtool Proxy Server refused the default font description.', false, $logopt, POLLER_VERBOSITY_LOW);
        }
    }

    // rrdproxy has no plaintext mode and answers this with an error. The request
    // is still sent so the proxy sees the same session, and frames stay encrypted
    // whatever it says; only a missing answer means the session is gone.
    if (rrdtool_execute('setcnn encryption off', false, RRDTOOL_OUTPUT_BOOLEAN, $rrdproxy, $logopt) === null) {
        cacti_log('CACTI2RRDP ERROR: The RRDtool Proxy Server did not answer during session setup.', false, $logopt, POLLER_VERBOSITY_LOW);
        socket_close($rrdp_socket);
        return false;
    }

    return $rrdproxy;
}

/**
 * Read the RRDtool proxy's public key. rrdproxy sends it once, followed by the
 * sequence terminator. A reply longer than $max_bytes, or one that does not
 * finish within $timeout seconds, is refused rather than waited on.
 */
function rrdtool_proxy_read_key($socket, $logopt, $timeout = 10, $max_bytes = 16384)
{
    $terminator = "_EOT_\r\n";
    $deadline = hrtime(true) + (int) ($timeout * 1000000000);
    $received = '';

    while (($end = strpos($received, $terminator)) === false) {
        if (strlen($received) >= $max_bytes + strlen($terminator)) {
            cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - The proxy reply exceeds ' . $max_bytes . ' bytes.', false, $logopt, POLLER_VERBOSITY_LOW);
            return false;
        }
        $remaining = $deadline - hrtime(true);
        if ($remaining <= 0) {
            cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Time-out while reading', false, $logopt, POLLER_VERBOSITY_LOW);
            return false;
        }
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => intdiv($remaining, 1000000000), 'usec' => max(1, intdiv($remaining % 1000000000, 1000))));
        // Never ask for more than the cap leaves, so the buffer cannot outgrow it.
        $recv = @socket_read($socket, min(4096, $max_bytes + strlen($terminator) - strlen($received)), PHP_BINARY_READ);
        if ($recv === false) {
            cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Time-out while reading', false, $logopt, POLLER_VERBOSITY_LOW);
            return false;
        }
        if ($recv === '') {
            cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Session closed by Proxy.', false, $logopt, POLLER_VERBOSITY_LOW);
            return false;
        }
        $received .= $recv;
    }
    // Command replies apply their own total deadline after the exchange.
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => 0, 'usec' => 0));

    if ($end > $max_bytes) {
        cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - The proxy reply exceeds ' . $max_bytes . ' bytes.', false, $logopt, POLLER_VERBOSITY_LOW);
        return false;
    }
    // The proxy says nothing more until the client sends a command.
    if ($end + strlen($terminator) !== strlen($received)) {
        cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Unexpected data after the proxy key.', false, $logopt, POLLER_VERBOSITY_LOW);
        return false;
    }

    $key = trim(substr($received, 0, $end));
    if ($key === 'Authentication failed') {
        cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - The proxy did not accept this server\'s RSA key.', false, $logopt, POLLER_VERBOSITY_LOW);
        return false;
    }

    return $key;
}

function rrd_close()
{
    global $config;
    $args = func_get_args();
    $function = rrdtool_uses_proxy() ? '__rrd_proxy_close' : '__rrd_close';
    try {
        return call_user_func_array($function, $args);
    } finally {
        if ($function === '__rrd_close') {
            require_once __DIR__ . '/rrd_maintenance.php';
            rrd_maintenance_pipe($args[0], null, true);
        }
    }
}

/** Keep an owned writer pipe scoped to one operation, including early returns. */
function rrd_with_pipe($operation, $output_to_term = true)
{
    // Proxy initialization uses the first argument as a log option; terminal
    // output is a local-pipe setting only.
    $pipe = rrd_init(rrdtool_uses_proxy() ? true : $output_to_term, true, true);
    if ($pipe === false) {
        return false;
    }
    try {
        return $operation($pipe);
    } finally {
        rrd_close($pipe);
    }
}

function __rrd_close($rrdtool_pipe)
{
    $owned = & rrd_acknowledged_pipes();
    if (isset($owned[(int) $rrdtool_pipe])) {
        unset($owned[(int) $rrdtool_pipe]);
        // Commands have already been acknowledged. EOF asks the idle child to exit.
        rrdtool_local_processes()->close($rrdtool_pipe);
        rrdtool_reset_language();
        return;
    }

    if (!rrdtool_local_processes()->close($rrdtool_pipe) && is_resource($rrdtool_pipe)) {
        /* close the rrdtool file descriptor */
        pclose($rrdtool_pipe);
    }

    rrdtool_reset_language();
}

/** Write all of $data; socket_write() may send only part of it. False on an error or no progress. */
function rrdtool_proxy_write($socket, $data)
{
    while ($data !== '') {
        try {
            $written = @socket_write($socket, $data);
        } catch (\Error $e) {
            // A caller may still hold a socket discarded after a reply timeout.
            return false;
        }
        if ($written === false || $written === 0) {
            return false;
        }
        $data = substr($data, $written);
    }

    return true;
}

/** Discard a desynchronized connection without sending another command. */
function rrdtool_proxy_abort(\Socket $socket): void
{
    try {
        @socket_shutdown($socket, 2);
        @socket_close($socket);
    } catch (\Error $e) {
        // A caller can still hold a pipe array after a failed command closed it.
    }
}

function __rrd_proxy_close($rrdp)
{
    /* close the rrdtool proxy server connection */
    $terminator = "_EOT_\r\n";
    if ($rrdp) {
        $quit = encrypt('quit', $rrdp[1]);
        if ($quit !== false) {
            rrdtool_proxy_write($rrdp[0], $quit . $terminator);
        }
        rrdtool_proxy_abort($rrdp[0]);
        return;
    }
}

/** Encrypt one frame for the RRDtool proxy holding $rsa_key; false when that fails. */
function encrypt($output, $rsa_key)
{
    try {
        return rrdtool_proxy_cipher()->encrypt((string) $output, (string) $rsa_key);
    } catch (\Throwable $e) {
        return false;
    }
}

/** Decrypt one frame from the RRDtool proxy; false when it is not a valid frame for this server. */
function decrypt($input)
{
    try {
        return rrdtool_proxy_cipher()->decrypt((string) $input, (string) read_config_option('rsa_private_key'));
    } catch (\Throwable $e) {
        return false;
    }
}

function rrdtool_proxy_cipher()
{
    // As rrdtool_pipe_encoder(): the class may be needed before the autoloader.
    if (!class_exists(\Kadupul\Graphing\Infrastructure\Rrd\ProxyCipher::class)) {
        require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/ProxyCipher.php';
    }

    static $cipher = null;

    return $cipher ??= new \Kadupul\Graphing\Infrastructure\Rrd\ProxyCipher();
}

/** Last local command rejection, distinct from an unavailable response. */
function &rrdtool_last_rejection()
{
    static $rejection = null;
    return $rejection;
}

function rrdtool_execute()
{
    global $config;
    $rejection = & rrdtool_last_rejection();
    $rejection = null;

    $args = func_get_args();
    $function = rrdtool_uses_proxy() ? '__rrd_proxy_execute' : '__rrd_execute';

    if ($function !== '__rrd_execute') {
        return call_user_func_array($function, $args);
    }

    // Readers do not mutate RRD files and must remain available to separate
    // web users and while an administrator owns the maintenance lease.
    $command = $args[0] ?? '';
    $verb = is_array($command) ? ($command[0] ?? '') : strtok(ltrim($command), " \t\r\n");
    if (in_array($verb, array('graph', 'graphv', 'xport', 'fetch', 'info', 'last', 'lastupdate', 'first'), true)
        && strpbrk(is_array($command) ? implode(' ', $command) : str_replace("\\\n", ' ', $command), "\r\n") === false
        && (!isset($args[3]) || $args[3] === false || $args[3] === '')) {
        return call_user_func_array($function, $args);
    }

    $destructive = in_array($verb, array('tune', 'resize', 'restore', 'unlink', 'archive'), true);
    require_once __DIR__ . '/rrd_maintenance.php';
    if (isset($args[3]) && is_resource($args[3])) {
        if (!rrd_maintenance_pipe($args[3]) || ($destructive && !rrd_maintenance_pipe_is_exclusive($args[3]))) {
            cacti_log('ERROR: Local RRD pipes must be opened with rrd_init for maintenance coordination.');
            return false;
        }
        return call_user_func_array($function, $args);
    }

    $lock = rrd_maintenance_acquire($destructive);
    if ($lock === false) {
        cacti_log($destructive && ($config['cacti_server_os'] ?? '') === 'win32'
            ? 'ERROR: Destructive local RRD maintenance is unsupported on Windows; no changes were made.'
            : 'ERROR: Unable to coordinate local RRD writes with maintenance.');
        return false;
    }

    try {
        return call_user_func_array($function, $args);
    } finally {
        rrd_maintenance_release($lock);
    }
}

/**
 * Join an argument array into one command line: the verb as given and every
 * argument quoted. A command that cannot be written is logged and not sent.
 */
function rrdtool_pipe_command(array $command, $logopt)
{
    $verb = array_shift($command);
    $encoder = rrdtool_pipe_encoder();
    try {
        // Arguments are refused, not cleaned: removing a line break from a
        // path would name another file.
        return $verb . ' ' . implode(' ', array_map(function ($argument) use ($encoder) {
            return $encoder->quote((string) $argument);
        }, $command));
    } catch (\Kadupul\Graphing\Infrastructure\Rrd\UnrepresentableArgument $e) {
        cacti_log('ERROR: RRDtool ' . $verb . ' was not run. ' . $e->getMessage(), false, $logopt);
        return false;
    }
}

/** True when the RRDtool proxy can carry the argument as one bare token. */
function rrdtool_proxy_token_is_safe($argument)
{
    $argument = (string) $argument;

    return $argument !== '' && !preg_match('/[\s\'"\\\\\0]/', $argument);
}

/**
 * Make the RRD paths in a proxy command relative to the RRA root. The root is
 * replaced only where a path starts (line start, whitespace, '=', ':' or a
 * quote) and only when a separator or the end of the path follows, so the same
 * text nested inside a path, or a sibling such as /rrafast, is left alone.
 */
function rrdtool_proxy_relative_paths($command_line)
{
    global $config;

    $rra_path = rtrim((string) ($config['rra_path'] ?? ''), '/');
    if ($rra_path === '') {
        return $command_line;
    }

    return preg_replace('~(?<=^|[\s=:\'"])' . preg_quote($rra_path, '~') . '(?=[/\\\\\s:\'"]|$)~', '.', $command_line);
}

/** Whether rrdtool_execute() sends commands to the RRDtool proxy. */
function rrdtool_uses_proxy()
{
    global $config;

    return ($config['force_storage_location_local'] ?? false) !== true && (bool) read_config_option('storage_location');
}

/**
 * Write one argument, such as an RRD path, for a command that rrdtool_execute()
 * sends as a string: quoted for the local pipe, bare for the RRDtool proxy,
 * which resolves paths as sent. False when the argument cannot be sent on the
 * transport in use; a line break is refused rather than removed, since
 * removing it from a path names another file.
 */
function rrdtool_command_argument($argument)
{
    $argument = (string) $argument;
    if (rrdtool_uses_proxy()) {
        return rrdtool_proxy_token_is_safe($argument) ? $argument : false;
    }

    return strpbrk($argument, "\r\n\0") === false ? rrdtool_pipe_encoder()->quote($argument) : false;
}

/** True when $name fits RRDtool's data source name syntax. */
function rrdtool_ds_name_is_valid($name)
{
    return is_string($name) && preg_match('/^[a-zA-Z0-9_-]{1,19}$/D', $name) === 1;
}

/** True when every member of a colon separated update template is a valid data source name. */
function rrdtool_ds_template_is_valid($template)
{
    if (!is_string($template) || $template === '') {
        return false;
    }

    foreach (explode(':', $template) as $name) {
        if (!rrdtool_ds_name_is_valid($name)) {
            return false;
        }
    }

    return true;
}

/**
 * As rrdtool_command_argument(), for an RRD path. The proxy receives paths
 * relative to the RRA root, so the rewrite applies to paths and nothing else.
 */
function rrdtool_command_path($path)
{
    if (rrdtool_uses_proxy()) {
        $path = rrdtool_proxy_token($path);
        // The proxy serves only files under its RRA root, and a '..' component could leave it.
        if (preg_match('~(^|/)\.\.(/|$)~', (string) $path) === 1) {
            return false;
        }
    }

    return rrdtool_command_argument($path);
}

/**
 * As rrdtool_command_path(), for the RRD path in a DEF. RRDtool reads a DEF
 * path up to the next ':', so ':' and '"' are escaped, which also covers a
 * Windows drive letter (D\:/path/to/rra). rrdproxy resolves a DEF path as
 * sent, taking it to the first ':' (rrdp_resolve_command_paths() in its
 * lib/functions.php at 54aad57), so the proxy gets the path bare and relative
 * to the RRA root. A path the proxy cannot carry that way is refused, and the
 * graph with it.
 */
function rrdtool_def_path($path)
{
    if (!rrdtool_uses_proxy()) {
        return rrdtool_pipe_quote(rrdtool_escape_string($path));
    }

    // Relative first, so a root such as C:/rra still matches; the bare path can
    // then carry no ':' at all, since rrdproxy ends the DEF path at the first one.
    $bare = rrdtool_command_path($path);
    if ($bare === false || str_starts_with($bare, '/') || str_contains($bare, ':')) {
        throw new \Kadupul\Graphing\Infrastructure\Rrd\UnrepresentableArgument('The RRDtool proxy can only read an RRD path under the RRA directory without blanks, quotes, backslashes or colons.');
    }

    return $bare;
}

/**
 * True when $path is a file below $base, the RRA directory, once symbolic
 * links are resolved. The file and the directories above it may not exist yet,
 * since structured paths are created on first use.
 *
 * The part of the path that exists is resolved with realpath(), so a link that
 * leaves the RRA directory is refused wherever it sits in the path, while a
 * link, or a root that is itself a link, that stays inside is followed. The part
 * that does not exist is appended unchanged after the dot segments are refused.
 * A dangling link is refused, since creating the file would write through it.
 * A trailing slash on $base makes no difference, and a relative path is read
 * against the working directory, as RRDtool will. With $lexical_only the
 * filesystem is not consulted and only the text of the path is checked, for
 * storage the RRDtool proxy resolves itself.
 *
 * @param mixed  $path         Expanded RRD file path.
 * @param string $base         The RRA directory.
 * @param bool   $lexical_only Check the text of the path only.
 *
 * @return bool
 */
function rrd_path_is_contained($path, $base, $lexical_only = false)
{
    if (!is_string($path) || $path === '' || !is_string($base) || strpbrk($path . $base, "\0\r\n") !== false) {
        return false;
    }

    $windows = DIRECTORY_SEPARATOR === '\\';
    if ($windows) {
        $path = str_replace('\\', '/', $path);
    }

    // A dot segment names a different directory than the one the text suggests.
    if (preg_match('~(^|/)\.\.?(/|$)~', $path) === 1) {
        return false;
    }

    if ($lexical_only) {
        return true;
    }

    $root = realpath($base);
    if ($root === false) {
        return false;
    }

    $root = rtrim($windows ? strtolower(str_replace('\\', '/', $root)) : $root, '/');
    if ($root === '') {
        return false;
    }

    // RRDtool resolves a relative path, such as the rra/name.rrd older installs stored,
    // against the directory it is started in, and so does this check.
    if (!str_starts_with($path, '/') && !($windows && preg_match('~^[A-Za-z]:/~', $path) === 1)) {
        $cwd = getcwd();
        if ($cwd === false) {
            return false;
        }

        $path = ($windows ? str_replace('\\', '/', $cwd) : $cwd) . '/' . $path;
    }

    clearstatcache(true);

    $resolved = realpath($path);
    if ($resolved === false) {
        $resolved = rrd_resolve_missing_path((string) preg_replace('~/+~', '/', $path), $windows);
    }

    if ($resolved === false) {
        return false;
    }

    $resolved = $windows ? strtolower(str_replace('\\', '/', $resolved)) : $resolved;

    return strncmp($resolved, $root . '/', strlen($root) + 1) === 0;
}

/**
 * Resolve an absolute path whose last directories or file do not exist yet:
 * realpath() of the deepest part that exists, then the rest as written. False
 * when a missing part is a dangling link, which a create would follow.
 */
function rrd_resolve_missing_path($path, $windows)
{
    $parts = explode('/', ltrim($path, '/'));
    $walk  = '';
    if ($windows && preg_match('~^[A-Za-z]:$~', $parts[0]) === 1) {
        $walk = array_shift($parts);
    }

    $resolved = false;
    foreach ($parts as $index => $part) {
        $next = $walk . '/' . $part;
        $real = realpath($next);

        if ($real === false) {
            if ($resolved === false || is_link($next)) {
                return false;
            }

            return rtrim($resolved, '/\\') . '/' . implode('/', array_slice($parts, $index));
        }

        $walk     = $next;
        $resolved = $real;
    }

    return $resolved;
}

/**
 * The directories config.php names in $config['rrd_additional_paths'], where
 * data source RRDfiles may live besides the RRA directory. Only absolute
 * paths are kept. The list is read from config.php alone, not the settings
 * table, so it cannot be widened from the web interface.
 *
 * @return list<string>
 */
function rrd_additional_roots()
{
    // Read, not declared global, so the global statement count in this file does not rise.
    $configured = $GLOBALS['config']['rrd_additional_paths'] ?? array();
    if (!is_array($configured)) {
        return array();
    }

    $roots = array();
    foreach ($configured as $root) {
        if (is_string($root) && (str_starts_with($root, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $root) === 1)) {
            $roots[] = $root;
        }
    }

    return $roots;
}

/**
 * Whether a local RRD path resolves inside one of rrd_additional_roots(),
 * by the same rules rrd_path_is_contained() applies to the RRA directory. A
 * root that resolves to the filesystem root contains nothing.
 *
 * @param mixed $path Expanded RRD file path.
 *
 * @return bool
 */
function rrd_path_in_additional_root($path)
{
    foreach (rrd_additional_roots() as $root) {
        if (rrd_path_is_contained($path, $root)) {
            return true;
        }
    }

    return false;
}

/**
 * Check a data source RRD path before it reaches RRDtool or the filesystem.
 * Every code path that takes a path from data_source_path, the poller cache or
 * a caller-supplied file list calls this first. With the RRDtool proxy the
 * proxy resolves paths under its own root, so only the text of the path is
 * checked and a path relative to that root stays valid. Local paths are also
 * accepted inside a directory listed in $config['rrd_additional_paths'],
 * unless the caller names its own $rra_base.
 *
 * @param mixed       $path     Expanded RRD file path.
 * @param string|null $rra_base RRA directory; defaults to the rra_path setting.
 * @param string|null $logopt   Log category; a refused path is logged under it.
 *
 * @return bool True when the path may be used.
 */
function rrd_check_path($path, $rra_base = null, $logopt = null)
{
    // Read, not declared global, so the global statement count in this file does not rise.

    $proxy   = rrdtool_uses_proxy();
    $allowed = rrd_path_is_contained($path, $rra_base ?? (string) ($GLOBALS['config']['rra_path'] ?? ''), $proxy)
        || ($rra_base === null && !$proxy && rrd_path_in_additional_root($path));

    if (!$allowed && $logopt !== null) {
        cacti_log('ERROR: RRD path is outside the RRA directory or cannot be used, and was not accessed: ' . (is_string($path) ? $path : gettype($path)), false, $logopt);
    }

    return $allowed;
}

/**
 * List the Data Sources whose stored RRD path rrd_check_path() refuses, so an
 * upgrade can report RRDfiles that will no longer be created or updated. The
 * stored path is expanded as get_data_source_path() expands it, without
 * saving anything. An empty stored path is skipped, since the poller then
 * generates one inside the RRA directory. Rows are read in batches.
 *
 * @param int $limit Most Data Sources to return; 'total' still counts them all.
 *
 * @return array{total: int, items: list<array{local_data_id: int, path: string}>}|false
 *         False when the database could not be read.
 */
function rrd_data_sources_outside_allowed_paths($limit = 25)
{
    $rra   = rtrim((string) ($GLOBALS['config']['rra_path'] ?? ''), '/\\');
    $total = 0;
    $items = array();
    $last  = 0;

    do {
        // db_fetch_assoc_prepared() returns an empty list on failure too.
        $GLOBALS['database_last_error'] = '';

        $rows = db_fetch_assoc_prepared(
            "SELECT local_data_id, data_source_path
			FROM data_template_data
			WHERE local_data_id > ?
			AND data_source_path != ''
			ORDER BY local_data_id
			LIMIT 1000",
            array($last)
        );

        if (!is_array($rows) || db_error() != '') {
            return false;
        }

        foreach ($rows as $row) {
            $last   = (int) $row['local_data_id'];
            $stored = (string) $row['data_source_path'];
            $path   = str_contains($stored, '/') ? $stored : '<path_rra>/' . $stored;
            $path   = str_replace('<path_rra>/', $rra . '/', $path);

            if (!rrd_check_path($path)) {
                $total++;

                if (count($items) < $limit) {
                    $items[] = array('local_data_id' => $last, 'path' => $stored);
                }
            }
        }
    } while (count($rows) === 1000);

    return array('total' => $total, 'items' => $items);
}

/**
 * The DS minimum as rrdtool_function_create() and boost_rrdtool_function_create()
 * write it, or false, logged under $logopt, when the RRD must not be created.
 *
 * The minimum is written unquoted, and the shown create text is also run by the
 * realtime poller, so only a number or U without blanks may reach it. Older
 * form validation let other text through, and rows saved then are still read.
 */
function rrdtool_create_minimum($minimum, $local_data_id, $logopt)
{
    $minimum = (string) $minimum;
    if ($minimum === 'U' || (is_numeric($minimum) && !preg_match('/\s/', $minimum))) {
        return $minimum;
    }

    cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. Its minimum is not a number or U.', false, $logopt);

    return false;
}

/**
 * The DS argument of a create command for one data source row, or false,
 * logged under $logopt, when its minimum or maximum must not reach RRDtool.
 * $data_source['rrd_maximum'] is the maximum after any substitution.
 */
function rrdtool_create_ds($name, $type, array $data_source, $local_data_id, $logopt)
{
    // The name is written unquoted, so a line break would start another command.
    if (!rrdtool_ds_name_is_valid($name)) {
        cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. Its data source name is not valid for RRDtool.', false, $logopt);
        return false;
    }

    $minimum = rrdtool_create_minimum($data_source['rrd_minimum'], $local_data_id, $logopt);
    if ($minimum === false) {
        return false;
    }

    $maximum = rrdtool_create_maximum($minimum, $data_source['rrd_maximum'], $local_data_id, $logopt);
    if ($maximum === false) {
        return false;
    }

    return "DS:$name:$type:" . $data_source['rrd_heartbeat'] . ':' . $minimum . ':' . $maximum . RRD_NL;
}

/**
 * The DS maximum as rrdtool_function_create() and boost_rrdtool_function_create()
 * write it, or false, logged under $logopt, when the RRD must not be created.
 * A minimum and maximum of zero become U.
 *
 * A substituted maximum is device data. A line break would start another
 * RRDtool command, and is_numeric() accepts one around a number, so it is
 * refused first. Anything else but a number or U must stay inside this DS
 * argument, where RRDtool rejects it: the local pipe quotes it, and the proxy,
 * which would keep quotes as text, takes it only as one bare token.
 */
function rrdtool_create_maximum($minimum, $maximum, $local_data_id, $logopt)
{
    /* min==max==0 won't work with rrdtool */
    if ($minimum == 0 && $maximum == 0) {
        $maximum = 'U';
    }

    if (strpbrk((string) $maximum, "\r\n\0") !== false) {
        cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. The data source maximum contains a line break or NUL.', false, $logopt);
        return false;
    }

    if (is_numeric($maximum) || $maximum === 'U') {
        return $maximum;
    }

    // The proxy client rewrites the RRA root anywhere in a command string, so
    // any other maximum could reach the proxy changed. RRDtool would reject it anyway.
    $argument = rrdtool_uses_proxy() ? false : rrdtool_command_argument($maximum);
    if ($argument === false) {
        cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. Its maximum cannot be sent to RRDtool.', false, $logopt);
    }

    return $argument;
}

/** The RRA arguments of a create command, one per RRA row. */
function rrdtool_create_rras($rras, $consolidation_functions)
{
    $create_rra = '';
    /* loop through each available RRA for this DS */
    foreach ($rras as $rra) {
        $create_rra .= 'RRA:' . $consolidation_functions[$rra['consolidation_function_id']] . ':' . $rra['x_files_factor'] . ':' . $rra['steps'] . ':' . $rra['rows'] . RRD_NL;
    }

    return $create_rra;
}

/** As rrdtool_command_path(), logging under $logopt when the RRD cannot be created. */
function rrdtool_create_path($path, $local_data_id, $logopt)
{
    $quoted_path = rrdtool_command_path($path);
    if ($quoted_path === false) {
        cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. Its path cannot be sent to RRDtool.', false, $logopt);
    }

    return $quoted_path;
}

/**
 * Refuse a create path RRDtool cannot receive before anything touches the
 * disk, then make its structured-path directory. Returns false, or the path as
 * the create command writes it and the RRA root's owner and group.
 */
function rrdtool_create_prepare($data_source_path, $show_source, $use_proxy, $rrdtool_pipe, $local_data_id, $logopt)
{
    // Showing the command must not touch the disk; the owner and group are
    // only used once the file is created.
    if ($show_source == true) {
        return array('', null, null);
    }

    // The directory is made before RRDtool runs, so the path is checked first.
    if (!rrd_check_path($data_source_path)) {
        cacti_log('ERROR: RRD file for Data Source ' . $local_data_id . ' was not created. Its path is outside the RRA directory.', false, $logopt);

        return false;
    }

    $quoted_path = rrdtool_create_path($data_source_path, $local_data_id, $logopt);
    if ($quoted_path === false) {
        return false;
    }

    list($owner_id, $group_id) = rrdtool_create_structured_path($data_source_path, $use_proxy, $rrdtool_pipe, $logopt);

    return array($quoted_path, $owner_id, $group_id);
}

/**
 * Check for structured path configuration and, if in place, verify that the
 * RRD's directory exists and create it if not. $use_proxy is the shared
 * proxy-selection decision; $logopt tags the proxy commands.
 *
 * Returns the owner and group of the RRA root, which the caller also gives the
 * new RRD; both are null on Windows, where they are not looked up.
 *
 * @param string $data_source_path RRD file path, possibly under an extended path.
 * @param bool $use_proxy Whether creation will use the configured RRDtool proxy.
 * @param resource|array|false|null $rrdtool_pipe Existing local or proxy pipe.
 * @param string $logopt Log category for proxy and filesystem errors.
 *
 * @return array{int|null, int|null} RRA root owner and group identifiers.
 */
function rrdtool_create_structured_path($data_source_path, $use_proxy, $rrdtool_pipe, $logopt)
{
    global $config;

    $owner_id = null;
    $group_id = null;
    if ($config['cacti_server_os'] != 'win32') {
        $owner_id = fileowner($config['rra_path']);
        $group_id = filegroup($config['rra_path']);
    }

    if (read_config_option('extended_paths') == 'on') {
        if ($use_proxy) {
            if (false === rrdtool_execute(array('is_dir', dirname($data_source_path)), true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, $logopt)) {
                if (false === rrdtool_execute(array('mkdir', dirname($data_source_path)), true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, $logopt)) {
                    cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
                }
            }
        } elseif (!is_dir(dirname($data_source_path))) {
            if ($config['is_web'] == false || is_writable($config['rra_path'])) {
                try {
                    rrdtool_filesystem()->mkdir(dirname($data_source_path), 0775);
                    if ($config['cacti_server_os'] != 'win32' && posix_getuid() == 0) {
                        rrdtool_set_structured_path_ownership($data_source_path, $owner_id, $group_id, $logopt);
                    }
                } catch (\Symfony\Component\Filesystem\Exception\IOExceptionInterface $exception) {
                    cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
                }
            } else {
                cacti_log("WARNING: Poller has not created structured path '" . dirname($data_source_path) . "' yet.", false);
            }
        }
    }

    return array($owner_id, $group_id);
}

/**
 * Give each directory between the RRA root and $data_source_path the RRA
 * root's owner and group, stopping at the first one that cannot be changed.
 */
function rrdtool_set_structured_path_ownership($data_source_path, $owner_id, $group_id, $logopt)
{
    global $config;

    // The whole directory is checked first, so the walk below starts inside
    // the RRA root rather than wherever the RRA path text also appears.
    $directory = dirname($data_source_path);
    if (rrdtool_ownership_path($directory, $config['rra_path'], $logopt) === false) {
        return;
    }

    $rra_prefix = rtrim((string) realpath($config['rra_path']), '/') . '/';
    $success    = true;
    $paths      = explode('/', substr($directory, strlen(rtrim($config['rra_path'], '/') . '/')));
    $spath      = '';

    foreach ($paths as $path) {
        if ($path == '') {
            continue;
        }

        $spath .= '/' . $path;

        // lchown() and lchgrp() get only a canonical path inside the RRA root
        // that no symbolic link leads to.
        $checked   = rrdtool_ownership_path($config['rra_path'] . $spath, $config['rra_path'], $logopt);
        $real_path = $checked === false ? false : realpath($checked);
        if ($real_path === false || !str_starts_with($real_path, $rra_prefix)) {
            break;
        }

        $powner_id = fileowner($real_path);
        $pgroup_id = filegroup($real_path);

        if ($powner_id != $owner_id) {
            $success = lchown($real_path, $owner_id);
        }

        if ($pgroup_id != $group_id && $success) {
            $success = lchgrp($real_path, $group_id);
        }

        if (!$success) {
            cacti_log("ERROR: Unable to set directory permissions for '" . $config['rra_path'] . $spath . "'", false);
            break;
        }
    }
}

/**
 * Give a new RRD file the RRA root's owner and group. $failed holds the owner
 * and group failure messages as sprintf() formats; $missing is the message for
 * a file RRDtool did not create, or null to report both failures instead.
 */
function rrdtool_set_rrd_ownership($data_source_path, $owner_id, $group_id, $logopt, $failed, $missing = null)
{
    global $config;

    if (!file_exists($data_source_path)) {
        foreach ($missing === null ? $failed : array($missing) as $message) {
            cacti_log(sprintf($message, $data_source_path), false, $logopt);
        }

        return;
    }

    // lchown() and lchgrp() get only a canonical path inside the RRA root that
    // no symbolic link leads to.
    $checked   = rrdtool_ownership_path($data_source_path, $config['rra_path'], $logopt);
    $real_path = $checked === false ? false : realpath($checked);
    if ($real_path === false || !str_starts_with($real_path, rtrim((string) realpath($config['rra_path']), '/') . '/')) {
        return;
    }

    if (!lchown($real_path, (int) $owner_id)) {
        cacti_log(sprintf($failed[0], $data_source_path), false, $logopt);
    }

    if (!lchgrp($real_path, (int) $group_id)) {
        cacti_log(sprintf($failed[1], $data_source_path), false, $logopt);
    }
}

/**
 * The canonical path root may give to lchown() and lchgrp() for $path, or false,
 * logged, when that would act through a symbolic link.
 *
 * With a $root, every component from $root down to $path must be a plain
 * directory or file and the result must resolve inside $root. Without one,
 * which the maintenance archive needs because it may live anywhere, $path must
 * not be a link and no directory above it may be a link that root does not own.
 * lchown() never follows the last component; a directory above it swapped for
 * a link between this check and the call is not covered.
 */
function rrdtool_ownership_path($path, $root = null, $logopt = 'POLLER')
{
    clearstatcache(true);

    $real_path = false;

    if ($root === null) {
        $absolute  = str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
        $real_path = $path;
        $walk      = '';

        foreach (explode('/', trim($absolute, '/')) as $part) {
            $walk .= '/' . $part;

            // A link root made above the target, such as /var on macOS, is
            // system configuration; one any other account made may be planted.
            if (is_link($walk) && ($walk === $absolute || (lstat($walk)['uid'] ?? -1) !== 0)) {
                $real_path = false;

                break;
            }
        }
    } else {
        $base      = rtrim($root, '/') . '/';
        $real_root = realpath($root);
        $checked   = str_starts_with($path, $base) ? validate_relative_path_within(substr($path, strlen($base)), $root) : false;

        if ($checked !== false && $real_root !== false) {
            $real_path = realpath($checked);

            if ($real_path === false || $real_path !== $checked || !str_starts_with($real_path, rtrim($real_root, '/') . '/')) {
                $real_path = false;
            }
        }
    }

    if ($real_path === false) {
        cacti_log("WARNING: Not changing ownership of '$path', a symbolic link or outside the storage directory", false, $logopt);
    }

    return $real_path;
}

/**
 * __rrd_proxy_execute() sends paths relative to the RRA root, so a token is
 * checked in that form: a space in the local RRA directory never reaches the
 * proxy.
 */
function rrdtool_proxy_token($argument)
{
    global $config;

    $argument = (string) $argument;
    $rra_path = rtrim((string) ($config['rra_path'] ?? ''), '/');
    if ($rra_path === '') {
        return $argument;
    }

    // Only a leading root at a directory boundary is rewritten; the same text
    // elsewhere in a path, or a sibling such as /rrafast, is another place.
    if ($argument === $rra_path) {
        return '.';
    }

    return strncmp($argument, $rra_path . '/', strlen($rra_path) + 1) === 0 ? '.' . substr($argument, strlen($rra_path)) : $argument;
}

/**
 * Join an argument array for the RRDtool proxy as bare tokens. rrdproxy splits
 * on whitespace and resolves path operands with realpath() as sent
 * (rrdp_resolve_command_paths() in its lib/functions.php at 54aad57), so
 * quoting breaks its path checks. An argument it cannot carry bare is refused
 * and nothing is sent.
 */
function rrdtool_proxy_command(array $command, $logopt)
{
    $verb    = array_shift($command);
    $command = array_map('rrdtool_proxy_token', $command);
    foreach ($command as $argument) {
        if (!rrdtool_proxy_token_is_safe($argument)) {
            cacti_log('ERROR: RRDtool ' . $verb . ' was not sent to the RRDtool proxy. An argument is empty or contains whitespace, a quote, a backslash or NUL.', false, $logopt);
            return false;
        }
    }

    return $verb . ' ' . implode(' ', $command);
}

function __rrd_execute($command_line, $log_to_stdout, $output_flag, $rrdtool_pipe = false, $logopt = 'WEBLOG')
{
    global $config;




    if (is_array($command_line)) {
        $command_line = rrdtool_pipe_command($command_line, $logopt);
        if ($command_line === false) {
            return false;
        }
    }

    // Fold continuation lines before sending a single IPC command.
    $command_line = str_replace("\\\n", ' ', $command_line);

    $owned = & rrd_acknowledged_pipes();
    if (is_resource($rrdtool_pipe) && isset($owned[(int) $rrdtool_pipe])) {
        list($acknowledged, $response) = rrd_acknowledged_command($rrdtool_pipe, $command_line);
        if (!$acknowledged && !$owned[(int) $rrdtool_pipe]['failed'] && preg_match('/^ERROR:([^\r\n]*)\r?\n/m', $response, $error)) {
            $rejection = & rrdtool_last_rejection();
            $rejection = trim($error[1]);
        }
        if ($owned[(int) $rrdtool_pipe]['echo']) {
            print $response;
        }
        if ($output_flag === RRDTOOL_OUTPUT_BOOLEAN) {
            return $acknowledged;
        }
        if (!$acknowledged) {
            return false;
        }
        rrdtool_trim_output($response);
        return $output_flag === RRDTOOL_OUTPUT_NULL ? null : $response;
    }
    // A legacy write-only pipe cannot acknowledge a boolean request. Running it
    // through another process could overtake commands already queued on this pipe.
    if (defined('RRDTOOL_OUTPUT_BOOLEAN') && $output_flag === RRDTOOL_OUTPUT_BOOLEAN && is_resource($rrdtool_pipe)) {
        cacti_log('ERROR: Boolean RRD commands require an acknowledged pipe; command not submitted.', false, $logopt);
        return false;
    }
    // Callers without a response pipe use the synchronous fallback.
    if (defined('RRDTOOL_OUTPUT_BOOLEAN') && $output_flag === RRDTOOL_OUTPUT_BOOLEAN) {
        if ($config['cacti_server_os'] !== 'win32') {
            $temporary = __rrd_init(false, true);
            if (!is_resource($temporary)) {
                return false;
            }
            try {
                return __rrd_execute($command_line, $log_to_stdout, $output_flag, $temporary, $logopt);
            } finally {
                __rrd_close($temporary);
            }
        }
        $rrdtool_pipe = false;
    }

    static $last_command;

    if (!is_numeric($output_flag)) {
        $output_flag = RRDTOOL_OUTPUT_STDOUT;
    }

    /* WIN32: before sending this command off to rrdtool, get rid
    of all of the backslash (\) characters. Unix does not care; win32 does.
    Also make sure to replace all of the backslashes at the end of the line,
    but make sure not to get rid of newlines (\n) that are supposed to be
    in there (text format) */
    $command_line = str_replace("\\\n", ' ', $command_line);

    /* output information to the log file if appropriate */
    cacti_log('CACTI2RRD: ' . read_config_option('path_rrdtool') . " $command_line", $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);

    $merge_stderr = false;
    /* if we want to see the error output from rrdtool; make sure to specify this */
    if ($config['cacti_server_os'] != 'win32') {
        if (($output_flag == RRDTOOL_OUTPUT_STDERR || $output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) && !is_resource($rrdtool_pipe)) {
            $merge_stderr = true;
        }
    }

    /* use popen to eliminate the zombie issue */
    if ($config['cacti_server_os'] == 'unix') {
        $pipe_mode = 'r';
    } else {
        $pipe_mode = 'rb';
    }

    /* an empty $rrdtool_pipe array means no fp is available */
    if (!is_resource($rrdtool_pipe)) {
        if (str_starts_with($command_line, 'fetch') || str_starts_with($command_line, 'info')) {
            rrdtool_set_language('en');
        } else {
            rrdtool_set_language();
        }

        $web_context = rrdtool_legacy_web_context();
        $web_context->releaseSession();

        if (is_file(read_config_option('path_rrdtool')) && is_executable(read_config_option('path_rrdtool'))) {
            $descriptorspec = array(
                0 => array('pipe', 'r'),
                1 => array('pipe', 'w')
            );
            /* the shell redirection " 2>&1" this replaces */
            if ($merge_stderr) {
                $descriptorspec[2] = array('redirect', 1);
            }

            $web_context->prepareProcess((bool) $config['is_web'], $config['is_web'] ? ($_COOKIE['CactiTimeZone'] ?? null) : null);
            if ($config['cacti_server_os'] === 'win32') {
                require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/WindowsOneShotRrdtool.php';
                $timeout = max(1, min(3600, (int) ($config['rrd_command_timeout'] ?? 60)));
                $deadline = hrtime(true) + $timeout * 1000000000;
                $cap = rrd_command_deadline();
                if ($cap !== null && $cap < $deadline) {
                    $deadline = $cap;
                }
                $command = array(read_config_option('path_rrdtool'), '-');
                $input = escape_command($command_line) . "\r\nquit\r\n";
                $capture = $output_flag !== RRDTOOL_OUTPUT_NULL;
                $exchange = new \Kadupul\Graphing\Infrastructure\Rrd\WindowsOneShotRrdtool();
                $result = $exchange->run($command, $input, $deadline, $capture);
                $output = $result['completed'] ? $result['output'] : false;
                $status = $result['status'];
                unset($result);
            } else {
                $process = rrdtool_pipe_process($descriptorspec, $pipes);

                if (!is_resource($process)) {
                    unset($process);
                } else {
                    if ($config['cacti_server_os'] === 'unix') {
                        require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/OneShotRrdtool.php';
                        $timeout = max(1, min(3600, (int) ($config['rrd_command_timeout'] ?? 60)));
                        $deadline = hrtime(true) + $timeout * 1000000000;
                        $cap = rrd_command_deadline();
                        if ($cap !== null && $cap < $deadline) {
                            $deadline = $cap;
                        }
                        $capture = in_array($output_flag, array(RRDTOOL_OUTPUT_STDOUT, RRDTOOL_OUTPUT_GRAPH_DATA, RRDTOOL_OUTPUT_STDERR, RRDTOOL_OUTPUT_RETURN_STDERR));
                        $input = escape_command($command_line) . "\r\nquit\r\n";
                        $exchange = new \Kadupul\Graphing\Infrastructure\Rrd\OneShotRrdtool();
                        $result = $exchange->run($process, $pipes, $input, $deadline, $capture);
                        $output = $result['completed'] ? $result['output'] : false;
                        unset($process, $result);
                    }
                }
            }
        } else {
            cacti_log("ERROR: RRDtool executable not found, not executable or error in path '" . read_config_option('path_rrdtool') . "'.  No output written to RRDfile.");
        }

        rrdtool_reset_language();
    } else {
        $original_rrdtool_pipe = $rrdtool_pipe;
        try {
            $i = 0;
            while (1) {
                if (fwrite($rrdtool_pipe, escape_command(" $command_line") . "\r\n") === false) {
                    cacti_log("ERROR: Detected RRDtool Crash on '$command_line'.  Last command was '$last_command'");

                    // Reopening would release the exclusive lease and invalidate the
                    // dump snapshot. Abort this rewrite instead of retrying it.
                    if (rrd_maintenance_pipe_is_exclusive($rrdtool_pipe)) {
                        rrd_close($rrdtool_pipe);
                        throw new RuntimeException('RRD rewrite pipe failed; the operation was aborted without retry.');
                    }

                    /* close the invalid pipe */
                    rrd_close($rrdtool_pipe);

                    if ($i > 4) {
                        cacti_log("FATAL: RRDtool Restart Attempts Exceeded. Giving up on '$command_line'.");
                        return false;
                    }
                    $i++;

                    /* open a new rrdtool process */
                    $rrdtool_pipe = rrd_init();
                    if (!is_resource($rrdtool_pipe)) {
                        cacti_log("FATAL: RRDtool could not be restarted. Giving up on '$command_line'.");
                        return false;
                    }

                    continue;
                } else {
                    fflush($rrdtool_pipe);

                    break;
                }
            }
        } finally {
            /* A private recovery child must finish before returning. Later
             * calls with the closed original pipe use synchronous execution. */
            if ($rrdtool_pipe !== $original_rrdtool_pipe && is_resource($rrdtool_pipe)) {
                rrd_close($rrdtool_pipe);
            }
        }
    }

    /* store the last command to provide rrdtool segfault diagnostics */
    $last_command = $command_line;

    if (isset($output) && $output === false) {
        cacti_log('ERROR: RRDtool one-shot response was unavailable or timed out; command outcome is unconfirmed.', false, $logopt);
        return false;
    }
    if (!isset($fp) && !isset($output)) {
        return (defined('RRDTOOL_OUTPUT_BOOLEAN') && $output_flag === RRDTOOL_OUTPUT_BOOLEAN) ? false : null;
    }

    if ((defined('RRDTOOL_OUTPUT_BOOLEAN') && $output_flag === RRDTOOL_OUTPUT_BOOLEAN)) {
        if (is_string($output) && preg_match('/^ERROR:([^\r\n]*)\r?$/m', $output, $error)) {
            $rejection = & rrdtool_last_rejection();
            $rejection = trim($error[1]);
        }
        return $status === 0 && is_string($output)
            && preg_match('/^OK(?: u:[^\r\n]+)?\r?$/m', $output) === 1
            && preg_match('/^ERROR:/m', $output) !== 1;
    }

    switch ($output_flag) {
        case RRDTOOL_OUTPUT_STDOUT:
        case RRDTOOL_OUTPUT_GRAPH_DATA:
            if (isset($fp)) {
                $output = '';
                while (!feof($fp)) {
                    $output .= fgets($fp, 4096);
                }
            }

            if (isset($process)) {
                fclose($fp);
                proc_close($process);
            }

            rrdtool_trim_output($output);

            return $output;
            break;
        case RRDTOOL_OUTPUT_STDERR:
        case RRDTOOL_OUTPUT_RETURN_STDERR:
            if (isset($fp)) {
                $output = '';
                while (!feof($fp)) {
                    $output .= fgets($fp, 4096);
                }
            }

            if (isset($process)) {
                fclose($fp);
                proc_close($process);
            }

            rrdtool_trim_output($output);

            if (substr($output, 1, 3) == 'PNG') {
                return 'OK';
            }

            if (str_starts_with($output, '<?xml')) {
                return 'SVG/XML Output OK';
            }

            if ($output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) {
                return $output;
            } else {
                print $output;
            }

            break;
        case RRDTOOL_OUTPUT_NULL:
        default:
            /* Even callers discarding output must wait for queued writes
             * before the maintenance lock can be released. Drain first so
             * the child cannot block on a full stdout pipe. */
            if (isset($fp)) {
                while (!feof($fp)) {
                    fread($fp, 8192);
                }
            }
            if (isset($process)) {
                fclose($fp);
                proc_close($process);
            }
            return;
            break;
    }
}

function rrdtool_trim_output(&$output)
{
    global $config;

    /* When using RRDtool with proc_open for long strings
     * and using the '-' to handle standard in from inside
     * the process, RRDtool automatically appends stderr
     * to stdout for batch programs to parse the output
     * string.  So, therefore, we have to prune that
     * output.
     */
    if ($config['cacti_server_os'] == 'win32') {
        // Remove the final protocol trailer without trimming binary payload bytes.
        $okpos = strrpos($output, 'OK');
        if ($okpos !== false && preg_match('/\AOK(?: u:[^\r\n]*)?\r?\n\z/', substr($output, $okpos)) === 1) {
            $output = substr($output, 0, $okpos);
        }
    } else {
        $okpos = strrpos($output, 'OK u:');
        if ($okpos !== false) {
            $output = substr($output, 0, $okpos);
        }
    }
}

function __rrd_proxy_execute($command_line, $log_to_stdout, $output_flag, $rrdp = '', $logopt = 'WEBLOG')
{
    global $config;

    static $last_command;
    $end_of_packet = "_EOP_\r\n";
    $end_of_sequence = "_EOT_\r\n";

    if (is_array($command_line)) {
        $command_line = rrdtool_proxy_command($command_line, $logopt);
        if ($command_line === false) {
            return false;
        }
    }

    if (!is_numeric($output_flag)) {
        $output_flag = RRDTOOL_OUTPUT_STDOUT;
    }

    /* WIN32: before sending this command off to rrdtool, get rid
    of all of the '\' characters. Unix does not care; win32 does.
    Also make sure to replace all of the fancy "\"s at the end of the line,
    but make sure not to get rid of the "\n"s that are supposed to be
    in there (text format) */
    $command_line = rrdtool_proxy_relative_paths(str_replace("\\\n", ' ', $command_line));
    $existence_check = str_starts_with($command_line, 'file_exists ');

    /* output information to the log file if appropriate */
    cacti_log('CACTI2RRDP: ' . read_config_option('path_rrdtool') . " $command_line", $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);

    /* store the last command to provide rrdtool segfault diagnostics */
    $last_command = $command_line;
    $rrdp_auto_close = false;

    if (!$rrdp) {
        $rrdp = __rrd_proxy_init($logopt);
        $rrdp_auto_close = true;
    }

    if (!$rrdp) {
        cacti_log('CACTI2RRDP ERROR: Unable to connect to RRDtool proxy.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
        return null;
    } else {
        cacti_log('CACTI2RRDP NOTE: Connection to RRDtool proxy has already been established.', $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);
    }

    $rrdp_socket = $rrdp[0];
    $rrdp_public_key = $rrdp[1];

    $timeout = max(1, min(3600, (int) ($config['rrd_command_timeout'] ?? 60)));
    $deadline = hrtime(true) + $timeout * 1000000000;
    $cap = rrd_command_deadline();
    if ($cap !== null && $cap < $deadline) {
        $deadline = $cap;
    }

    if (strlen($command_line) >= 8192) {
        $command_line = gzencode($command_line, 1);
    }
    $frame = encrypt($command_line, $rrdp_public_key);
    if ($frame === false) {
        cacti_log('CACTI2RRDP ERROR: Unable to encrypt the command for the RRDtool proxy; nothing was sent.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
        if ($rrdp_auto_close) {
            __rrd_proxy_close($rrdp);
        }
        return null;
    }
    if (hrtime(true) >= $deadline) {
        cacti_log('CACTI2RRDP ERROR: Data Transfer - Time-out while reading.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
        rrdtool_proxy_abort($rrdp_socket);
        return null;
    }
    if (!rrdtool_proxy_write($rrdp_socket, $frame . $end_of_sequence)) {
        cacti_log('CACTI2RRDP ERROR: Unable to send the command to the RRDtool proxy.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
        if ($rrdp_auto_close) {
            __rrd_proxy_close($rrdp);
        }
        return null;
    }

    $input = '';
    $output = '';

    while (1) {
        $remaining = $deadline - hrtime(true);
        $read = array($rrdp_socket);
        $write = $except = null;
        $ready = $remaining > 0
            ? @socket_select($read, $write, $except, intdiv($remaining, 1000000000), intdiv($remaining % 1000000000, 1000))
            : 0;
        if ($ready === false || $ready === 0) {
            cacti_log('CACTI2RRDP ERROR: Data Transfer - Time-out while reading.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
            // No quit frame: another write could block, and late replies must
            // never be consumed as the acknowledgement of the next command.
            rrdtool_proxy_abort($rrdp_socket);
            return null;
        }
        $recv = socket_read($rrdp_socket, 100000, PHP_BINARY_READ);
        if ($recv === false) {
            cacti_log('CACTI2RRDP ERROR: Data Transfer - Time-out while reading.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
            break;
        } elseif ($recv == '') {
            /* session closed by Proxy */
            if ($output) {
                cacti_log('CACTI2RRDP ERROR: Session closed by Proxy.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
            }
            break;
        } else {
            $input .= $recv;
            if (str_contains($input, $end_of_sequence)) {
                $input = str_replace($end_of_sequence, '', $input);
                $transactions = explode($end_of_packet, $input);
                foreach ($transactions as $transaction) {
                    $packet = $transaction;
                    $transaction = decrypt($transaction);
                    if ($transaction === false) {
                        cacti_log("CACTI2RRDP ERROR: Proxy message decryption failed: ###" . $packet . '###', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
                        break 2;
                    }
                    if (str_starts_with($transaction, "\x1f\x8b")) {
                        $transaction = gzdecode($transaction);
                    }
                    $output .= $transaction;
                    if (substr_count($output, 'OK u') || substr_count($output, 'ERROR:')) {
                        cacti_log('RRDP: ' . $output, $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);
                        break 2;
                    }
                }
            }
        }
    }

    if ($rrdp_auto_close) {
        __rrd_proxy_close($rrdp);
    }

    switch ($output_flag) {
        case RRDTOOL_OUTPUT_NULL:
            return;
        case RRDTOOL_OUTPUT_STDOUT:
        case RRDTOOL_OUTPUT_GRAPH_DATA:
            $error_status = preg_match('/^ERROR:([^\r\n]*)/m', $output, $error);
            if ($error_status !== 0) {
                if ($error_status === 1) {
                    $rejection = & rrdtool_last_rejection();
                    $rejection = trim($error[1]);
                }
                return false;
            }
            $okpos = strrpos($output, 'OK');
            if ($okpos === false || preg_match('/\AOK(?: u:[^\r\n]+)?(?:\r?\n)?\z/', substr($output, $okpos)) !== 1) {
                return false;
            }
            return rtrim(substr($output, 0, $okpos));
            break;
        case RRDTOOL_OUTPUT_STDERR:
        case RRDTOOL_OUTPUT_RETURN_STDERR:
            if (substr($output, 1, 3) == 'PNG') {
                return 'OK';
            }
            if (str_starts_with($output, 'GIF87')) {
                return 'OK';
            }
            if (str_starts_with($output, '<?xml')) {
                return 'SVG/XML Output OK';
            }
            if ($output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) {
                return $output;
            } else {
                print $output;
            }
            break;
        case RRDTOOL_OUTPUT_BOOLEAN:
            if (preg_match('/^ERROR:([^\r\n]*)\r?$/m', $output, $error)) {
                $rejection = & rrdtool_last_rejection();
                $rejection = trim($error[1]);
            }
            if (str_contains($output, 'ERROR:')) {
                // Only the proxy's bare missing-file reply can authorize creation.
                // Transport and RRDtool errors leave existence unknown.
                if ($existence_check) {
                    return rtrim($output, "\r\n") === 'ERROR:' ? false : null;
                }
                return false;
            }
            // Incomplete replies cannot authorize recreating an existing proxy RRD.
            return preg_match('/^OK(?: u:[^\r\n]+)?\r?$/m', $output) === 1 ? true : null;
            break;
    }
}

function rrdtool_function_interface_speed($data_local)
{
    $ifHighSpeed = db_fetch_cell_prepared(
        'SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifHighSpeed"',
        array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
    );

    $ifSpeed = db_fetch_cell_prepared(
        'SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifSpeed"',
        array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
    );

    if (!empty($ifHighSpeed)) {
        $speed = $ifHighSpeed * 1000000;
    } elseif (!empty($ifSpeed)) {
        $speed = $ifSpeed;
    } else {
        $speed = read_config_option('default_interface_speed');

        if (empty($speed)) {
            $speed = '10000000000000';
        } else {
            $speed = $speed * 1000000;
        }
    }

    return $speed;
}

function rrdtool_function_create($local_data_id, $show_source, $rrdtool_pipe = false)
{
    global $config, $data_source_types, $consolidation_functions, $encryption;

    include($config['include_path'] . '/global_arrays.php');

    $data_source_path = get_data_source_path($local_data_id, true);

    if (!rrd_check_path($data_source_path, null, 'POLLER')) {
        return false;
    }

    /* ok, if that passes lets check to make sure an rra does not already
    exist, the last thing we want to do is overright data! */
    if ($show_source != true) {
        if (rrdtool_uses_proxy()) {
            if (rrdtool_execute(array('file_exists', $data_source_path), true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER') !== false) {
                return -1;
            }
        } elseif (file_exists($data_source_path)) {
            return -1;
        }
    }

    /* the first thing we must do is make sure there is at least one
    rra associated with this data source... *
    UPDATE: As of version 0.6.6, we are splitting this up into two
    SQL strings because of the multiple DS per RRD support. This is
    not a big deal however since this function gets called once per
    data source */

    $rras = db_fetch_assoc_prepared(
        'SELECT dtd.rrd_step, dsp.x_files_factor,
		dspr.steps, dspr.rows, dspc.consolidation_function_id,
		(dspr.rows*dspr.steps) AS rra_order
		FROM data_template_data AS dtd
		LEFT JOIN data_source_profiles AS dsp
		ON dtd.data_source_profile_id=dsp.id
		LEFT JOIN data_source_profiles_rra AS dspr
		ON dsp.id=dspr.data_source_profile_id
		LEFT JOIN data_source_profiles_cf AS dspc
		ON dsp.id=dspc.data_source_profile_id
		WHERE dtd.local_data_id = ?
		AND (dspr.steps IS NOT NULL OR dspr.rows IS NOT NULL)
		ORDER BY dspc.consolidation_function_id, rra_order, dspr.steps',
        array($local_data_id)
    );

    /* if we find that this DS has no RRA associated; get out */
    if (cacti_sizeof($rras) <= 0) {
        cacti_log("ERROR: There are no RRA's assigned to local_data_id: $local_data_id.");
        return false;
    }

    /* create the "--step" line */
    $create_ds = RRD_NL . '--start 0 --step ' . $rras[0]['rrd_step'] . ' ' . RRD_NL;

    /**
     * We have to check for Non-Templated Data Source first as they may not include
     * a graph.  So, for that case, we need the RRDfile to include all data sources
     */
    $data_template_id = db_fetch_cell_prepared(
        'SELECT data_template_id
		FROM data_local
		WHERE id = ?',
        array($local_data_id)
    );

    if ($data_template_id > 0) {
        $data_sources = db_fetch_assoc_prepared(
            'SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON dtr.id = gti.task_item_id
			WHERE local_data_id = ?
			ORDER BY local_data_template_rrd_id',
            array($local_data_id)
        );
    } else {
        $data_sources = db_fetch_assoc_prepared(
            'SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			WHERE local_data_id = ?
			ORDER BY local_data_template_rrd_id',
            array($local_data_id)
        );
    }

    /**
     * ONLY make a new DS entry if:
     *
     * - There are multiple data sources and this item is not the main one.
     * - There are only one data source (then use it)
     */
    if (cacti_sizeof($data_sources)) {
        $data_local = db_fetch_row_prepared(
            'SELECT host_id,
			snmp_query_id, snmp_index
			FROM data_local
			WHERE id = ?',
            array($local_data_id)
        );

        $speed = rrdtool_function_interface_speed($data_local);

        foreach ($data_sources as $data_source) {
            /* use the cacti ds name by default or the user defined one, if entered */
            $data_source_name = get_data_source_item_name($data_source['id']);

            // Trim the data source maximum
            $data_source['rrd_maximum'] = trim($data_source['rrd_maximum']);

            if ($data_source['rrd_maximum'] == 'U') {
                /* in case no maximum is given, use "Undef" value */
                $data_source['rrd_maximum'] = 'U';
            } elseif (str_contains($data_source['rrd_maximum'], '|query_')) {
                /* in case a query variable is given, evaluate it */
                if ($data_source['rrd_maximum'] == '|query_ifSpeed|' || $data_source['rrd_maximum'] == '|query_ifHighSpeed|') {
                    $data_source['rrd_maximum'] = $speed;
                } else {
                    $data_source['rrd_maximum'] = trim(substitute_snmp_query_data($data_source['rrd_maximum'], $data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']), " \t\n\r\x0B");
                }
            } elseif ($data_source['rrd_maximum'] != 'U' && (float) $data_source['rrd_maximum'] <= (float) $data_source['rrd_minimum']) {
                /* max > min required, but take care of an "Undef" value */
                if ($data_source['data_source_type_id'] == 1 || $data_source['data_source_type_id'] == 4) {
                    $data_source['rrd_maximum'] = 'U';
                } else {
                    $data_source['rrd_maximum'] = (float) $data_source['rrd_minimum'] + 1;
                }
            }

            $ds = rrdtool_create_ds($data_source_name, $data_source_types[$data_source['data_source_type_id']], $data_source, $local_data_id, 'POLLER');
            if ($ds === false) {
                return false;
            }

            $create_ds .= $ds;
        }
    }

    $create_rra = rrdtool_create_rras($rras, $consolidation_functions);

    $prepared = rrdtool_create_prepare($data_source_path, $show_source, rrdtool_uses_proxy(), $rrdtool_pipe, $local_data_id, 'POLLER');
    if ($prepared === false) {
        return false;
    }
    list($quoted_path, $owner_id, $group_id) = $prepared;

    if ($show_source == true) {
        return read_config_option('path_rrdtool') . ' create' . RRD_NL . "$data_source_path$create_ds$create_rra";
    } else {
        $success = rrdtool_execute("create $quoted_path $create_ds$create_rra", true, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe, 'POLLER');
        if (!is_string($success)) {
            return false;
        }

        if ($config['cacti_server_os'] != 'win32' && posix_getuid() == 0) {
            rrdtool_set_rrd_ownership($data_source_path, $owner_id, $group_id, 'POLLER', array("ERROR: Unable to set ownership for '%s'", "ERROR: Unable to set group for '%s'"), "ERROR: RRD file '%s' does not exist for ownership assignment");
        }

        return $success;
    }
}

/** Only timestamps that RRDtool can no longer accept are terminal.
 * Schema mismatches remain retryable until the RRD definition is repaired.
 */
function rrdtool_rejection_is_permanent($reason)
{
    return is_string($reason) && (bool) preg_match(
        '/^(?:[^\r\n]+: )?illegal attempt to update using time \d+ when last update time is \d+/',
        $reason
    );
}

/**
 * Write the cached samples to their RRD files. Each path must be inside
 * $rra_base, which is the RRA directory unless the caller updates files that
 * live elsewhere, as the realtime poller does with its cache directory.
 */
function rrdtool_function_update($update_cache_array, $rrdtool_pipe = false, &$completed = null, &$rejected = null, $rra_base = null)
{
    static $retained_logs = array();
    /* lets count the number of rrd files processed */
    $rrds_processed = 0;
    $completed = array();
    /* Paths whose retained samples RRDtool refused, with its reason. */
    $rejected = array();
    $failed = false;

    foreach ($update_cache_array as $rrd_path => $rrd_fields) {
        $create_rrd_file = false;

        if (is_array($rrd_fields['times']) && cacti_sizeof($rrd_fields['times'])) {
            // Samples for a path outside the RRA directory would never be written, so they
            // go to the dead letter table with the other refused samples instead of
            // growing the poller output on every cycle.
            if (!rrd_check_path($rrd_path, $rra_base)) {
                cacti_log('ERROR: RRD samples moved aside for Data Source ' . $rrd_fields['local_data_id'] . '. Its path is outside the RRA directory.', false, 'POLLER');
                foreach (array_keys($rrd_fields['times']) as $update_time) {
                    $completed[$rrd_path][$update_time] = false;
                }
                $rejected[$rrd_path] = 'RRD path is outside the RRA directory';
                $failed = true;
                continue;
            }

            // Samples for a path RRDtool cannot be given stay queued, as for
            // any other failed update.
            $quoted_path = rrdtool_command_path($rrd_path);
            if ($quoted_path === false) {
                cacti_log('ERROR: RRD pending samples retained for Data Source ' . $rrd_fields['local_data_id'] . '. Its path cannot be sent to RRDtool.', false, 'POLLER');
                $failed = true;
                continue;
            }

            /* create the rrd if one does not already exist */
            if (rrdtool_uses_proxy()) {
                $file_exists = rrdtool_execute(array('file_exists', $rrd_path), true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER');
            } else {
                $file_exists = file_exists($rrd_path);
            }

            ksort($rrd_fields['times']);

            if ($file_exists === null) {
                cacti_log('ERROR: RRD pending samples retained for Data Source ' . $rrd_fields['local_data_id'] . '. Unable to confirm RRD existence.', false, 'POLLER');
                $failed = true;
                continue;
            }

            if ($file_exists === false) {
                $times = array_keys($rrd_fields['times']);
                if (rrdtool_function_create($rrd_fields['local_data_id'], false, $rrdtool_pipe) === false) {
                    $failed = true;
                    continue;
                }
                $create_rrd_file = true;
            }

            if (isset($rrd_fields['data_template_id'])) {
                $data_template_id = $rrd_fields['data_template_id'];
            } else {
                $data_template_id = db_fetch_cell_prepared(
                    'SELECT data_template_id
					FROM data_local
					WHERE id = ?',
                    array($rrd_fields['local_data_id'])
                );
            }

            if ($data_template_id > 0) {
                $unused_data_source_names = array_rekey(
                    db_fetch_assoc_prepared(
                        'SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
						FROM data_template_rrd AS dtr
						LEFT JOIN graph_templates_item AS gti
						ON dtr.id = gti.task_item_id
						WHERE dtr.local_data_id = ?
						AND gti.task_item_id IS NULL',
                        array($rrd_fields['local_data_id'])
                    ),
                    'data_source_name',
                    'data_source_name'
                );
            } else {
                $unused_data_source_names = array();
            }

            foreach ($rrd_fields['times'] as $update_time => $field_array) {
                if (empty($update_time)) {
                    /* default the rrdupdate time to now */
                    $rrd_update_values = 'N:';
                } else {
                    $rrd_update_values = $update_time . ':';
                }

                $rrd_update_template = '';
                foreach ($field_array as $field_name => $value) {
                    if (!preg_match('/^[a-zA-Z0-9_-]{1,19}$/D', (string) $field_name)) {
                        cacti_log('ERROR: Invalid RRD field discarded (not written): ' . json_encode(array('path' => $rrd_path, 'time' => $update_time, 'field' => $field_name, 'value' => $value)), false, 'POLLER');
                        unset($field_array[$field_name]);
                    }
                }
                if (!$field_array) {
                    cacti_log('ERROR: RRD sample has no valid fields (not written): ' . json_encode(array('path' => $rrd_path, 'time' => $update_time)), false, 'POLLER');
                    $completed[$rrd_path][$update_time] = false;
                    $failed = true;
                    continue;
                }

                foreach ($field_array as $field_name => $value) {
                    if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field_name])) {
                        continue;
                    }

                    if ($rrd_update_template != '') {
                        $rrd_update_template .= ':';
                        $rrd_update_values   .= ':';
                    }

                    $rrd_update_template .= $field_name;

                    /* Sanitize control characters that poison the rrdtool IPC pipe */
                    if (is_string($value)) {
                        $value = trim($value);
                    }

                    /* Enforce strict fail-closed NaN propagation */
                    if ($value === null || $value === '' || !is_numeric($value)) {
                        $rrd_update_values .= 'U';
                    } else {
                        /* Force standard decimal separator to bypass LC_NUMERIC locale
                           bugs without truncating 64-bit counter precision */
                        $rrd_update_values .= str_replace(',', '.', (string) $value);
                    }
                }

                if (isset($rrd_fields['template']) && $rrd_update_template == '') {
                    $rrd_update_template = $rrd_fields['template'];
                }

                if (!rrdtool_ds_template_is_valid($rrd_update_template)) {
                    cacti_log('ERROR: RRD sample has an invalid update template (not written): ' . json_encode(array('path' => $rrd_path, 'time' => $update_time)), false, 'POLLER');
                    $completed[$rrd_path][$update_time] = false;
                    $failed = true;
                    continue;
                }

                // Never advance this RRD's timestamp after dropping a valid field.
                // A schema mismatch must retain the full sample for replay after repair.
                $updated = rrdtool_execute("update $quoted_path --template $rrd_update_template $rrd_update_values", true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER');

                if ($updated !== true) {
                    $rejection = rrdtool_last_rejection();
                    if (rrdtool_rejection_is_permanent($rejection)) {
                        // Record the rejected update before deciding whether its
                        // timestamp can be consumed safely.
                        cacti_log('ERROR: RRDtool rejected sample (not written): ' . json_encode(array('path' => $rrd_path, 'time' => $update_time, 'values' => $field_array, 'reason' => $rejection)), false, 'POLLER');
                        $failed = true;
                        $completed[$rrd_path][$update_time] = false;
                        continue;
                    }
                    $now = hrtime(true);
                    $previous = $retained_logs[$rrd_path] ?? null;
                    if ($previous === null || $previous['reason'] !== $rejection || $now - $previous['time'] >= 60000000000) {
                        $retained_logs[$rrd_path] = array('time' => $now, 'reason' => $rejection);
                        cacti_log('ERROR: RRD pending sample retained for retry: ' . json_encode(array('path' => $rrd_path, 'time' => $update_time, 'reason' => $rejection ?: 'No acknowledgement received', 'action' => 'Repair the reported schema or storage error before replay; monitor queue growth.')), false, 'POLLER');
                    }
                    if (is_string($rejection) && $rejection !== '') {
                        $rejected[$rrd_path] = $rejection;
                    }
                    $failed = true;
                    break;
                }
                unset($retained_logs[$rrd_path]);
                $completed[$rrd_path][$update_time] = true;
                $rrds_processed++;
            }
        }
    }

    return $failed ? false : $rrds_processed;
}

/**
 * Tune a data source's RRDfile.
 *
 * @param array $rrd_tune_array Data source id, type and the options to change.
 *
 * @return bool True when every option was applied, or there was nothing to change.
 */
function rrdtool_function_tune($rrd_tune_array)
{
    global $config, $data_source_types;

    if (getenv('RRDCACHED_ADDRESS')) {
        cacti_log('ERROR: Stop external RRD writers and disable RRDCACHED_ADDRESS before tuning.');
        return false;
    }

    include($config['include_path'] . '/global_arrays.php');

    $data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
    $data_source_type = $data_source_types[$rrd_tune_array['data-source-type']] ?? '';
    $data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);

    // A NUL cannot be passed in an argument, and escapeshellarg() throws on one.
    foreach (array($data_source_name, $data_source_path, $rrd_tune_array['heartbeat'], $rrd_tune_array['minimum'], $rrd_tune_array['maximum'], $rrd_tune_array['data-source-rename']) as $value) {
        if (str_contains((string) $value, "\0")) {
            cacti_log('ERROR: RRD tuning refused a value containing a NUL byte; no changes were made.');
            return false;
        }
    }

    if (!rrd_check_path($data_source_path, null, 'WEBLOG')) {
        return false;
    }

    $rrd_tune = array();
    if ($rrd_tune_array['heartbeat'] != '') {
        $rrd_tune['--heartbeat'] = $data_source_name . ':' . $rrd_tune_array['heartbeat'];
    }

    if ($rrd_tune_array['minimum'] != '') {
        $rrd_tune['--minimum'] = $data_source_name . ':' . $rrd_tune_array['minimum'];
    }

    if ($rrd_tune_array['maximum'] != '') {
        $rrd_tune['--maximum'] = $data_source_name . ':' . $rrd_tune_array['maximum'];
    }

    // An empty or unknown type leaves the data source type unchanged.
    if ($data_source_type != '') {
        $rrd_tune['--data-source-type'] = $data_source_name . ':' . $data_source_type;
    }

    if ($rrd_tune_array['data-source-rename'] != '') {
        $rrd_tune['--data-source-rename'] = $data_source_name . ':' . $rrd_tune_array['data-source-rename'];
    }

    if (count($rrd_tune)) {
        if (file_exists($data_source_path) == true) {
            if (is_file(read_config_option('path_rrdtool')) && is_executable(read_config_option('path_rrdtool'))) {
                // The shell-quoted form is kept for the log only. CR and LF are
                // removed from each argument, as cacti_escapeshellarg() does.
                $rrdtool_argv = array(read_config_option('path_rrdtool'), 'tune', str_replace(array("\r", "\n"), '', $data_source_path));
                $rrdtool_cmd = cacti_escapeshellcmd(read_config_option('path_rrdtool')) . ' tune ' . cacti_escapeshellarg($data_source_path);
                foreach ($rrd_tune as $option => $value) {
                    array_push($rrdtool_argv, $option, str_replace(array("\r", "\n"), '', $value));
                    $rrdtool_cmd .= ' ' . $option . ' ' . cacti_escapeshellarg($value);
                }
                require_once __DIR__ . '/rrd_maintenance.php';
                /* A web request must not wait indefinitely behind a polling cycle. */
                $lock = rrd_maintenance_acquire(true, true, 5, $busy);
                if ($lock === false) {
                    cacti_log($busy ? 'ERROR: RRD storage is busy; retry RRD tuning after polling completes.' :
                        'ERROR: Unable to coordinate RRD tuning with maintenance.');
                    return false;
                }
                try {
                    $tuned = rrdtool_tune_apply($data_source_path, $rrdtool_argv);
                } finally {
                    rrd_maintenance_release($lock);
                }

                cacti_log('CACTI2RRD: ' . $rrdtool_cmd, false, 'WEBLOG', POLLER_VERBOSITY_DEBUG);

                return $tuned;
            } else {
                cacti_log("ERROR: RRDtool executable not found, not executable or error in path '" . read_config_option('path_rrdtool') . "'.  No output written to RRDfile.");

                return false;
            }
        }

        return false;
    }

    return true;
}

/**
 * Run an `rrdtool tune` command so that it changes all of its options or none.
 *
 * RRDtool applies each option as it reaches it, so a rejected later option left
 * the earlier ones stored (#777). The file is copied first and put back when the
 * command fails. The caller holds the exclusive RRD maintenance lease.
 *
 * The copy is kept beside the RRDfile, not in the temporary directory: a web
 * server unit with PrivateTmp discards that directory on restart, and the copy
 * is the only one left when the restore fails. The restore writes a new file
 * in the same directory and renames it over the RRDfile, so the RRDfile is
 * never left empty or half written.
 *
 * @param string             $data_source_path The RRDfile being tuned.
 * @param array<int, string> $rrdtool_argv     The complete tune command.
 *
 * @return bool True when the command succeeded.
 */
function rrdtool_tune_apply($data_source_path, array $rrdtool_argv)
{
    $backup = rrdtool_tune_backup($data_source_path);

    if ($backup === false) {
        cacti_log("ERROR: RRD tuning could not copy '$data_source_path' before tuning; no changes were made.");

        return false;
    }

    if (rrdtool_run_process($rrdtool_argv)) {
        @unlink($backup);

        return true;
    }

    $hash = hash_file('sha256', $backup);

    require_once __DIR__ . '/rrd_maintenance.php';
    $restored = rrd_maintenance_restore_atomic($backup, $data_source_path, function ($temporary) use ($backup) {
        return rrdtool_tune_copy($backup, $temporary);
    });

    clearstatcache();

    if ($restored && $hash !== false && hash_file('sha256', $data_source_path) === $hash) {
        @unlink($backup);
        cacti_log("ERROR: RRDtool tune failed for '$data_source_path'; the RRDfile was restored unchanged.");
    } else {
        cacti_log("ERROR: RRDtool tune failed for '$data_source_path' and the RRDfile could not be restored; its previous contents are in '$backup'.");
    }

    return false;
}

/**
 * Copy an RRDfile to a new file beside it before it is tuned.
 *
 * @param string $data_source_path The RRDfile about to be tuned.
 *
 * @return string|false The copy's path, or false when no complete copy was made.
 */
function rrdtool_tune_backup($data_source_path)
{
    // Not ending in .rrd, so the RRD Cleaner does not list a copy that is kept.
    $backup = dirname($data_source_path) . '/kadupul-tune-' . bin2hex(random_bytes(8)) . '.bak';

    if (!rrdtool_tune_copy($data_source_path, $backup)) {
        // A partial copy is of no use, and nothing else has this random name.
        @unlink($backup);

        return false;
    }

    return $backup;
}

/**
 * Copy one file to another, synced to disk and checked against the source.
 *
 * @param string $source      The file to copy.
 * @param string $destination The new file; an existing one is not overwritten,
 *                            unless it is empty, as rrd_maintenance_restore_atomic()
 *                            hands it over.
 *
 * @return bool True when the destination holds exactly the source's contents.
 */
function rrdtool_tune_copy($source, $destination)
{
    if (!is_file($source)) {
        return false;
    }

    $from = @fopen($source, 'rb');
    $to   = @fopen($destination, is_file($destination) && filesize($destination) === 0 ? 'r+b' : 'xb');
    $done = $from !== false && $to !== false
        && stream_copy_to_stream($from, $to) === filesize($source)
        && fflush($to)
        && (!function_exists('fsync') || fsync($to));

    if ($from !== false) {
        fclose($from);
    }

    if ($to !== false) {
        fclose($to);
    }

    clearstatcache();

    return $done && hash_file('sha256', $source) === hash_file('sha256', $destination);
}

/** Fetch a data source's values, grouped by data source item and timestamp.
 *
 * Relative bounds are interpreted against the current system time. The result
 * includes the maximum of all data source items as `nth_percentile_maximum`.
 *
 * @param int $local_data_id Data source to fetch.
 * @param int|string $start_time Absolute timestamp or relative start bound.
 * @param int|string $end_time Absolute timestamp or relative end bound.
 * @param int $resolution Requested resolution in seconds.
 * @param bool $show_unknown Whether unknown values should be returned as `U`.
 * @param string|null $rrdtool_file Optional explicit RRD path.
 * @param string $cf Consolidation function.
 * @param resource|array|false|null $rrdtool_pipe Existing local or proxy pipe.
 *
 * @return array<string, mixed> Fetched names, bounds, and timestamped values.
 */
function rrdtool_function_fetch($local_data_id, $start_time, $end_time, $resolution = 0, $show_unknown = false, $rrdtool_file = null, $cf = 'AVERAGE', $rrdtool_pipe = false)
{
    global $config;

    include_once($config['library_path'] . '/boost.php');

    /* validate local data id */
    if (empty($local_data_id) && is_null($rrdtool_file)) {
        return array();
    }

    /* initialize fetch array */
    $fetch_array = array();

    /* check if we have been passed a file instead of local data source to look up */
    if (is_null($rrdtool_file)) {
        $data_source_path = get_data_source_path($local_data_id, true);
    } else {
        $data_source_path = $rrdtool_file;
    }

    if (!rrd_check_path($data_source_path, null, 'POLLER')) {
        return array();
    }

    // Resolve numeric relative bounds once, including the parser's end bound.
    $fetch_now = rrdtool_clock_now();
    $fetch_start = is_numeric($start_time) && $start_time < 0 ? $fetch_now->getTimestamp() + $start_time : $start_time;
    $normalized_end = is_numeric($end_time) ? ($end_time < 0 ? $fetch_now->getTimestamp() + $end_time : $end_time) : null;
    $fetch_end = $normalized_end ?? $end_time;

    // Find the correct resolution
    if ($resolution == 0) {
        $resolution = rrdtool_function_get_resstep($local_data_id, $start_time, $end_time, 'res', $fetch_now);
    }

    /* update the rrdfile if performing a fetch */
    boost_fetch_cache_check($local_data_id, $rrdtool_pipe);

    /* build and run the rrdtool fetch command with all of our data */
    $cmd_line = array('fetch', $data_source_path, $cf, '-s', $fetch_start, '-e', $fetch_end);
    if ($resolution > 0) {
        array_push($cmd_line, '-r', $resolution);
    }

    $output = rrdtool_execute($cmd_line, false, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe);
    if (!is_string($output) || trim($output) === '' || str_starts_with(ltrim($output), 'ERROR:')) {
        return array();
    }
    $output = explode("\n", $output);

    $first  = true;
    $count  = 0;

    if (cacti_sizeof($output)) {
        $timestamp = 0;

        foreach ($output as $line) {
            $line      = trim($line);
            $max_array = array();

            if ($first) {
                /* get the data source names */
                $fetch_array['data_source_names'] = preg_split('/\s+/', $line);
                $first = false;
            } elseif ($line != '') {
                /* process the data sources into an array */
                $parts     = explode(':', $line);
                if ($normalized_end !== null && is_numeric($parts[0]) && $parts[0] > $normalized_end) {
                    continue;
                }
                $timestamp = $parts[0];
                $data      = explode(' ', trim($parts[1]));

                if (!isset($fetch_array['timestamp']['start_time'])) {
                    $fetch_array['timestamp']['start_time'] = $timestamp;
                }

                /* process out bad data */
                foreach ($data as $index => $number) {
                    if (strtolower($number) == 'nan' || strtolower($number) == '-nan') {
                        if ($show_unknown) {
                            $fetch_array['values'][$index][$timestamp] = 'U';
                        }
                    } elseif (is_numeric($number)) {
                        $fetch_array['values'][$index][$timestamp] = $number;
                    } elseif ($show_unknown) {
                        $fetch_array['values'][$index][$timestamp] = 'U';
                    }
                }
            }
        }

        $fetch_array['timestamp']['end_time'] = $timestamp;
    }

    return $fetch_array;
}

/** Build graph options using the render's captured time for relative options.
 *
 * @param int|string $graph_start Start bound passed to RRDtool.
 * @param int|string $graph_end End bound passed to RRDtool.
 * @param array<string, mixed> $graph Graph variables, updated during processing.
 * @param array<string, mixed> $graph_data_array Graph options and metadata.
 * @param \DateTimeImmutable|null $now Shared time snapshot; defaults to the system clock.
 *
 * @return string RRDtool graph options.
 */
function rrd_function_process_graph_options($graph_start, $graph_end, &$graph, &$graph_data_array, ?\DateTimeImmutable $now = null)
{
    require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/GraphOptionsGenerator.php';

    return (new \Kadupul\Graphing\Infrastructure\Rrd\GraphOptionsGenerator())->build($graph_start, $graph_end, $graph, $graph_data_array, $now);
}

/** Render one graph using a single clock instant for all relative time calculations.
 *
 * @param int $local_graph_id Graph identifier.
 * @param int $rra_id Round-robin archive identifier.
 * @param array<string, mixed> $graph_data_array Graph options.
 * @param resource|array|false|null $rrdtool_pipe Existing local or proxy pipe.
 * @param array<string, mixed> $xport_meta Export metadata, updated by reference.
 * @param int $user User identifier.
 * @param \Kadupul\Platform\Application\Port\Clock|null $clock Optional application clock.
 *
 * @return mixed RRDtool graph result, or false when rendering is rejected.
 */
function rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, $rrdtool_pipe = false, &$xport_meta = array(), $user = 0, ?\Kadupul\Platform\Application\Port\Clock $clock = null)
{
    $owns_proxy_pipe = false;
    if (rrdtool_uses_proxy() && ($rrdtool_pipe === false || $rrdtool_pipe === null || $rrdtool_pipe === '')) {
        // A graph render makes several proxy calls; keep them on one session
        // so the key exchange is paid once and all commands share one channel.
        $proxy_pipe = rrd_init('WEBLOG');
        if ($proxy_pipe !== false) {
            $rrdtool_pipe = $proxy_pipe;
            $owns_proxy_pipe = true;
        }
    }

    // A value RRDtool cannot receive (a NUL in device or query data), or a DEF
    // path the RRDtool proxy cannot carry, refuses the command before anything
    // is sent; the caller gets the same answer as for a missing RRD file.
    try {
        return __rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, $rrdtool_pipe, $xport_meta, $user, $clock);
    } catch (\Kadupul\Graphing\Infrastructure\Rrd\UnrepresentableArgument $e) {
        cacti_log('ERROR: Graph ' . $local_graph_id . ' was not rendered. ' . $e->getMessage());

        if (isset($graph_data_array['export_csv'])) {
            return false;
        }

        if (isset($graph_data_array['get_error']) || isset($graph_data_array['print_source'])) {
            return __('ERROR: The Graph contains a value RRDtool cannot accept.');
        }

        return rrdtool_create_error_image(__('The Graph contains a value RRDtool cannot accept.'));
    } finally {
        if ($owns_proxy_pipe) {
            rrd_close($rrdtool_pipe);
        }
    }
}

/**
 * The magic CDEF variables in the order they are replaced. 'count' names the
 * counter a variable shares with its COUNT_ or value twin, 'total' whether it
 * sums the values or counts the data sources, and 'step' whether it has a _PI
 * form.
 */
function rrdtool_cdef_magic_variables()
{
    return array(
        'ALL_DATA_SOURCES_DUPS'       => array('count' => 'all_dups',       'total' => true,  'step' => true),
        'ALL_DATA_SOURCES_NODUPS'     => array('count' => 'all_nodups',     'total' => true,  'step' => true),
        'SIMILAR_DATA_SOURCES_DUPS'   => array('count' => 'similar_dups',   'total' => true,  'step' => true),
        'SIMILAR_DATA_SOURCES_NODUPS' => array('count' => 'similar_nodups', 'total' => true,  'step' => true),
        'COUNT_ALL_DS_DUPS'           => array('count' => 'all_dups',       'total' => false, 'step' => false),
        'COUNT_ALL_DS_NODUPS'         => array('count' => 'all_nodups',     'total' => false, 'step' => false),
        'COUNT_SIMILAR_DS_DUPS'       => array('count' => 'similar_dups',   'total' => false, 'step' => false),
        'COUNT_SIMILAR_DS_NODUPS'     => array('count' => 'similar_nodups', 'total' => false, 'step' => false),
    );
}

/**
 * Add $def_name to every requested magic variable that uses counter $count,
 * converting unknowns to '0' first, then advance the counter.
 */
/** Add time-based graph data source expressions for one CDEF magic counter.
 *
 * @param array<int, string> $magic_item CDEF expressions, updated by reference.
 * @param array<string, int> $magic_count Expression counts, updated by reference.
 * @param string $count Magic variable counter name.
 * @param string $def_name Data definition name.
 * @param int $rra_seconds Archive step in seconds.
 * @param \DateTimeImmutable|null $now Shared render time snapshot.
 *
 * @return void
 */
function rrdtool_cdef_magic_append(&$magic_item, &$magic_count, $count, $def_name, $rra_seconds, ?\DateTimeImmutable $now = null)
{
    $now ??= rrdtool_clock_now();

    foreach (rrdtool_cdef_magic_variables() as $name => $variable) {
        if ($variable['count'] === $count && isset($magic_item[$name])) {
            $magic_item[$name] .= ($magic_count[$count] == 0 ? '' : ',') . 'TIME,' . ($now->getTimestamp() - $rra_seconds) . ',GT,' . ($variable['total'] ? "$def_name,$def_name,UN,0,$def_name" : "1,$def_name,UN,0,1") . ',IF,IF';
        }
    }

    $magic_count[$count]++;
}

/**
 * Replace $name with the data source step, or the poller interval for an item
 * without a data source. The step is read even when $name is absent.
 */
function rrdtool_cdef_step_replace($name, $cdef_string, $graph_item)
{
    if (isset($graph_item['local_data_id'])) {
        return str_replace($name, db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
    }

    return str_replace($name, read_config_option('poller_interval'), $cdef_string);
}

/** Internal graph implementation receiving the optional application clock.
 *
 * @param int $local_graph_id Graph identifier.
 * @param int $rra_id Round-robin archive identifier.
 * @param array<string, mixed> $graph_data_array Graph options.
 * @param resource|array|false|null $rrdtool_pipe Existing local or proxy pipe.
 * @param array<string, mixed> $xport_meta Export metadata, updated by reference.
 * @param int $user User identifier.
 * @param \Kadupul\Platform\Application\Port\Clock|null $clock Optional application clock.
 *
 * @return mixed RRDtool graph result.
 */
function __rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, $rrdtool_pipe, &$xport_meta, $user, ?\Kadupul\Platform\Application\Port\Clock $clock = null)
{
    global $config, $consolidation_functions, $graph_item_types, $encryption;

    include_once($config['library_path'] . '/cdef.php');
    include_once($config['library_path'] . '/vdef.php');
    include_once($config['library_path'] . '/graph_variables.php');
    include_once($config['library_path'] . '/boost.php');
    include_once($config['library_path'] . '/xml.php');
    include($config['include_path'] . '/global_arrays.php');

    /* prevent command injection
     * This function prepares an rrdtool graph statement to be executed by the web server.
     * We have to take care, that the attacker does not insert shell code.
     * As some rrdtool parameters accept "Kadupul variables", we have to perform the
     * variable substitution prior to vulnerability checks.
     * We will enclose all parameters in quotes and substitute quotation marks within
     * those parameters.
     */

    /* before we do anything; make sure the user has permission to view this graph,
    if not then get out */
    if ($user > 0) {
        if (!is_graph_allowed($local_graph_id, $user)) {
            return 'GRAPH ACCESS DENIED';
        }
    }

    $now = rrdtool_clock_now($clock);

    if (getenv('LANG') == '') {
        putenv('LANG=' . str_replace('-', '_', CACTI_LOCALE) . '.UTF-8');
    }

    /* check the purge the boost poller output cache, and check for a live image file if caching is enabled */
    $boost_cache_file = null;
    $graph_data       = boost_graph_cache_check($local_graph_id, $rra_id, $rrdtool_pipe, $graph_data_array, false, $boost_cache_file);
    if ($graph_data !== false) {
        return $graph_data;
    }

    /* the cache write uses the path the check above named; without one it keys the
     * request as checked, before the window defaults below */
    $boost_cache_request = $graph_data_array;

    if (empty($graph_data_array['graph_start'])) {
        $graph_data_array['graph_start'] = -86400;
    }

    if (empty($graph_data_array['graph_end'])) {
        $main_last_run = read_config_option('poller_lastrun_1', true);
        $now_time      = $now->getTimestamp();
        $default_delta = (int) read_config_option('poller_interval') * -1;

        if (!empty($main_last_run)) {
            $delta_time = $main_last_run - $now_time;

            /* DST time change detected */
            if ($delta_time > 0) {
                $delta_time = $default_delta;
            }
        } else {
            $delta_time = $default_delta;
        }

        if ($delta_time <= $graph_data_array['graph_start']) {
            $delta_time = $now_time;
        }

        $graph_data_array['graph_end'] = $delta_time;
    }

    $local_data_ids = array_rekey(
        db_fetch_assoc_prepared(
            'SELECT dtr.local_data_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			WHERE dtr.local_data_id > 0
			AND gti.local_graph_id = ?',
            array($local_graph_id)
        ),
        'local_data_id',
        'local_data_id'
    );

    $ds_step = rrdtool_function_get_resstep($local_data_ids, $graph_data_array['graph_start'], $graph_data_array['graph_end'], 'step', $now);

    /* if no rra was specified, we need to figure out which one RRDtool will choose using
     * "best-fit" resolution fit algorithm */
    if (empty($rra_id)) {
        if (empty($graph_data_array['graph_start']) || empty($graph_data_array['graph_end'])) {
            $rra['rows']     = 600;
            $rra['steps']    = 1;
            $rra['timespan'] = 86400;
        } else {
            /* get a list of RRAs related to this graph */
            $rras = get_associated_rras($local_graph_id);

            if (cacti_sizeof($rras)) {
                foreach ($rras as $unchosen_rra) {
                    /* the timespan specified in the RRA "timespan" field may not be accurate */
                    $real_timespan = ($ds_step * $unchosen_rra['steps'] * $unchosen_rra['rows']);

                    /* make sure the current start/end times fit within each RRA's timespan */
                    if ($graph_data_array['graph_end'] - $graph_data_array['graph_start'] <= $real_timespan && $now->getTimestamp() - $graph_data_array['graph_start'] <= $real_timespan) {
                        /* is this RRA better than the already chosen one? */
                        if (isset($rra) && $unchosen_rra['steps'] < $rra['steps']) {
                            $rra = $unchosen_rra;
                        } elseif (!isset($rra)) {
                            $rra = $unchosen_rra;
                        }
                    }
                }
            }

            if (!isset($rra)) {
                $rra['rows']     = 600;
                $rra['steps']    = 1;
                $rra['timespan'] = 86400;
            }
        }
    } else {
        $rra = db_fetch_row_prepared(
            'SELECT
			dspr.rows, dsp.step, dspr.steps
			FROM data_source_profiles_rra AS dspr
			INNER JOIN data_source_profiles AS dsp
			ON dspr.data_source_profile_id=dsp.id
			WHERE dspr.id = ?',
            array($rra_id)
        );

        if (isset($rra['steps'])) {
            $rra['timespan'] = $rra['rows'] * $rra['step'] * $rra['steps'];
        } else {
            $rra['timespan'] = 86400;
            $rra['steps']    = 1;
            $rra['rows']     = 600;
        }
    }

    if (!isset($graph_data_array['export_realtime']) && isset($rra['steps'])) {
        $rra_seconds = ($ds_step * $rra['steps']);
    } else {
        $rra_seconds = 5;
    }

    $graph = db_fetch_row_prepared(
        'SELECT gl.id AS local_graph_id, gl.host_id,
		gl.snmp_query_id, gl.snmp_index, gtg.title_cache, gtg.vertical_label,
		gtg.slope_mode, gtg.auto_scale, gtg.auto_scale_opts, gtg.auto_scale_log,
		gtg.scale_log_units, gtg.auto_scale_rigid, gtg.auto_padding, gtg.base_value,
		gtg.upper_limit, gtg.lower_limit, gtg.height, gtg.width, gtg.image_format_id,
		gtg.unit_value, gtg.unit_exponent_value, gtg.alt_y_grid,
		gtg.right_axis, gtg.right_axis_label, gtg.right_axis_format, gtg.no_gridfit,
		gtg.unit_length, gtg.tab_width, gtg.dynamic_labels, gtg.force_rules_legend,
		gtg.legend_position, gtg.legend_direction, gtg.right_axis_formatter,
		gtg.left_axis_formatter
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id=gtg.local_graph_id
		WHERE gtg.local_graph_id = ?',
        array($local_graph_id)
    );

    /* handle the case where the graph has been deleted */
    if (!cacti_sizeof($graph)) {
        return false;
    }

    /* lets make that sql query... */
    $graph_items = db_fetch_assoc_prepared(
        'SELECT gti.id AS graph_templates_item_id,
		gti.cdef_id, gti.vdef_id, gti.text_format, gti.value, gti.hard_return,
		gti.consolidation_function_id, gti.graph_type_id, gtgp.gprint_text,
		colors.hex, gti.alpha, gti.line_width, gti.dashes, gti.shift,
		gti.dash_offset, gti.textalign, dl.snmp_query_id, dl.snmp_index,
		dtr.id AS data_template_rrd_id, dtr.local_data_id,
		dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_name, dtr.local_data_template_rrd_id
		FROM graph_templates_item AS gti
		LEFT JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		LEFT JOIN data_local AS dl
		ON dl.id = dtr.local_data_id
		LEFT JOIN colors
		ON gti.color_id=colors.id
		LEFT JOIN graph_templates_gprint AS gtgp
		ON gti.gprint_id=gtgp.id
		WHERE gti.local_graph_id = ?
		ORDER BY gti.sequence',
        array($local_graph_id)
    );

    /* variables for use below */
    $graph_defs       = '';
    $txt_graph_items  = '';
    $pad_number       = 0;

    /* override: graph start time */
    if (!isset($graph_data_array['graph_start']) || $graph_data_array['graph_start'] == '0') {
        $graph_start = -($rra['timespan']);
    } else {
        $graph_start = $graph_data_array['graph_start'];
    }

    /* override: graph end time */
    if (!isset($graph_data_array['graph_end']) || $graph_data_array['graph_end'] == '0') {
        $graph_end = -($rra_seconds);
    } else {
        $graph_end = $graph_data_array['graph_end'];
    }

    /* +++++++++++++++++++++++ GRAPH OPTIONS +++++++++++++++++++++++ */

    if (!isset($graph_data_array['export_csv'])) {
        $graph_opts = rrd_function_process_graph_options($graph_start, $graph_end, $graph, $graph_data_array, $now);
    } else {
        /* basic export options */
        $export_start = $graph_start < 0 ? $now->getTimestamp() + $graph_start : $graph_start;
        $export_end = $graph_end < 0 ? $now->getTimestamp() + $graph_end : $graph_end;
        $export_rows = (int) ceil(abs($export_end - $export_start) / max(1, $rra_seconds)) + 10;
        $graph_start = $export_start;
        $graph_end = $export_end;
        $graph_opts =
            '--start=' . rrdtool_pipe_quote($graph_start) . RRD_NL .
            '--end=' . rrdtool_pipe_quote($graph_end) . RRD_NL .
            '--maxrows=' . max(10000, $export_rows) . RRD_NL;
    }

    /* +++++++++++++++++++++++ LEGEND: MAGIC +++++++++++++++++++++++ */

    $realtimeCachePath = read_config_option('realtime_cache_path');
    $dateTimeFormat    = read_config_option('graph_dateformat');
    $cactiLastDate     = read_config_option('date');

    if (empty($cactiLastDate)) {
        $cactiLastDate = $now->format('Y-m-d H:i:s');
    }

    $dateTime = date($dateTimeFormat, strtotime($cactiLastDate));

    /* the following fields will be searched for graph variables */
    $variable_fields = array(
        'text_format' => array(
            'process_no_legend' => false
        ),
        'value' => array(
            'process_no_legend' => true
        ),
        'cdef_cache' => array(
            'process_no_legend' => true
        ),
        'vdef_cache' => array(
            'process_no_legend' => true
        )
    );

    $i = 0;
    $j = 0;
    $nth = 0;
    $sum = 0;
    require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/GraphItemConsolidationResolver.php';
    $graph_cf_resolver = new \Kadupul\Graphing\Infrastructure\Rrd\GraphItemConsolidationResolver();
    $last_graph_cf = array();

    if (cacti_sizeof($graph_items)) {
        foreach ($graph_items as $key => $graph_item) {
            $graph_cf = $graph_cf_resolver->assignReference($graph_item, $last_graph_cf, $rra_seconds, $rrdtool_pipe);
            $graph_items[$key]['cf_reference'] = $graph_cf;

            if (!empty($graph_item['local_data_id']) && !isset($cf_ds_cache[$graph_item['data_template_rrd_id']][$graph_cf])) {
                /* use a user-specified ds path if one is entered */
                if (isset($graph_data_array['export_realtime'])) {
                    if (!isset($_SESSION['sess_realtime_hash'])) {
                        cacti_log('WARNING: Unable to locate the Realtime Hash for Realtime Graph', false, 'REALTIME');
                        return false;
                    }

                    $hash = $_SESSION['sess_realtime_hash'];

                    $data_source_path = $realtimeCachePath . '/user_' . $hash . '_' . $graph_item['local_data_id'] . '.rrd';
                } else {
                    $data_source_path = get_data_source_path($graph_item['local_data_id'], true);

                    if (!rrd_check_path($data_source_path, null, 'WEBLOG')) {
                        if (isset($graph_data_array['export_csv'])) {
                            return false;
                        }

                        if (isset($graph_data_array['get_error']) || isset($graph_data_array['print_source'])) {
                            return __('ERROR: The RRD file path of this Data Source is outside the RRA directory.');
                        }

                        return rrdtool_create_error_image(__('ERROR: The RRD file path of this Data Source is outside the RRA directory.'));
                    }
                }

                if (!rrdtool_file_exists($data_source_path, $rrdtool_pipe)) {
                    if (isset($graph_data_array['export_csv'])) {
                        return false;
                    }

                    // Both get_error (STDERR output) and print_source (HTML debug view)
                    // are text-output modes; returning PNG bytes in either would produce
                    // garbage in the browser or CLI. Return a human-readable error instead.
                    if (isset($graph_data_array['get_error']) || isset($graph_data_array['print_source'])) {
                        return __('ERROR: RRD file does not exist: %s', $data_source_path);
                    }

                    return rrdtool_create_error_image(__('The Kadupul Poller has not run yet.'));
                }

                if (!empty($data_source_path)) {
                    /* NOTE: (Update) Data source DEF names are created using the graph_item_id; then passed
                    to a function that matches the digits with letters. rrdtool likes letters instead
                    of numbers in DEF names; especially with CDEFs. CDEFs are created
                    the same way, except a 'cdef' is put on the beginning of the hash */
                    $def_step = isset($graph_data_array['export_csv']) ? ':step=' . max(1, $rra_seconds) : '';
                    $graph_defs .= 'DEF:' . generate_graph_def_name(strval($i)) . '=' . rrdtool_def_path($data_source_path) . ':' . rrdtool_pipe_quote($graph_item['data_source_name']) . ':' . $consolidation_functions[$graph_cf] . $def_step . RRD_NL;

                    $cf_ds_cache[$graph_item['data_template_rrd_id']][$graph_cf] = "$i";

                    $i++;
                }
            }

            /* cache cdef value here to support data query variables in the cdef string */
            if (empty($graph_item['cdef_id'])) {
                $graph_item['cdef_cache'] = '';
                $graph_items[$j]['cdef_cache'] = '';
            } else {
                $cdef = get_cdef($graph_item['cdef_id']);

                $graph_item['cdef_cache'] = $cdef;
                $graph_items[$j]['cdef_cache'] = $cdef;
            }

            /* cache vdef value here */
            if (empty($graph_item['vdef_id'])) {
                $graph_item['vdef_cache'] = '';
                $graph_items[$j]['vdef_cache'] = '';
            } else {
                $vdef = get_vdef($graph_item['vdef_id']);

                $graph_item['vdef_cache'] = $vdef;
                $graph_items[$j]['vdef_cache'] = $vdef;
            }

            /* +++++++++++++++++++++++ LEGEND: TEXT SUBSTITUTION (<>) +++++++++++++++++++++++ */

            /* note the current item_id for easy access */
            $graph_item_id = $graph_item['graph_templates_item_id'];

            /* loop through each field that we want to substitute values for:
            currently: text format and value */
            foreach ($variable_fields as $field_name => $field_array) {
                /* certain fields do not require values when the legend is not to be shown */
                if ($field_array['process_no_legend'] == false && isset($graph_data_array['graph_nolegend'])) {
                    continue;
                }

                $graph_variables[$field_name][$graph_item_id] = $graph_item[$field_name];

                $search  = array();
                $replace = array();

                /* date/time substitution */
                if (strstr($graph_variables[$field_name][$graph_item_id], '|date_time|')) {
                    $search[]  = '|date_time|';
                    $replace[] =  $dateTime;
                }

                /* data source title substitution */
                if (strstr($graph_variables[$field_name][$graph_item_id], '|data_source_title|')) {
                    $search[]  = '|data_source_title|';
                    $replace[] =  get_data_source_title($graph_item['local_data_id']);
                }

                /* data query variables */
                $graph_variables[$field_name][$graph_item_id] = rrd_substitute_host_query_data($graph_variables[$field_name][$graph_item_id], $graph, $graph_item);

                /* Nth percentile */
                if (preg_match_all('/\|([0-9]{1,2}):(bits|bytes):(\d):(current|total|max|total_peak|all_max_current|all_max_peak|aggregate_max|aggregate_sum|aggregate_sum_peak|aggregate_current|aggregate_current_peak|aggregate_peak|aggregate):(\d)?\|/', $graph_variables[$field_name][$graph_item_id], $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $search[]  = $match[0];
                        $value     = variable_nth_percentile($match, $graph, $graph_item, $graph_items, $graph_start, $graph_end);
                        $replace[] = $value;

                        if ($field_name == 'value') {
                            $xport_meta['NthPercentile'][$nth]['format'] = $match[0];
                            $xport_meta['NthPercentile'][$nth]['value']  = str_replace($match[0], $value, $graph_variables[$field_name][$graph_item_id]);
                            $nth++;
                        }
                    }
                }

                /* bandwidth summation */
                if (preg_match_all('/\|sum:(\d|auto):(current|total|atomic):(\d):(\d+|auto)\|/', $graph_variables[$field_name][$graph_item_id], $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $search[]  = $match[0];
                        $value     = variable_bandwidth_summation($match, $graph, $graph_item, $graph_items, $graph_start, $graph_end, $rra['steps'], $ds_step);
                        $replace[] = $value;

                        if ($field_name == 'text_format') {
                            $xport_meta['Summation'][$sum]['format'] = $match[0];
                            $xport_meta['Summation'][$sum]['value']  = str_replace($match[0], $value, $graph_variables[$field_name][$graph_item_id]);
                            $sum++;
                        }
                    }
                }

                if (cacti_count($search)) {
                    $graph_variables[$field_name][$graph_item_id] = str_replace($search, $replace, $graph_variables[$field_name][$graph_item_id]);
                }
            }

            /* if we are not displaying a legend there is no point in us even processing the auto padding,
            text format stuff. */
            if (!isset($graph_data_array['graph_nolegend'])) {
                /* set hard return variable if selected (\n) */
                if ($graph_item['hard_return'] == 'on') {
                    $hardreturn[$graph_item_id] = "\\n";
                } else {
                    $hardreturn[$graph_item_id] = '';
                }
            }

            $j++;
        }
    }

    /* +++++++++++++++++++++++ LEGEND: AUTO PADDING (<>) +++++++++++++++++++++++ */
    if (cacti_sizeof($graph_items)) {
        /* we need to add a new column 'cf_reference', so unless PHP 5 is used, this foreach
         * syntax is required
         */
        foreach ($graph_items as $key => $graph_item) {
            /* note the current item_id for easy access */
            $graph_item_id = $graph_item['graph_templates_item_id'];

            /* if we are not displaying a legend there is no point in us even processing the
             * auto padding, text format stuff.
             */
            if (!isset($graph_data_array['graph_nolegend'])) {
                /* PADDING: remember this is not perfect! its main use is for the basic graph setup of:
                 * AREA - GPRINT-CURRENT - GPRINT-AVERAGE - GPRINT-MAXIMUM \n
                 * of course it can be used in other situations, however may not work as intended.
                 * If you have any additions to this small piece of code, feel free to send them to me.
                 */
                if ($graph['auto_padding'] == 'on') {
                    /* only applies to AREA, STACK and LINEs */
                    if (preg_match('/(AREA|STACK|LINE[123])/', $graph_item_types[$graph_item['graph_type_id']])) {
                        $text_format_length = mb_strlen(trim($graph_variables['text_format'][$graph_item_id]), 'UTF-8');

                        if ($text_format_length > $pad_number) {
                            $pad_number = $text_format_length;
                        }
                    }
                }
            }
        }
    }
    /* +++++++++++++++++++++++ LEGEND: AUTO PADDING (<>) +++++++++++++++++++++++ */

    /* +++++++++++++++++++++++ GRAPH ITEMS: CDEF +++++++++++++++++++++++ */

    $i = 0;

    /* XPORT columns count from 1, as rrdxport2array() numbers them */
    $j = 1;
    $stacked_columns = array();

    /* hack for rrdtool 1.2.x support */
    $graph_item_stack_type = '';

    if (cacti_sizeof($graph_items)) {
        foreach ($graph_items as $graph_item) {
            $safe_graph_item_value = rrdtool_graph_item_numeric_value($graph_item['value']);
            // ToDO: The code blcok appears to not be required as at the end of the block
            // we simply discard the $cf_id for the computed 'cf_reference' that was
            // computed previously.

            // Relative to the ToDo.  I believe that this was a hack put in where a user created a
            // Data Template that did not include the CF required to generate the graph.  The
            // cf_reference picks the CF of the previously visible graph item and uses it as the CF.  So,
            // instead of breaking these graphs, we use the cf_reference to ensure that RRDtool
            // get's a legit DEF that includes the CF.  In many cases, the Data Template, or in Kadupul 1.2,
            // the Data Source Profile misses the LAST consolidatin function.  So, we have to use
            // either Average or Max depending on what showed up.  So, this code block can be discarded.
            // We will do this in the near future when we have more testers available.
            //
            // There are obvious logic flaws when I review ho the 'cf_reference' is calculated above.

            /* hack around RRDtool behavior in first RRA */
            $graph_cf = generate_graph_best_cf($graph_item['local_data_id'], $graph_item['consolidation_function_id'], $rra_seconds, $rrdtool_pipe);

            /* first we need to check if there is a DEF for the current data source/cf combination. if so,
            we will use that */
            if (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][$graph_cf])) {
                $cf_id = $graph_item['consolidation_function_id'];
            } else {
                /* if there is not a DEF defined for the current data source/cf combination, then we will have to
                improvise. choose the first available cf in the following order: AVERAGE, MAX, MIN, LAST */
                if (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][1])) {
                    $cf_id = 1; /* CF: AVERAGE */
                } elseif (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][3])) {
                    $cf_id = 3; /* CF: MAX */
                } elseif (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][2])) {
                    $cf_id = 2; /* CF: MIN */
                } elseif (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][4])) {
                    $cf_id = 4; /* CF: LAST */
                } else {
                    $cf_id = 1; /* CF: AVERAGE */
                }
            }

            /* Compensate for RRDfiles that are missing CF's required for the Graph Template */
            $cf_id = $graph_item['cf_reference'];

            /* +++++++++++++++++++++++ GRAPH ITEMS: CDEF START +++++++++++++++++++++++ */

            /* make cdef string here; a note about CDEFs in cacti. A CDEF is neither unique to a
            data source of global cdef, but is unique when those two variables combine. */
            $cdef_graph_defs = '';

            if ((!empty($graph_item['cdef_id'])) && (!isset($cdef_cache[$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id]))) {
                $cdef_string 	= $graph_variables['cdef_cache'][$graph_item['graph_templates_item_id']];
                $magic_item   = array();
                $magic_count  = array('all_dups' => 0, 'all_nodups' => 0, 'similar_dups' => 0, 'similar_nodups' => 0);
                $already_seen = array();
                $sources_seen = array();

                /* if any of those magic variables are requested ... */
                if (preg_match('/(ALL_DATA_SOURCES_(NO)?DUPS|SIMILAR_DATA_SOURCES_(NO)?DUPS)/', $cdef_string) ||
                    preg_match('/(COUNT_ALL_DS_(NO)?DUPS|COUNT_SIMILAR_DS_(NO)?DUPS)/', $cdef_string)) {

                    /* now walk through each case to initialize array*/
                    foreach (array_keys(rrdtool_cdef_magic_variables()) as $name) {
                        if (str_contains($cdef_string, $name)) {
                            $magic_item[$name] = '';
                        }
                    }

                    /* loop over all graph items */
                    foreach ($graph_items as $gi_check) {
                        /* only work on graph items, omit GRPINTs, COMMENTs and stuff */
                        if ((preg_match('/(AREA|STACK|LINE[123])/', $graph_item_types[$gi_check['graph_type_id']])) && (!empty($gi_check['data_template_rrd_id']))) {
                            /* if the user screws up CF settings, PHP will generate warnings if left unchecked */

                            /* matching consolidation function? */
                            if (isset($cf_ds_cache[$gi_check['data_template_rrd_id']][$cf_id])) {
                                $def_name = generate_graph_def_name(strval($cf_ds_cache[$gi_check['data_template_rrd_id']][$cf_id]));

                                rrdtool_cdef_magic_append($magic_item, $magic_count, 'all_dups', $def_name, $rra_seconds, $now);

                                /* check if this item also qualifies for NODUPS  */
                                if (!isset($already_seen[$def_name])) {
                                    rrdtool_cdef_magic_append($magic_item, $magic_count, 'all_nodups', $def_name, $rra_seconds, $now);
                                    $already_seen[$def_name] = true;
                                }

                                /* check for SIMILAR data sources */
                                if ($graph_item['data_source_name'] == $gi_check['data_source_name']) {
                                    rrdtool_cdef_magic_append($magic_item, $magic_count, 'similar_dups', $def_name, $rra_seconds, $now);

                                    /* check if this item also qualifies for NODUPS  */
                                    if (!isset($sources_seen[$gi_check['data_template_rrd_id']])) {
                                        rrdtool_cdef_magic_append($magic_item, $magic_count, 'similar_nodups', $def_name, $rra_seconds, $now);
                                        $sources_seen[$gi_check['data_template_rrd_id']] = true;
                                    }
                                } # SIMILAR data sources
                            } # matching consolidation function?
                        } # only work on graph items, omit GRPINTs, COMMENTs and stuff
                    } #  loop over all graph items

                    /* if there is only one item to total, don't even bother with the summation.
                     * Otherwise cdef=a,b,c,+,+ is fine. */
                    foreach (rrdtool_cdef_magic_variables() as $name => $variable) {
                        if ($magic_count[$variable['count']] > 1 && isset($magic_item[$name])) {
                            $magic_item[$name] .= str_repeat(',+', ($magic_count[$variable['count']] - 2)) . ',+';
                        }
                    }
                }

                /* allow automatic rate calculations on raw gauge data */
                $cdef_string = rrdtool_cdef_step_replace('CURRENT_DATA_SOURCE_PI', $cdef_string, $graph_item);

                $cdef_string = str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval((isset($cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id]) ? $cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id] : '0'))), $cdef_string);

                /* each _PI form is replaced before the variable it extends */
                foreach (rrdtool_cdef_magic_variables() as $name => $variable) {
                    if ($variable['step']) {
                        $cdef_string = rrdtool_cdef_step_replace($name . '_PI', $cdef_string, $graph_item);
                    }

                    if (isset($magic_item[$name])) {
                        $cdef_string = str_replace($name, $magic_item[$name], $cdef_string);
                    }
                }

                /* data source item variables */
                $cdef_string = str_replace('CURRENT_DS_MINIMUM_VALUE', (empty($graph_item['rrd_minimum']) ? '0' : $graph_item['rrd_minimum']), $cdef_string);
                $cdef_string = str_replace('CURRENT_DS_MAXIMUM_VALUE', (empty($graph_item['rrd_maximum']) ? '0' : $graph_item['rrd_maximum']), $cdef_string);
                $cdef_string = str_replace('CURRENT_GRAPH_MINIMUM_VALUE', (empty($graph['lower_limit']) ? '0' : $graph['lower_limit']), $cdef_string);
                $cdef_string = str_replace('CURRENT_GRAPH_MAXIMUM_VALUE', (empty($graph['upper_limit']) ? '0' : $graph['upper_limit']), $cdef_string);

                if ((str_contains($cdef_string, '|query_ifHighSpeed|')) ||
                    (str_contains($cdef_string, '|query_ifSpeed|'))) {
                    $local_data = db_fetch_row_prepared(
                        'SELECT *
						FROM data_local
						WHERE id = ?',
                        array($graph_item['local_data_id'])
                    );

                    $speed = rrdtool_function_interface_speed($local_data);

                    $cdef_string = str_replace(array('|query_ifHighSpeed|','|query_ifSpeed|'), array($speed, $speed), $cdef_string);
                }

                /* replace query variables in cdefs */
                $cdef_string = rrd_substitute_host_query_data($cdef_string, $graph, $graph_item);

                /* aggregate graphs can produce an empty RPN expression for GPRINT items
                   whose consolidation function does not match the data source; skip them
                   rather than emitting a bare "CDEF:cdefX=" which rrdtool rejects. */
                if ($cdef_string === '') {
                    cacti_log('Empty CDEF string for graph ' . $graph['local_graph_id'] . '; skipping.', true, 'RRD', POLLER_VERBOSITY_DEBUG);

                    continue;
                }

                /* make the initial 'virtual' cdef name: 'cdef' + [a,b,c,d...] */
                $cdef_graph_defs .= 'CDEF:cdef' . generate_graph_def_name(strval($i)) . '=';
                /* prohibit command injection and provide platform specific quoting */
                $cdef_graph_defs .= rrdtool_pipe_quote(sanitize_cdef($cdef_string));
                $cdef_graph_defs .= " \\\n";

                /* the CDEF cache is so we do not create duplicate CDEF's on a graph */
                $cdef_cache[$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id] = $i;
            }

            /* add the cdef string to the end of the def string */
            $graph_defs .= $cdef_graph_defs;

            /* +++++++++++++++++++++++ GRAPH ITEMS: CDEFs END   +++++++++++++++++++++++ */

            /* +++++++++++++++++++++++ GRAPH ITEMS: VDEFs START +++++++++++++++++++++++ */

            /* make vdef string here, copied from cdef stuff */
            $vdef_graph_defs = '';

            if ((!empty($graph_item['vdef_id'])) && (!isset($vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id]))) {
                $vdef_string = $graph_variables['vdef_cache'][$graph_item['graph_templates_item_id']];
                /* do we refer to a CDEF within this VDEF? */
                if ($graph_item['cdef_id'] != '0') {
                    /* 'calculated' VDEF: use (cached) CDEF as base, only way to get calculations into VDEFs */
                    $vdef_string = 'cdef' . str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval(isset($cdef_cache[$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id]) ? $cdef_cache[$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id] : '0')), $vdef_string);
                } else {
                    /* 'pure' VDEF: use DEF as base */
                    $vdef_string = str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval(isset($cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id]) ? $cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id] : '0')), $vdef_string);
                }

                # TODO: It would be possible to refer to a CDEF, but that's all. So ALL_DATA_SOURCES_NODUPS and stuff can't be used directly!
                # $vdef_string = str_replace('ALL_DATA_SOURCES_NODUPS', $magic_item['ALL_DATA_SOURCES_NODUPS'], $vdef_string);
                # $vdef_string = str_replace('ALL_DATA_SOURCES_DUPS', $magic_item['ALL_DATA_SOURCES_DUPS'], $vdef_string);
                # $vdef_string = str_replace('SIMILAR_DATA_SOURCES_NODUPS', $magic_item['SIMILAR_DATA_SOURCES_NODUPS'], $vdef_string);
                # $vdef_string = str_replace('SIMILAR_DATA_SOURCES_DUPS', $magic_item['SIMILAR_DATA_SOURCES_DUPS'], $vdef_string);

                /* make the initial 'virtual' vdef name */
                $vdef_graph_defs .= 'VDEF:vdef' . generate_graph_def_name(strval($i)) . '=';
                $vdef_graph_defs .= rrdtool_pipe_quote(sanitize_cdef($vdef_string));
                $vdef_graph_defs .= " \\\n";

                /* the VDEF cache is so we do not create duplicate VDEFs on a graph,
                * but take info account, that same VDEF may use different CDEFs
                * so index over VDEF_ID, CDEF_ID per DATA_TEMPLATE_RRD_ID, lvm */
                $vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id] = $i;
            }

            /* add the cdef string to the end of the def string */
            $graph_defs .= $vdef_graph_defs;

            /* +++++++++++++++++++++++ GRAPH ITEMS: VDEFs END +++++++++++++++++++++++ */

            /* note the current item_id for easy access */
            $graph_item_id = $graph_item['graph_templates_item_id'];

            /* we put this in a variable so it can be manipulated before mainly used
            if we want to skip it, like below */
            $current_graph_item_type = $graph_item_types[$graph_item['graph_type_id']];

            /* IF this graph item has a data source... get a DEF name for it, or the cdef if that applies
            to this graph item */
            if ($graph_item['cdef_id'] == '0') {
                if (isset($cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id])) {
                    $data_source_name = generate_graph_def_name(strval($cf_ds_cache[$graph_item['data_template_rrd_id']][$cf_id]));
                } else {
                    $data_source_name = '';
                }
            } else {
                $data_source_name = 'cdef' . generate_graph_def_name(strval($cdef_cache[$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id]));
            }

            /* IF this graph item has a data source... get a DEF name for it, or the vdef if that applies
            to this graph item */
            if ($graph_item['vdef_id'] == '0') {
                /* do not overwrite $data_source_name that stems from cdef above */
            } else {
                $data_source_name = 'vdef' . generate_graph_def_name(strval($vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$graph_item['data_template_rrd_id']][$cf_id]));
            }

            /* to make things easier... if there is no text format set; set blank text */
            if (!isset($graph_variables['text_format'][$graph_item_id])) {
                $graph_variables['text_format'][$graph_item_id] = '';
            }

            if (!isset($hardreturn[$graph_item_id])) {
                $hardreturn[$graph_item_id] = '';
            }

            /* +++++++++++++++++++++++ GRAPH ITEMS +++++++++++++++++++++++ */

            /* most of the calculations have been done above. now we have for print everything out
            in an RRDtool-friendly fashion */

            $need_rrd_nl = true;

            /* initialize color support */
            $graph_item_color_code = '';
            $graph_item_alpha = preg_match('/^[a-fA-F0-9]{2}$/D', (string) $graph_item['alpha']) === 1 ? rrdtool_pipe_quote($graph_item['alpha']) : '';
            if (!empty($graph_item['hex'])) {
                $graph_item_color_code = '#' . $graph_item['hex'];
                $graph_item_color_code .= $graph_item_alpha;
            }

            /* initialize dash support */
            $dash = '';
            $graph_item_dashes = !empty($graph_item['dashes']) && preg_match('/^[0-9]+(?:\.[0-9]+)?(?:,[0-9]+(?:\.[0-9]+)?)*\z/', (string) $graph_item['dashes']) === 1 ? rrdtool_pipe_quote($graph_item['dashes']) : '';
            $graph_item_dash_offset = !empty($graph_item['dash_offset']) && preg_match('/^[0-9]+(?:\.[0-9]+)?\z/', (string) $graph_item['dash_offset']) === 1 ? rrdtool_pipe_quote($graph_item['dash_offset']) : '';
            if ($graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE1 ||
                $graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE2 ||
                $graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE3 ||
                $graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINESTACK ||
                $graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_HRULE ||
                $graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_VRULE) {
                if ($graph_item_dashes !== '') {
                    $dash .= ':dashes=' . $graph_item_dashes;
                }

                if ($graph_item_dash_offset !== '') {
                    $dash .= ':dash-offset=' . $graph_item_dash_offset;
                }
            }

            if (!isset($graph_data_array['export_csv'])) {
                switch ($graph_item['graph_type_id']) {
                    case GRAPH_ITEM_TYPE_COMMENT:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            $comments = array();

                            $comment_arg = rrd_substitute_host_query_data($graph_variables['text_format'][$graph_item_id], $graph, $graph_item);

                            // Check for a wrapping comment
                            $max = read_config_option('max_title_length') - 20;
                            if (strlen($comment_arg) > $max) {
                                $comments = explode("\n", wordwrap($comment_arg, $max));
                            } else {
                                $comments[] = $comment_arg;
                            }

                            foreach ($comments as $comment) {
                                # next, compute the argument of the COMMENT statement and perform injection counter measures
                                if (trim($comment) == '') { # an empty COMMENT must be treated with care
                                    $comment = rrdtool_pipe_quote(' ' . $hardreturn[$graph_item_id]);
                                } else {
                                    $comment = rrdtool_pipe_quote(rrdtool_escape_string(html_escape($comment)) . $hardreturn[$graph_item_id]);
                                }

                                # create rrdtool specific command line
                                $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $comment . ' ';
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_TEXTALIGN:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            /* imported templates store the value unchecked; pass only RRDtool's alignments */
                            if (in_array($graph_item['textalign'], array('left', 'right', 'justified', 'center'), true)) {
                                $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $graph_item['textalign'];
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_GPRINT:
                        $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]), false);

                        if ($graph_item['vdef_id'] == '0') {
                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . ':' . $consolidation_functions[$graph_item['consolidation_function_id']] . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                        } else {
                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                        }

                        break;
                    case GRAPH_ITEM_TYPE_GPRINT_AVERAGE:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]));

                            if ($graph_item['vdef_id'] == '0') {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':AVERAGE:' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            } else {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_GPRINT_LAST:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]));

                            if ($graph_item['vdef_id'] == '0') {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':LAST:' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            } else {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_GPRINT_MAX:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]));

                            if ($graph_item['vdef_id'] == '0') {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':MAX:' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            } else {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_GPRINT_MIN:
                        if (!isset($graph_data_array['graph_nolegend'])) {
                            $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]));

                            if ($graph_item['vdef_id'] == '0') {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':MIN:' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            } else {
                                $txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . rrdtool_pipe_quote($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
                            }
                        }

                        break;
                    case GRAPH_ITEM_TYPE_AREA:
                        $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

                        if (read_config_option('enable_rrdtool_gradient_support') == 'on') {
                            /* End color is a 40% (0.4) darkened (negative number) version of the original color */
                            $end_color        = colourBrightness('#' . $graph_item['hex'], -0.4);
                            $txt_graph_items .= gradient($data_source_name, $graph_item_color_code, $end_color . $graph_item_alpha, $text_format, 20, false, $graph_item_alpha);
                        } else {
                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . ':' . rrdtool_pipe_quote($text_format . $hardreturn[$graph_item_id]) . ' ';
                        }

                        if ($graph_item['shift'] == CHECKED && $safe_graph_item_value !== null && abs((float) $safe_graph_item_value) > 0) {
                            /* create a SHIFT statement */
                            $txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . rrdtool_pipe_quote($safe_graph_item_value);
                        }

                        break;
                    case GRAPH_ITEM_TYPE_STACK:
                        $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

                        $txt_graph_items .= 'AREA:' . $data_source_name . $graph_item_color_code . ':' . rrdtool_pipe_quote($text_format . $hardreturn[$graph_item_id]) . ':STACK';

                        if ($graph_item['shift'] == CHECKED && $safe_graph_item_value !== null && abs((float) $safe_graph_item_value) > 0) {      # create a SHIFT statement
                            $txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . rrdtool_pipe_quote($safe_graph_item_value);
                        }

                        break;
                    case GRAPH_ITEM_TYPE_LINE1:
                    case GRAPH_ITEM_TYPE_LINE2:
                    case GRAPH_ITEM_TYPE_LINE3:
                        $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

                        $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . ':' . rrdtool_pipe_quote($text_format . $hardreturn[$graph_item_id]) . $dash;

                        if ($graph_item['shift'] == CHECKED && $safe_graph_item_value !== null && abs((float) $safe_graph_item_value) > 0) {      # create a SHIFT statement
                            $txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . rrdtool_pipe_quote($safe_graph_item_value);
                        }

                        break;
                    case GRAPH_ITEM_TYPE_LINESTACK:
                        $text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

                        $txt_graph_items .= 'LINE' . $graph_item['line_width'] . ':' . $data_source_name . $graph_item_color_code . ':' . rrdtool_pipe_quote($text_format . $hardreturn[$graph_item_id]) . ':STACK' . $dash;

                        if ($graph_item['shift'] == CHECKED && $safe_graph_item_value !== null && abs((float) $safe_graph_item_value) > 0) {      # create a SHIFT statement
                            $txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . rrdtool_pipe_quote($safe_graph_item_value);
                        }

                        break;
                    case GRAPH_ITEM_TYPE_TIC:
                        if ($safe_graph_item_value !== null) {
                            $_fraction = ':' . rrdtool_pipe_quote($safe_graph_item_value);
                            $_legend   = ':' . rrdtool_pipe_quote(rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id])) . $hardreturn[$graph_item_id]);
                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . $_fraction . $_legend;
                        }

                        break;
                    case GRAPH_ITEM_TYPE_HRULE:
                        /* perform variable substitution; if this does not return a number, rrdtool will FAIL! */
                        $substitute = strip_alpha(rrd_substitute_host_query_data($graph_variables['value'][$graph_item_id], $graph, $graph_item));

                        $text_format = rrdtool_escape_string(html_escape(rrd_substitute_host_query_data($graph_variables['text_format'][$graph_item_id], $graph, $graph_item)));

                        /* don't break rrdtool if the strip_alpha() returns false */
                        if ($substitute !== false) {
                            $graph_variables['value'][$graph_item_id] = $substitute;
                        } else {
                            $graph_variables['value'][$graph_item_id] = '0';
                        }

                        $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $graph_variables['value'][$graph_item_id] . $graph_item_color_code . ':' . rrdtool_pipe_quote($text_format . $hardreturn[$graph_item_id]) . '' . $dash;

                        break;
                    case GRAPH_ITEM_TYPE_VRULE:
                        if (substr_count($graph_item['value'], ':')) {
                            $value_array = explode(':', $graph_item['value']);

                            if ($value_array[0] < 0) {
                                $value = $now->getTimestamp() - (-3600 * $value_array[0]) - 60 * $value_array[1];
                            } else {
                                $value = $now->setTime((int) $value_array[0], (int) $value_array[1])->getTimestamp();
                            }

                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $value . $graph_item_color_code . ':' . rrdtool_pipe_quote(rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id])) . $hardreturn[$graph_item_id]) . $dash;
                        } elseif (($value = rrdtool_graph_item_numeric_value(trim((string) $graph_item['value']))) !== null && $value !== '') {
                            $txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $value . $graph_item_color_code . ':' . rrdtool_pipe_quote(rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id])) . $hardreturn[$graph_item_id]) . $dash;
                        }

                        break;
                    default:
                        $need_rrd_nl = false;
                }
            } else {
                if ($graph_item['vdef_id'] == '0' && preg_match('/^(AREA|AREA:STACK|LINE[123]|STACK)$/', $graph_item_types[$graph_item['graph_type_id']])) {
                    /* give all export items a name */
                    if (trim($graph_variables['text_format'][$graph_item_id]) == '') {
                        $legend_name = 'col' . $j . '-' . $data_source_name;
                    } else {
                        $legend_name = $graph_variables['text_format'][$graph_item_id];
                    }
                    $stacked_columns['col' . $j] = ($graph_item_types[$graph_item['graph_type_id']] == 'AREA:STACK') ? 1 : 0;
                    $j++;

                    $txt_graph_items .= 'XPORT:' . rrdtool_pipe_quote($data_source_name) . ':' . str_replace(':', '', rrdtool_pipe_quote($legend_name)) ;
                } else {
                    $need_rrd_nl = false;
                }
            }

            $i++;

            if (($i < cacti_sizeof($graph_items)) && ($need_rrd_nl)) {
                $txt_graph_items .= RRD_NL;
            }
        }
    }

    if (!isset($graph_data_array['export_csv']) || $graph_data_array['export_csv'] != true) {
        $graph_array = api_plugin_hook_function('rrd_graph_graph_options', array('graph_opts' => $graph_opts, 'graph_defs' => $graph_defs, 'txt_graph_items' => $txt_graph_items, 'graph_id' => $local_graph_id, 'start' => $graph_start, 'end' => $graph_end));

        $graph_array = add_business_hours($graph_array, $now);

        if (!empty($graph_array)) {
            $graph_defs = $graph_array['graph_defs'];
            $txt_graph_items = $graph_array['txt_graph_items'];
            $graph_opts = $graph_array['graph_opts'];
        }

        /* either print out the source or pass the source onto rrdtool to get us a nice PNG */
        if (isset($graph_data_array['print_source'])) {
            $source_command_line = read_config_option('path_rrdtool') . ' graph ' . $graph_opts . $graph_defs . $txt_graph_items;
            $source_command_line_lengths = strlen(str_replace("\\\n", ' ', $source_command_line));
            print '<pre>' . wordwrap(html_escape($source_command_line), 160, PHP_EOL, true) . '</pre>';
            print '<span class="textInfo">' . 'RRDtool Command lengths = ' . $source_command_line_lengths . ' characters.</span><br>';
            if ($config['cacti_server_os'] == 'win32' && $source_command_line_lengths > 8191) {
                print '<pre>' . 'Warning: The Kadupul OS is Windows system, RRDtool Command lengths should not exceed 8191 characters.' . '</pre>';
            }
        } else {
            if (isset($graph_data_array['graphv'])) {
                $graph = 'graphv';
            } else {
                $graph = 'graph';
            }

            if (isset($graph_data_array['get_error'])) {
                return rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, RRDTOOL_OUTPUT_STDERR, $rrdtool_pipe);
            } elseif (isset($graph_data_array['export'])) {
                if (rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, RRDTOOL_OUTPUT_NULL, $rrdtool_pipe) === false) {
                    return false;
                }

                return 0;
            } elseif (isset($graph_data_array['export_realtime'])) {
                $output_flag = RRDTOOL_OUTPUT_GRAPH_DATA;
                $output = rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe);
                if (!is_string($output) || $output === '') {
                    return false;
                }

                try {
                    rrdtool_filesystem()->dumpFile($graph_data_array['export_realtime'], (string) $output);
                    rrdtool_filesystem()->chmod($graph_data_array['export_realtime'], 0600);
                } catch (\Symfony\Component\Filesystem\Exception\IOExceptionInterface $exception) {
                    // Preserve the legacy return contract when realtime export storage fails.
                }

                return $output;
            } else {
                $graph_data_array = boost_prep_graph_array($graph_data_array);

                if (!isset($graph_data_array['output_flag'])) {
                    $output_flag = RRDTOOL_OUTPUT_GRAPH_DATA;
                } else {
                    $output_flag = $graph_data_array['output_flag'];
                }

                $output = rrdtool_execute("$graph $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe);

                boost_graph_set_file($output, $local_graph_id, $rra_id, $boost_cache_request, $boost_cache_file);

                return $output;
            }
        }
    } else {
        $output_flag = RRDTOOL_OUTPUT_STDOUT;

        $xport_array = rrdxport2array(rrdtool_execute("xport $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe));

        if (is_array($xport_array)) {
            $xport_array = rrdtool_trim_xport_window($xport_array, $export_start, $export_end);
        }

        /* add host and graph information */
        $xport_array['meta']['stacked_columns'] = $stacked_columns;
        $xport_array['meta']['title_cache']    = $graph['title_cache'];
        $xport_array['meta']['vertical_label'] = $graph['vertical_label'];
        $xport_array['meta']['local_graph_id'] = $local_graph_id;
        $xport_array['meta']['host_id']        = $graph['host_id'];

        return $xport_array;
    }
}

/**
 * Return a graph-item value only when it is a single numeric RRDtool token.
 * Empty values are retained for TICK's optional fraction field.
 *
 * @param mixed $value Stored graph-item value.
 *
 * @return string|null Safe numeric value, empty optional value, or null when invalid.
 */
function rrdtool_graph_item_numeric_value($value)
{
    $value = (string) $value;

    if ($value === '') {
        return '';
    }

    return preg_match('/^[+-]?(?:[0-9]+(?:\\.[0-9]*)?|[0-9]*\\.[0-9]+)(?:[eE][+-]?[0-9]+)?\\z/', $value) ? $value : null;
}

/**
 * Quote one argument for a command sent to `rrdtool -` or the RRDtool proxy.
 * CR and LF are removed first, as cacti_escapeshellarg() did.
 */
function rrdtool_pipe_quote($argument)
{
    return rrdtool_pipe_encoder()->quote(str_replace(array("\r", "\n"), '', (string) $argument));
}

/**
 * Run one RRDtool command to completion without a shell, discarding its
 * output. Its stderr is passed on to ours, where the shell pipe left it.
 *
 * @return bool True when the command started and exited with status 0.
 */
function rrdtool_run_process(array $argv)
{
    // As rrdtool_pipe_encoder(): this file can be loaded without the autoloader.
    require_once __DIR__ . '/../src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php';
    \Kadupul\Platform\Infrastructure\Legacy\LegacyComponentAutoloader::register(dirname(__DIR__));

    // getenv() and no timeout, as the shell pipe had: the child sees what putenv() set.
    $process = new \Symfony\Component\Process\Process($argv, null, getenv(), null, null);
    try {
        $process->run(function ($type, $buffer) {
            if ($type === \Symfony\Component\Process\Process::ERR) {
                file_put_contents('php://stderr', $buffer);
            }
        });
    } catch (\Symfony\Component\Process\Exception\RuntimeException $e) {
        // Failing to start the shell pipe was silent as well.
    }

    // A process that did not start has no exit code, so it is not successful.
    return $process->isSuccessful();
}

function rrdtool_pipe_encoder()
{
    // This file can be loaded without include/global.php, and so without the
    // Composer autoloader, as the RRD maintenance tests do.
    if (!class_exists(\Kadupul\Graphing\Infrastructure\Rrd\PipeEncoder::class)) {
        require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/UnrepresentableArgument.php';
        require_once __DIR__ . '/../src/Graphing/Infrastructure/Rrd/PipeEncoder.php';
    }

    return new \Kadupul\Graphing\Infrastructure\Rrd\PipeEncoder();
}

/**
 * Substitute host and query values into a graph option before quoting it, so
 * a quote in a substituted value stays inside the argument.
 */
function rrdtool_pipe_quote_substituted($text, $graph)
{
    return rrdtool_pipe_quote(rrd_substitute_host_query_data($text, $graph, array()));
}

/**
 * Title and vertical label text reaches RRDtool HTML-escaped, with host and
 * query values substituted unescaped. Substituting before quoting keeps a
 * quote in those values inside the argument. The placeholder keeps the later
 * substitution pass over the whole command from reading the values a second
 * time.
 */
function rrd_substituted_text_placeholder(&$quoted_text, $option, $text, $graph)
{
    $placeholder = "\0" . $option . "\0";
    $quoted_text[$placeholder] = rrdtool_pipe_quote(rrd_substitute_host_query_data(html_escape($text), $graph, array()));

    return $placeholder;
}

function rrdtool_escape_string($text, $ignore_percent = true)
{
    /* RRDtool reads a backslash before ':' as an escaped colon, so a trailing
     * backslash would swallow the separator the caller appends next. */
    $text = rtrim((string) $text, '\\');

    if ($ignore_percent) {
        return str_replace(array('"', ':'), array('\"', '\:'), $text);
    } else {
        return str_replace(array('"', ':', '%'), array('\"', '\:', '%%'), $text);
    }
}

/** Export graph data with the same clock snapshot behavior as graph rendering.
 *
 * @param int $local_graph_id Graph identifier.
 * @param int $rra_id Round-robin archive identifier.
 * @param array<string, mixed> $xport_data_array Export options.
 * @param array<string, mixed> $xport_meta Export metadata, updated by reference.
 * @param int $user User identifier.
 * @param \Kadupul\Platform\Application\Port\Clock|null $clock Optional application clock.
 *
 * @return mixed RRDtool export result.
 */
function rrdtool_function_xport($local_graph_id, $rra_id, $xport_data_array, &$xport_meta, $user = 0, ?\Kadupul\Platform\Application\Port\Clock $clock = null)
{
    return rrdtool_function_graph($local_graph_id, $rra_id, $xport_data_array, null, $xport_meta, $user, $clock);
}

/** Format the graph's date legend against the render's captured time.
 *
 * @param array<string, mixed> $graph_data_array Graph options and date metadata.
 * @param \DateTimeImmutable|null $now Shared time snapshot.
 *
 * @return string RRDtool legend definition.
 */
function rrdtool_function_format_graph_date(&$graph_data_array, ?\DateTimeImmutable $now = null)
{
    $now ??= rrdtool_clock_now();
    global $datechar;

    $graph_legend = '';
    /* setup date format */
    $date_fmt = read_user_setting('default_date_format', read_config_option('default_date_format'));
    $dateCharSetting = read_user_setting('default_datechar', read_config_option('default_datechar'));
    $datecharacter = $datechar[$dateCharSetting ?? GDC_SLASH] ?? '/';

    // Preserve loose comparisons because date format settings can be numeric strings.
    $graph_date = match (true) {
        $date_fmt == GD_MO_D_Y => 'm' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s',
        $date_fmt == GD_MN_D_Y => 'M' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s',
        $date_fmt == GD_D_MO_Y => 'd' . $datecharacter . 'm' . $datecharacter . 'Y H:i:s',
        $date_fmt == GD_D_MN_Y => 'd' . $datecharacter . 'M' . $datecharacter . 'Y H:i:s',
        $date_fmt == GD_Y_MO_D => 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s',
        $date_fmt == GD_Y_MN_D => 'Y' . $datecharacter . 'M' . $datecharacter . 'd H:i:s',
        default => 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s',
    };

    /* display the timespan for zoomed graphs */
    if ((isset($graph_data_array['graph_start'])) && (isset($graph_data_array['graph_end']))) {
        if (($graph_data_array['graph_start'] < 0) && ($graph_data_array['graph_end'] < 0)) {
            $graph_legend = "COMMENT:\"From " . str_replace(':', '\:', date($graph_date, $now->getTimestamp() + $graph_data_array['graph_start'])) . ' To ' . str_replace(':', '\:', date($graph_date, $now->getTimestamp() + $graph_data_array['graph_end'])) . "\\c\"" . RRD_NL . "COMMENT:\"  \\n\"" . RRD_NL;
        } elseif (($graph_data_array['graph_start'] >= 0) && ($graph_data_array['graph_end'] >= 0)) {
            $graph_legend = "COMMENT:\"From " . str_replace(':', '\:', date($graph_date, $graph_data_array['graph_start'])) . ' To ' . str_replace(':', '\:', date($graph_date, $graph_data_array['graph_end'])) . "\\c\"" . RRD_NL . "COMMENT:\"  \\n\"" . RRD_NL;
        }
    }

    return $graph_legend;
}

function rrdtool_function_theme_font_options(&$graph_data_array)
{
    global $config;

    /* implement theme colors */
    $graph_opts = '';
    $themefonts = array();
    $themecolors = 'rrdcolors';
    $themeborder = 'rrdborder';


    if (isset($graph_data_array['graph_theme'])) {
        $theme = cacti_validate_theme($graph_data_array['graph_theme']);
    } else {
        $theme = get_selected_theme();
    }

    $rrdtheme = $config['base_path'] . '/include/themes/' . $theme . '/rrdtheme.php';

    if (file_exists($rrdtheme) && is_readable($rrdtheme)) {
        $rrdversion = get_rrdtool_version();
        include($rrdtheme);

        if (isset($_COOKIE['CactiColorMode']) && in_array($_COOKIE['CactiColorMode'], array('dark', 'light', 'dark-dimmed'))) {
            $themecolors = 'rrdcolors_' . $_COOKIE['CactiColorMode'];
            $themeborder = 'rrdborder_' . $_COOKIE['CactiColorMode'];
            if (!isset($$themecolors) || !is_array($$themecolors)) {
                $themecolors = 'rrdcolors';
                $themeborder = 'rrdborder';
            }
        }

        if (isset($$themecolors) && is_array($$themecolors)) {
            foreach ($$themecolors as $colortag => $color) {
                $graph_opts .= '--color ' . strtoupper($colortag) . '#' . strtoupper($color) . RRD_NL;
            }
        }

        if (isset($$themeborder) && cacti_version_compare($rrdversion, '1.4', '>=')) {
            $graph_opts .= "--border " . $$themeborder . RRD_NL;
        }

        if (isset($rrdfonts)) {
            $themefonts = $rrdfonts;
        }
    }

    $elements = array('title', 'axis', 'legend', 'unit');
    if (isset($rrdversion) && cacti_version_compare($rrdversion, '1.3', '>')) {
        $elements[] = 'watermark';
    }

    $profile   = rrdtool_graph_font_profile(is_array($themefonts) ? $themefonts : array(), $elements);
    $no_legend = !empty($graph_data_array['graph_nolegend']) ? $graph_data_array['graph_nolegend'] : '';

    foreach ($elements as $element) {
        $graph_opts .= rrdtool_graph_font_argument($profile, $element, $element == 'title' ? $no_legend : '');
    }

    return $graph_opts;
}

function rrdtool_set_font($type, $no_legend = '', $themefonts = array())
{
    return rrdtool_function_set_font($type, $no_legend, $themefonts);
}

function rrdtool_function_set_font($type, $no_legend, $themefonts)
{
    $profile = rrdtool_graph_font_profile(is_array($themefonts) ? $themefonts : array(), array((string) $type));

    return rrdtool_graph_font_argument($profile, (string) $type, $no_legend);
}

/**
 * rrdtool_theme_fonts - the $rrdfonts a theme's rrdtheme.php defines
 *
 * @param $theme - an installed theme name
 *
 * @return - the theme fonts, or an empty array when the theme sets none
 */
function rrdtool_theme_fonts($theme)
{
    global $config;

    $rrdtheme = $config['base_path'] . '/include/themes/' . $theme . '/rrdtheme.php';
    if (!file_exists($rrdtheme) || !is_readable($rrdtheme)) {
        return array();
    }

    $rrdfonts = array();
    include($rrdtheme);

    return is_array($rrdfonts) ? $rrdfonts : array();
}

/**
 * rrdtool_graph_font_profile - the fonts a graph render uses
 *
 * Reads only the settings the resolver needs for $elements, so asking for one
 * element does not look up the viewer's settings for the others.
 *
 * @param $themefonts - the theme's $rrdfonts
 * @param $elements   - the graph elements to resolve
 *
 * @return - a \Kadupul\Graphing\Domain\Font\GraphFontProfile
 */
function rrdtool_graph_font_profile(array $themefonts, array $elements = array('title', 'axis', 'legend', 'unit', 'watermark')): \Kadupul\Graphing\Domain\Font\GraphFontProfile
{
    $resolver = graph_font_resolver();

    $method = read_config_option('font_method') == 0 ? \Kadupul\Graphing\Domain\Font\GraphFontMethod::System : \Kadupul\Graphing\Domain\Font\GraphFontMethod::Theme;
    $site   = array();
    $viewer = null;

    if ($method === \Kadupul\Graphing\Domain\Font\GraphFontMethod::System && $elements !== array()) {
        if (read_user_setting('custom_fonts') == 'on') {
            $viewer = array();
            foreach ($elements as $element) {
                $viewer[$element] = array('font' => read_user_setting($element . '_font'), 'size' => read_user_setting($element . '_size'));
            }
        } else {
            foreach ($elements as $element) {
                $site[$element] = array('font' => read_config_option($element . '_font'), 'size' => read_config_option($element . '_size'));
            }
        }
    }

    return $resolver->resolve(array_values($elements), $method, $themefonts, $site, $viewer, read_config_option('path_rrdtool_default_font'));
}

/**
 * rrdtool_default_font - the Default Font setting as RRDtool is given it
 *
 * @return - a Pango font description, or '' to leave RRDtool its own default
 */
function rrdtool_default_font()
{
    return graph_font_resolver()->family(read_config_option('path_rrdtool_default_font'));
}

/**
 * rrdtool_graph_font_argument - the --font argument for one element of a profile
 *
 * @param $profile   - the render's font profile
 * @param $type      - the graph element
 * @param $no_legend - non-empty for a thumbnail, which draws a smaller title
 *
 * @return - the argument, or null when the element has no font
 */
function rrdtool_graph_font_argument(\Kadupul\Graphing\Domain\Font\GraphFontProfile $profile, $type, $no_legend = '')
{
    $font = $profile->element($type);
    if ($font === null) {
        return null;
    }

    $size = $font->size;
    if ($type == 'title' && !empty($no_legend)) {
        $size = $size * .70;
    }

    $family = $font->family !== '' ? rrdtool_pipe_quote($font->family) : '';

    return '--font ' . strtoupper($type) . ':' . floatval($size) . ':' . $family . RRD_NL;
}

function rrd_substitute_host_query_data($txt_graph_item, $graph, $graph_item)
{
    /* replace host variables in graph elements */
    $host_id = 0;

    if (!preg_match('/(\|query_|\|host_|\|input_)/i', $txt_graph_item)) {
        return $txt_graph_item;
    }

    if (empty($graph['host_id'])) {
        /* if graph has no associated host determine host_id from graph item data source */
        if (isset($graph_item['local_data_id']) && !empty($graph_item['local_data_id'])) {
            $host_id = db_fetch_cell_prepared(
                'SELECT host_id
				FROM data_local
				WHERE id = ?',
                array($graph_item['local_data_id'])
            );
        }
    } else {
        $host_id = $graph['host_id'];
    }

    $txt_graph_item = substitute_host_data($txt_graph_item, '|', '|', $host_id);

    /* replace query variables in graph elements */
    if (stripos($txt_graph_item, '|query_') !== false) {
        if (isset($graph_item['snmp_query_id'])) {
            $txt_graph_item = substitute_snmp_query_data($txt_graph_item, $host_id, $graph_item['snmp_query_id'], $graph_item['snmp_index'], 0, true);
        } else if (isset($graph['snmp_query_id'])) {
            $txt_graph_item = substitute_snmp_query_data($txt_graph_item, $host_id, $graph['snmp_query_id'], $graph['snmp_index'], 0, true);
        }
    }

    /* replace query variables in graph elements */
    if (str_contains($txt_graph_item, '|input_') && isset($graph_item['local_data_id'])) {
        return substitute_data_input_data($txt_graph_item, $graph, $graph_item['local_data_id']);
    } else {
        return $txt_graph_item;
    }
}

/** Select an RRA step using graph bounds and a stable relative-time snapshot.
 *
 * @param int|string|array<int, int|string> $local_data_ids Data source identifiers.
 * @param int|string $graph_start Graph start bound.
 * @param int|string $graph_end Graph end bound.
 * @param string $type Resolution selection mode.
 * @param \DateTimeImmutable|null $now Shared time snapshot.
 *
 * @return int Selected resolution in seconds.
 */
function rrdtool_function_get_resstep($local_data_ids, $graph_start, $graph_end, $type = 'res', ?\DateTimeImmutable $now = null)
{
    if (!is_array($local_data_ids)) {
        $local_data_ids = array($local_data_ids);
    }

    $time = ($now ?? rrdtool_clock_now())->getTimestamp();

    if ($graph_start < 0) {
        $graph_start = $time + $graph_start;
    }

    if ($graph_end < 0) {
        $graph_end = $time + $graph_end;
    }

    if (cacti_sizeof($local_data_ids)) {
        foreach ($local_data_ids as $local_data_id) {
            $data_source_info = db_fetch_assoc_prepared(
                'SELECT dsp.step, dspr.steps, dspr.rows, dspr.timespan
				FROM data_source_profiles AS dsp
				INNER JOIN data_source_profiles_rra AS dspr
				ON dspr.data_source_profile_id=dsp.id
				INNER JOIN data_template_data AS dtd
				ON dtd.data_source_profile_id=dsp.id
				WHERE dtd.local_data_id = ?
				ORDER BY step, steps ASC',
                array($local_data_id)
            );

            if (cacti_sizeof($data_source_info)) {
                foreach ($data_source_info as $resolution) {
                    if ($graph_start > ($time - ($resolution['step'] * $resolution['steps'] * $resolution['rows']))) {
                        if ($type == 'res') {
                            return $resolution['step'] * $resolution['steps'];
                        } else {
                            return $resolution['step'];
                        }
                    }
                }
            }
        }
    }

    return 0;
}

/**
 * rrdtool_file_exists - given a data source path check either
 * the local file system of the rrdtool proxy to see if the
 * data source path exists.
 *
 * @param string $data_source_path The data source rrdfile path
 * @param mixed  $rrdtool_pipe     The rrdtool pipe if available
 *
 * @return bool A boolean to tell if the file exists
 */
function rrdtool_file_exists(string $data_source_path, mixed $rrdtool_pipe = null): bool
{
    if (rrdtool_uses_proxy()) {
        if (!rrdtool_execute(array('file_exists', $data_source_path), true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER')) {
            return false;
        }
    } elseif (!file_exists($data_source_path)) {
        return false;
    }

    return true;
}

/**
 * rrdtool_function_info - given a data source id, return rrdtool info array
 *
 * @param  (int)   $local_data_id - data source id
 *
 * @return (array) an array containing all data from rrdtool info command
 */
function rrdtool_function_info($local_data_id)
{
    /* Get the path to rrdtool file */
    $data_source_path = get_data_source_path($local_data_id, true);

    if (!rrd_check_path($data_source_path, null, 'WEBLOG')) {
        return false;
    }

    /* Execute rrdtool info command */
    $output = rrdtool_execute(array('info', $data_source_path), RRDTOOL_OUTPUT_NULL, RRDTOOL_OUTPUT_STDOUT);
    if ($output == '') {
        return false;
    }

    /* Hack for i18n: some locales emit a decimal comma in numeric values.
       Only normalize the value to the right of '= ' when it is numeric so we
       don't corrupt commas inside DS names, cf strings or filenames. */
    if (str_contains($output, ',')) {
        $output = preg_replace_callback('/^(\s*\S+ = )("?)(-?[0-9]+,[0-9]+(?:e[+-]?[0-9]+)?)("?)$/mi', function ($matches) {
            return $matches[1] . $matches[2] . str_replace(',', '.', $matches[3]) . $matches[4];
        }, $output);
    }

    /* Parse the output */
    $matches  = array();
    $rrd_info = array('rra' => array(), 'ds' => array());
    $output   = explode("\n", $output);

    foreach ($output as $line) {
        $line = trim($line);
        if (preg_match('/^ds\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
            $rrd_info['ds'][$matches[1]][$matches[2]] = trim($matches[3], '"');
        } elseif (preg_match('/^rra\[(\S+)\]\.(\S+)\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
            $rrd_info['rra'][$matches[1]][$matches[2]][$matches[3]][$matches[4]] = trim($matches[5], '"');
        } elseif (preg_match('/^rra\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
            $rrd_info['rra'][$matches[1]][$matches[2]] = trim($matches[3], '"');
        } elseif (preg_match("/^(\S+) = \"(\S+)\"$/", $line, $matches)) {
            $rrd_info[$matches[1]] = trim($matches[2], '"');
        } elseif (preg_match('/^(\S+) = (\S+)$/', $line, $matches)) {
            $rrd_info[$matches[1]] = trim($matches[2], '"');
        }
    }

    $output = '';
    $matches = array();

    /* Return parsed values */
    return $rrd_info;
}

function rrdtool_function_info_from_ds($data_source_id)
{
    global $data_source_types, $consolidation_functions;

    /* construct the skeleton of the info array */
    $info_array['rra']      = array();
    $info_array['ds']       = array();
    $info_array['step']     = 0;
    $info_array['filename'] = clean_up_path(get_data_source_path($data_source_id, true));

    /* get cacti header information for given data source id */
    $cacti_header_array = db_fetch_row_prepared(
        'SELECT
		local_data_template_data_id, rrd_step, data_source_profile_id
		FROM data_template_data
		WHERE local_data_id = ?',
        array($data_source_id)
    );

    $data_template_id = db_fetch_cell_prepared(
        'SELECT data_template_id
		FROM data_local
		WHERE id = ?',
        array($data_source_id)
    );

    /* get cacti DS information */
    if ($data_template_id > 0) {
        $cacti_ds_array = db_fetch_assoc_prepared(
            'SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.data_source_type_id,
			dtr.rrd_heartbeat, dtr.rrd_maximum, dtr.rrd_minimum
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON dtr.id = gti.task_item_id
			WHERE local_data_id = ?',
            array($data_source_id)
        );
    } else {
        $cacti_ds_array = db_fetch_assoc_prepared(
            'SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.data_source_type_id,
			dtr.rrd_heartbeat, dtr.rrd_maximum, dtr.rrd_minimum
			FROM data_template_rrd AS dtr
			WHERE local_data_id = ?',
            array($data_source_id)
        );
    }

    if (cacti_sizeof($cacti_header_array) && cacti_sizeof($cacti_ds_array)) {
        $info_array['step'] = $cacti_header_array['rrd_step'];

        /* get cacti RRA information */
        $cacti_rra_array = db_fetch_assoc_prepared(
            'SELECT
			dspc.consolidation_function_id AS cf,
			dsp.x_files_factor AS xff,
			dsp.heartbeat,
			dspr.steps AS steps,
			dspr.rows AS `rows`
			FROM data_source_profiles AS dsp
			INNER JOIN data_source_profiles_cf AS dspc
			ON dsp.id = dspc.data_source_profile_id
			INNER JOIN data_source_profiles_rra AS dspr
			ON dsp.id = dspr.data_source_profile_id
			WHERE dsp.id = ?
			ORDER BY dspc.consolidation_function_id, dspr.steps',
            array($cacti_header_array['data_source_profile_id'])
        );

        /* get the data source information */
        $data_local = db_fetch_row_prepared(
            'SELECT host_id, snmp_query_id, snmp_index
			FROM data_local
			WHERE id = ?',
            array($data_source_id)
        );

        /* get the speed just in case we have replacement data */
        $speed = rrdtool_function_interface_speed($data_local);

        /* complete the 'ds' component of the info array */
        foreach ($cacti_ds_array as $index => $ds) {
            $info_array['ds'][$ds['data_source_name']]['index'] = $index;
            $info_array['ds'][$ds['data_source_name']]['type']  = $data_source_types[$ds['data_source_type_id']];
            $info_array['ds'][$ds['data_source_name']]['min']   = $ds['rrd_minimum'];

            if ($ds['rrd_maximum'] == '|query_ifSpeed|' || $ds['rrd_maximum'] == '|query_ifHighSpeed|') {
                $info_array['ds'][$ds['data_source_name']]['max'] = $speed;
            } else {
                $info_array['ds'][$ds['data_source_name']]['max'] = $ds['rrd_maximum'];
            }

            $info_array['ds'][$ds['data_source_name']]['minimal_heartbeat'] = $ds['rrd_heartbeat'];
        }

        /* complete the 'rra' component of the info array */
        if (cacti_sizeof($cacti_rra_array)) {
            foreach ($cacti_rra_array as $index => $rra) {
                foreach ($cacti_ds_array as $ds) {
                    $info_array['rra'][$index]['cf']    = $consolidation_functions[$rra['cf']];
                    $info_array['rra'][$index]['rows']  = $rra['rows'];
                    $info_array['rra'][$index]['xff']   = $rra['xff'];
                    $info_array['rra'][$index]['steps'] = $rra['steps'];
                }
            }

            return $info_array;
        } else {
            return array();
        }
    } else {
        return array();
    }
}

/**
 * rrdtool_function_contains_cf  verifies if the RRDfile contains the 'MAX' consolidation function
 *
 * @param  (int)  $local_data_id - the id of the data source
 * @param  (int)  $cf - the consolidation function to search for
 *
 * @return (bool) true or false depending on the result
 */
function rrdtool_function_contains_cf($local_data_id, $cf)
{
    $info = rrdtool_function_info($local_data_id);

    if (cacti_sizeof($info)) {
        if (isset($info['rra'])) {
            foreach ($info['rra'] as $ds) {
                if ($ds['cf'] == $cf) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * rrdtool_cacti_compare - compares cacti information to rrd file information
 *
 * @param $data_source_idi  the id of the data source
 * @param $info				rrdtool info as an array
 *
 * @return					array build like $info defining html class in case of error
 */
function rrdtool_cacti_compare($data_source_id, &$info)
{
    global $data_source_types, $consolidation_functions;

    /**
     * This function will be passed the RRDtool info rrdfile output
     * formatted as an array with multiple indexes.  They include:
     *
     * 'ds'  => An array of data source items including name, min/max, heartbeat, and type
     * 'rra' => An array of consolidation functions, rows, xff and other misc data from
     *          the RRDfile.
     *
     * The the $cacti_info array includes the same structure, but from the current database
     * settings, which may differ from the original rrdfile that is on disk.
     *
     * Once we have these two pieces of information, we can do a comparison and provide some
     * guidance as to how to correct the format of the RRDfile.  Some of the possible
     * differences can result in what would effectively be missing data, so care must be taken
     * when providing these recommendations.
     */

    $cacti_info = rrdtool_function_info_from_ds($data_source_id);

    /* create an empty diff array to hold the differences */
    $diff = array();

    if ($cacti_info['step'] != $info['step']) {
        $diff['step'] = __("The required RRDfile step size is '%s' but observed step is '%s'", $cacti_info['step'], $info['step']);
    }

    /* -----------------------------------------------------------------------------------
     * data source information
     -----------------------------------------------------------------------------------*/
    if (cacti_sizeof($cacti_info) && cacti_sizeof($info)) {
        /* cursory checks on total data sources */
        if (isset($cacti_info['ds']) && isset($info['ds'])) {
            if (cacti_sizeof($cacti_info['ds']) != cacti_sizeof($info['ds'])) {
                // Need to warn here about the total number of data sources not matchhing
            }

            foreach ($cacti_info['ds'] as $data_source_name => $data_source) {
                /**
                 * This should be a rare case today where the RRDfile does not
                 * have the data source, but Kadupul does.
                 */
                if (!isset($info['ds'][$data_source_name])) {
                    /* cacti knows this ds, but the rrd file does not */
                    $info['ds'][$data_source_name]['type'] = $data_source['type'];
                    $info['ds'][$data_source_name]['minimal_heartbeat'] = $data_source['minimal_heartbeat'];
                    $info['ds'][$data_source_name]['min'] = $data_source['min'];
                    $info['ds'][$data_source_name]['max'] = $data_source['max'];
                    $info['ds'][$data_source_name]['seen'] = true;

                    continue;
                }

                /* verity that all data sources are seen */
                if (isset($info['ds'][$data_source_name])) {
                    $info['ds'][$data_source_name]['seen'] = true;
                }

                /* check the data source type */
                if ($data_source['type'] != $info['ds'][$data_source_name]['type']) {
                    $diff['ds'][$data_source_name]['type'] = __("Type for Data Source '%s' should be '%s'", $data_source_name, $data_source['type']);
                    $diff['tune'][] = $info['filename'] . ' ' . '--data-source-type ' . $data_source_name . ':' . $data_source['type'];
                }

                /* check the minimal heartbeat */
                if ($data_source['minimal_heartbeat'] != $info['ds'][$data_source_name]['minimal_heartbeat']) {
                    $diff['ds'][$data_source_name]['minimal_heartbeat'] = __("Heartbeat for Data Source '%s' should be '%s'", $data_source_name, $data_source['minimal_heartbeat']);
                    $diff['tune'][] = $info['filename'] . ' ' . '--heartbeat ' . $data_source_name . ':' . $data_source['minimal_heartbeat'];
                }

                /* check the minimums and maximums and correct for legacy behavior */
                if ($data_source['min'] != $info['ds'][$data_source_name]['min']) {
                    if (($data_source['min'] == '0' || $data_source['max'] == 'U') && $info['ds'][$data_source_name]['min'] == 'NaN') {
                        $info['ds'][$data_source_name]['min'] = 'U';
                    }
                }

                if ($data_source['min'] != $info['ds'][$data_source_name]['min']) {
                    $diff['ds'][$data_source_name]['min'] = __("RRD minimum for Data Source '%s' should be '%s'", $data_source_name, $data_source['min']);
                    $diff['tune'][] = $info['filename'] . ' ' . '--minimum ' . $data_source_name . ':' . $data_source['min'];
                }
            }
        }

        /* if there are data sources missing log that now */
        foreach ($info['ds'] as $data_source_name => $data_source) {
            if (!isset($data_source['seen'])) {
                $diff['ds'][$data_source_name]['error'] = __("DS '%s' missing in Kadupul definition", $data_source_name);
            }
        }

        if (isset($cacti_info['rra']) && isset($info['rra'])) {
            $resize = true; // assume a resize operation as long as no rra duplicates are found

            /* scan cacti rra information for duplicates of (CF, STEPS) */
            foreach ($cacti_info['rra'] as $index => $rra) {
                $cf    = $rra['cf'];
                $steps = $rra['steps'];

                foreach ($cacti_info['rra'] as $cacti_rra_id => $cacti_rra) {
                    if ($cf == $cacti_rra['cf'] && $steps == $cacti_rra['steps'] && ($index != $cacti_rra_id)) {
                        $diff['rra'][$index]['error']        = __("Kadupul RRA '%s' has same CF/steps (%s, %s) as '%s'", $index, $cf, $steps, $cacti_rra_id);
                        $diff['rra'][$cacti_rra_id]['error'] = __("Kadupul RRA '%s' has same CF/steps (%s, %s) as '%s'", $cacti_rra_id, $cf, $steps, $index);
                        $resize = false;
                    }
                }
            }

            /* scan file rra information for duplicates of (CF, PDP_PER_ROWS) */
            foreach ($info['rra'] as $index => $rra) {
                $cf    = $rra['cf'];
                $steps = $rra['pdp_per_row'];

                foreach ($info['rra'] as $file_rra_id => $file_rra) {
                    if (($cf == $file_rra['cf']) && ($steps == $file_rra['pdp_per_row']) && ($index != $file_rra_id)) {
                        $diff['rra'][$index]['error']       = __("File RRA '%s' has same CF/steps (%s, %s) as '%s'", $index, $cf, $steps, $file_rra_id);
                        $diff['rra'][$file_rra_id]['error'] = __("File RRA '%s' has same CF/steps (%s, %s) as '%s'", $file_rra_id, $cf, $steps, $index);

                        $resize = false;
                    }
                }
            }

            foreach ($cacti_info['rra'] as $cacti_rra_id => $cacti_rra) {
                /**
                 * find matching rra info from rrd file
                 * do NOT assume, that rra sequence is kept ($cacti_rra_id != $file_rra_id may happen)!
                 * Match is assumed, if CF and STEPS/PDP_PER_ROW match; so go for it
                 */
                foreach ($info['rra'] as $file_rra_id => $file_rra) {
                    /* in case of mismatch, $file_rra['pdp_per_row'] might not be defined */
                    if (!isset($file_rra['pdp_per_row'])) {
                        $file_rra['pdp_per_row'] = 0;
                    }

                    /* correct issue with older rrdtools */
                    $file_rra['cf'] = trim($file_rra['cf'], '"');

                    if ($cacti_rra['cf'] == $file_rra['cf'] && $cacti_rra['steps'] == $file_rra['pdp_per_row']) {
                        if (isset($info['rra'][$file_rra_id]['seen'])) {
                            continue;
                        }

                        /* mark both rra id's as seen to avoid printing them as non-matching */
                        $info['rra'][$file_rra_id]['seen']        = true;
                        $cacti_info['rra'][$cacti_rra_id]['seen'] = true;

                        if ($cacti_rra['steps'] != $file_rra['pdp_per_row']) {
                            $diff['rra'][$file_rra_id]['pdp_per_row_error'] = __("The pdp_per_row of '%s' is invalid for RRA '%s' should be '%s'.  Consider deleting and allowing Kadupul to re-create RRDfile.", $file_rra['pdp_per_row'], $cacti_rra_id, $cacti_rra['steps']);
                        }

                        if ($cacti_rra['xff'] != $file_rra['xff']) {
                            $diff['rra'][$file_rra_id]['xff'] = __("The XFF for Kadupul RRA id is '%s' but should be '%s'", $cacti_rra_id, $cacti_rra['xff']);
                        }

                        if ($cacti_rra['rows'] != $file_rra['rows'] && $resize) {
                            $diff['rra'][$file_rra_id]['rows'] = __("The number of rows for Kadupul RRA id '%s' is incorrect.  The number of rows is '%s' but should be '%s'", $cacti_rra_id, $file_rra['rows'], $cacti_rra['rows']);
                            if ($cacti_rra['rows'] > $file_rra['rows']) {
                                $diff['resize'][] = $info['filename'] . ' ' . $file_rra_id . ' GROW ' . ($cacti_rra['rows'] - $file_rra['rows']);
                            } else {
                                $diff['resize'][] = $info['filename'] . ' ' . $file_rra_id . ' SHRINK ' . ($file_rra['rows'] - $cacti_rra['rows']);
                            }
                        }
                    }
                }

                /* if cacti knows an rra that has no match, consider this as an error */
                if (!isset($cacti_info['rra'][$cacti_rra_id]['seen'])) {
                    /* add to info array for printing, the index $cacti_rra_id has no real meaning */
                    $info['rra']['cacti_' . $cacti_rra_id]['cf']    = $cacti_rra['cf'];
                    $info['rra']['cacti_' . $cacti_rra_id]['steps'] = $cacti_rra['steps'];
                    $info['rra']['cacti_' . $cacti_rra_id]['xff']   = $cacti_rra['xff'];
                    $info['rra']['cacti_' . $cacti_rra_id]['rows']  = $cacti_rra['rows'];
                    $diff['rra']['cacti_' . $cacti_rra_id]['error'] = __("The RRA '%s' missing in the existing Kadupul RRDfile", $cacti_rra_id);
                }
            }
        }

        /* if the rrd file has an rra that has no cacti match, consider this as an error */
        foreach ($info['rra'] as $file_rra_id => $file_rra) {
            if (!isset($info['rra'][$file_rra_id]['seen'])) {
                $diff['rra'][$file_rra_id]['error'] = __("RRA '%s' missing in Kadupul definition", $file_rra_id);
            }
        }
    }

    return $diff;
}

/**
 * rrdtool_info2html - take output from rrdtool info array and build html table
 *
 * @param  (array) $info_array - array of rrdtool info data
 * @param  (array) $diff - array of differences between definition and current rrd file settings
 *
 * @return (string) - html code
 */
function rrdtool_info2html($info_array, $diff = array())
{
    global $config;

    include_once($config['library_path'] . '/time.php');

    html_start_box(__('RRD File Information'), '100%', '', '3', 'center', '');

    # header data
    $header_items = array(
        array('display' => __('Header'), 'align' => 'left'),
        array('display' => '', 'align' => 'left')
    );

    html_header($header_items, 1);

    # add human readable timestamp
    if (isset($info_array['last_update'])) {
        $info_array['last_update'] .= ' [' . date(CACTI_DATE_TIME_FORMAT, $info_array['last_update']) . ']';
    }

    $loop = array(
        'filename'    => $info_array['filename'],
        'rrd_version' => $info_array['rrd_version'],
        'step'        => $info_array['step'],
        'last_update' => $info_array['last_update']);

    foreach ($loop as $key => $value) {
        form_alternate_row($key, true);
        form_selectable_cell($key, 'key');
        form_selectable_cell($value, 'value', '', ((isset($diff[$key]) ? 'color:red' : '')));
        form_end_row();
    }

    html_end_box();

    # data sources
    $columns = array(
        array(__('Data Source Items'), 'left'),
        array(__('Type'), 'left'),
        array(__('Minimal Heartbeat'), 'right'),
        array(__('Min'), 'right'),
        array(__('Max'), 'right'),
        array(__('Last DS'), 'right'),
        array(__('Value'), 'right'),
        array(__('Unknown Sec'), 'right'),
    );

    rrdtool_info2html_table($columns, $info_array, 'ds', 'line', function ($key, $value) use ($diff) {
        form_selectable_cell($key, 'name', '', (isset($diff['ds'][$key]['error']) ? 'color:red' : ''));
        form_selectable_cell((isset($value['type']) ? $value['type'] : ''), 'type', '', (isset($diff['ds'][$key]['type']) ? 'color:red' : ''));
        form_selectable_cell((isset($value['minimal_heartbeat']) ? $value['minimal_heartbeat'] : ''), 'minimal_heartbeat', '', (isset($diff['ds'][$key]['minimal_heartbeat']) ? 'color:red, text-align:right' : 'text-align:right'));

        if (isset($value['min'])) {
            if ($value['min'] == 'U') {
                form_selectable_cell($value['min'], 'min', '', 'right');
            } elseif (is_numeric($value['min'])) {
                form_selectable_cell(number_format_i18n($value['min']), 'min', '', 'right');
            } else {
                form_selectable_cell($value['min'], 'min', '', 'color:red;text-align:right');
            }
        } else {
            form_selectable_cell(__('Unknown'), 'min', '', 'color:red;text-align:right');
        }

        if (isset($value['max'])) {
            if ($value['max'] == 'U' || $value['max'] == 'NaN') {
                form_selectable_cell($value['max'], 'max', '', 'right');
            } elseif (is_numeric($value['max'])) {
                form_selectable_cell(number_format_i18n($value['max']), 'max', '', 'right');
            } else {
                form_selectable_cell($value['max'], 'max', '', 'color:red;text-align:right');
            }
        } else {
            form_selectable_cell(__('Unknown'), 'max', '', 'color:red;text-align:right');
        }

        form_selectable_cell((isset($value['last_ds']) && is_numeric($value['last_ds']) ? number_format_i18n($value['last_ds']) : (isset($value['last_ds']) ? $value['last_ds'] : '')), 'last_ds', '', 'text-align:right');
        form_selectable_cell((isset($value['value']) ? is_numeric($value['value']) ? number_format_i18n($value['value']) : $value['value'] : ''), 'value', '', 'text-align:right');
        form_selectable_cell((isset($value['unknown_sec']) && is_numeric($value['unknown_sec']) ? number_format_i18n($value['unknown_sec']) : (isset($value['unknown_sec']) ? $value['unknown_sec'] : '')), 'unknown_sec', '', 'text-align:right');
    });

    # round robin archive
    $columns = array(
        array(__('Round Robin Archive'), 'left'),
        array(__('Consolidation Function'), 'left'),
        array(__('Rows'), 'right'),
        array(__('Cur Row'), 'right'),
        array(__('PDP per Row'), 'right'),
        array(__('X-Files Factor'), 'right'),
        array(__('CDP Prep Value (0)'), 'right'),
        array(__('CDP Unknown Data points (0)'), 'right'),
    );

    rrdtool_info2html_table($columns, $info_array, 'rra', 'line_', function ($key, $value) use ($diff) {
        form_selectable_cell($key, 'name', '', (isset($diff['rra'][$key]['error']) ? 'color:red' : ''));
        form_selectable_cell((isset($value['cf']) ? $value['cf'] : ''), 'cf');
        form_selectable_cell((isset($value['rows']) ? $value['rows'] : ''), 'rows', '', (isset($diff['rra'][$key]['rows']) ? 'color:red;text-align:right' : 'text-align:right'));
        form_selectable_cell((isset($value['cur_row']) ? $value['cur_row'] : ''), 'cur_row', '', 'text-align:right');
        form_selectable_cell((isset($value['pdp_per_row']) ? $value['pdp_per_row'] : ''), 'pdp_per_row', '', 'text-align:right');
        form_selectable_cell((isset($value['xff']) ? floatval($value['xff']) : ''), 'xff', '', (isset($diff['rra'][$key]['xff']) ? 'color:red;text-align:right' : 'text-align:right'));
        form_selectable_cell((isset($value['cdp_prep'][0]['value']) ? (strtolower($value['cdp_prep'][0]['value']) == 'nan') ? $value['cdp_prep'][0]['value'] : floatval($value['cdp_prep'][0]['value']) : ''), 'value', '', 'text-align:right');
        form_selectable_cell((isset($value['cdp_prep'][0]['unknown_datapoints']) ? $value['cdp_prep'][0]['unknown_datapoints'] : ''), 'unknown_datapoints', '', 'text-align:right');
    });
}

/**
 * rrdtool_info2html_table - the data source or RRA box of rrdtool_info2html(): a
 * header row of $columns, each an array(display, align), then one row per
 * entry of $info_array[$section] whose cells $cells prints. The section is read
 * only after the header is printed, as it was before this was shared.
 */
function rrdtool_info2html_table($columns, $info_array, $section, $row_prefix, $cells)
{
    $header_items = array();

    foreach ($columns as $column) {
        $header_items[] = array('display' => $column[0], 'align' => $column[1]);
    }

    html_start_box('', '100%', '', '3', 'center', '');

    html_header($header_items, 1);

    if (cacti_sizeof($info_array[$section])) {
        foreach ($info_array[$section] as $key => $value) {
            form_alternate_row($row_prefix . $key, true);

            $cells($key, $value);

            form_end_row();
        }
    }

    html_end_box();
}

/**
 * rrdtool_tune - create rrdtool tune/resize commands html+cli enabled
 *
 * @param (string) $rrd_file - rrd file name
 * @param (array)  $diff - array of discrepancies between cacti settings and rrd file info
 * @param (bool)   $show_source - only show text+commands or execute all commands, execute is for cli mode only!
 */
function rrdtool_tune($rrd_file, $diff, $show_source = true)
{
    if (!$show_source && !empty($diff['resize']) && rrdtool_uses_proxy()) {
        cacti_log('ERROR: Remote RRD resize is unavailable without atomic proxy replacement.', false, 'UTIL');
        return false;
    }
    if (!$show_source && !rrd_check_path($rrd_file, null, 'UTIL')) {
        return false;
    }

    $rrd_path = read_config_option('path_rrdtool');

    $print_leaves = function ($array) use (&$print_leaves) {
        foreach ($array as $key => $line) {
            if (!is_array($line)) {
                if (CACTI_CLI) {
                    print $line . PHP_EOL;
                } else {
                    print '<tr><td>' . html_escape($line) . '</td></tr>';
                }
            } else {
                if ($key === 'tune') continue;
                if ($key === 'resize') continue;
                $print_leaves($line);
            }
        }
    };

    $cmd = array();

    if ($show_source && cacti_sizeof($diff)) {
        if (!CACTI_CLI) {
            html_header(array(__('Errors Found')));
        }

        $print_leaves($diff);

        if (!CACTI_CLI) {
            html_end_box();
        }
    }

    if (isset($diff['tune']) || isset($diff['resize'])) {
        if (!CACTI_CLI) {
            html_header(array(__('Optional Tuning Recommendations')));
        }
    }

    if (isset($diff['tune']) && cacti_sizeof($diff['tune'])) {
        /* create tune commands */
        foreach ($diff['tune'] as $line) {
            if ($show_source == true) {
                if (CACTI_CLI) {
                    print $rrd_path . ' tune ' . $line . PHP_EOL;
                } else {
                    print '<tr><td>' . html_escape($rrd_path . ' tune ' . $line) . '</td></tr>';
                }
            } elseif (strpbrk($line, "\r\n\0") !== false) {
                cacti_log('ERROR: RRD tune command skipped. It contains a line break or NUL.', false, 'UTIL');
            } else {
                rrdtool_execute("tune $line", true, RRDTOOL_OUTPUT_STDOUT);
            }
        }
    }

    if (isset($diff['resize']) && cacti_sizeof($diff['resize'])) {
        // each resize goes into an extra line
        foreach ($diff['resize'] as $line) {
            if ($show_source == true) {
                if (CACTI_CLI) {
                    print read_config_option('path_rrdtool') . ' resize ' . $line . PHP_EOL;
                    print __('rename %s to %s', dirname($rrd_file) . '/resize.rrd', $rrd_file) . PHP_EOL;
                } else {
                    print '<tr><td>' . html_escape(read_config_option('path_rrdtool') . ' resize ' . $line) . '</td></tr>';
                    print '<tr><td>' . __esc('rename %s to %s', dirname($rrd_file) . '/resize.rrd', $rrd_file) . '</td></tr>';
                }
            } elseif (strpbrk($line, "\r\n\0") !== false) {
                cacti_log('ERROR: RRD resize command skipped. It contains a line break or NUL.', false, 'UTIL');
            } else {
                $resized = rrd_with_pipe(function ($pipe) use ($line, $rrd_file) {
                    if (rrdtool_execute("resize $line", true, RRDTOOL_OUTPUT_BOOLEAN, $pipe) !== true) {
                        return false;
                    }
                    $resize_rrd = getcwd() . '/resize.rrd';
                    // Preserve native rename's atomic replacement behavior.
                    return @rename($resize_rrd, $rrd_file);
                });
                if ($resized !== true) {
                    cacti_log('ERROR: RRD resize failed; original file retained.', false, 'UTIL');
                    return false;
                }
            }
        }
    }

    if (isset($diff['tune']) || isset($diff['resize'])) {
        if (!CACTI_CLI) {
            html_end_box();
        }
    }
}

/**
 * rrd_check - Given a data source id, check the rrdtool file to the data source definition
 *
 * @param  (int) $data_source_id - data source id
 *
 * @return (array) an array containing issues with the rrdtool file definition vs data source
 */
function rrd_check($data_source_id)
{
    global $rrd_tune_array, $data_source_types;

    $data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
    $data_source_type = $data_source_types[$rrd_tune_array['data-source-type']];
    $data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);
}

/**
 * rrd_repair - Given a data source id, update the rrdtool file to match the data source definition
 *
 * @param  (int) $data_source_id - data source id
 *
 * @return (int) 1 success, 2 false
 */
function rrd_repair($data_source_id)
{
    global $rrd_tune_array, $data_source_types;

    $data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
    $data_source_type = $data_source_types[$rrd_tune_array['data-source-type']];
    $data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);
}

/**
 * rrd_xml_transform - dump each RRD file, let $mutate change the XML, and
 * restore it in place, or print the XML in debug mode
 *
 * @param  (array)    $file_array  - array of rrd files
 * @param  (bool)     $debug       - print the XML instead of restoring it
 * @param  (string)   $parse_error - message returned when a dump cannot be parsed
 * @param  (string)   $logged      - log text for a restored file, followed by its path
 * @param  (callable) $mutate      - changes the DOMDocument of one file
 *
 * @return (mixed) - success (bool) or error message (array)
 */
function rrd_xml_transform($file_array, $debug, $parse_error, $logged, $mutate)
{
    return rrd_with_pipe(function ($rrdtool_pipe) use ($file_array, $debug, $parse_error, $logged, $mutate) {
        /* iterate all given rrd files */
        foreach ($file_array as $file) {
            if (!rrd_check_path($file, null, 'UTIL')) {
                return array('err_msg' => __('ERROR: The RRD file path of this Data Source is outside the RRA directory.'));
            }

            /* create a DOM document from an rrdtool dump */
            $dom = new domDocument;
            $xml = rrdtool_execute(array('dump', $file), false, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe, 'UTIL');
            if (!is_string($xml) || $xml === '' || $dom->loadXML($xml) === false) {
                return array('err_msg' => $parse_error);
            }

            $mutate($dom);

            if ($debug) {
                print $dom->saveXML();
            } else {
                /* for rrdtool restore, we need a file, so write the XML to disk */
                $xml_file = $file . '.xml';
                $rc = $dom->save($xml_file);
                /* verify, if write was successful */
                if ($rc === false) {
                    return array('err_msg' => __('ERROR while writing XML file: %s', $xml_file));
                } else {
                    /* are we allowed to write the rrd file? */
                    if (is_writable($file)) {
                        /* restore the modified XML to rrd */
                        if (!rrd_maintenance_restore($xml_file, $file, $rrdtool_pipe)) {
                            return array('err_msg' => __('RRD restore failed; original and recovery XML preserved. See application log.'));
                        }
                        /* scratch that XML file to avoid filling up the disk */
                        unlink($xml_file);
                        cacti_log($logged . $file, false, 'UTIL');
                    } else {
                        return array('err_msg' => __('ERROR: RRDfile %s not writable', $file));
                    }
                }
            }
        }

        return true;
    }, false);
}

/**
 * rrd_datasource_add - add a (list of) datasource(s) to an (array of) rrd file(s)
 *
 * @param  (array) $file_array - array of rrd files
 * @param  (array) $ds_array   - array of datasource parameters
 * @param  (bool) $debug       - debug mode
 *
 * @return (mixed) - success (bool) or error message (array)
 */
function rrd_datasource_add($file_array, $ds_array, $debug)
{
    return rrd_xml_transform($file_array, $debug, __('Error while parsing the XML of rrdtool dump'), 'Added Data Source(s) to RRDfile: ', function ($dom) use ($ds_array) {
        global $data_source_types;

        /* rrdtool dump depends on rrd file version:
         * version 0001 => RRDtool 1.0.x
         * version 0003 => RRDtool 1.2.x, 1.3.x, 1.4.x, 1.5.x, 1.6.x
         */
        $version = trim($dom->getElementsByTagName('version')->item(0)->nodeValue);

        /* now start XML processing */
        foreach ($ds_array as $ds) {
            /* first, append the <DS> structure in the rrd header */
            if ($ds['type'] === $data_source_types[5]) {
                rrd_append_compute_ds($dom, $version, $ds['name'], $ds['type'], $ds['cdef']);
            } else {
                rrd_append_ds($dom, $version, $ds['name'], $ds['type'], $ds['heartbeat'], $ds['min'], $ds['max']);
            }
            /* now work on the <DS> structure as part of the <cdp_prep> tree */
            rrd_append_cdp_prep_ds($dom, $version);
            /* add <V>alues to the <database> tree */
            rrd_append_value($dom);
        }
    });
}

/**
 * rrd_rra_delete - delete a (list of) rra(s) from an (array of) rrd file(s)
 *
 * @param  (array) $file_array - array of rrd files
 * @param  (array) $rra_array  - array of rra parameters
 * @param  (bool) $debug       - debug mode
 *
 * @return (mixed) true for success (bool) or error message (array)
 */
function rrd_rra_delete($file_array, $rra_array, $debug)
{
    return rrd_xml_transform($file_array, $debug, __('Error while parsing the XML of RRDtool dump'), 'Deleted RRA(s) from RRDfile: ', function ($dom) use ($rra_array, $debug) {
        foreach ($rra_array as $rra) {
            rrd_delete_rra($dom, $rra, $debug);
        }
    });
}

/**
 * rrd_rra_clone - clone a (list of) rra(s) from an (array of) rrd file(s)
 *
 * @param  (array)  $file_array - array of rrd files
 * @param  (string) $cf         - new consolidation function
 * @param  (array)  $rra_array  - array of rra parameters
 * @param  (bool)   $debug      - debug mode
 *
 * @return (mixed)  success (bool) or error message (array)
 */
function rrd_rra_clone($file_array, $cf, $rra_array, $debug)
{
    return rrd_xml_transform($file_array, $debug, __('Error while parsing the XML of RRDtool dump'), 'Cloned RRA(s) in RRDfile: ', function ($dom) use ($cf, $rra_array, $debug) {
        foreach ($rra_array as $rra) {
            rrd_copy_rra($dom, $cf, $rra, $debug);
        }
    });
}

/**
 * rrd_append_ds - appends a <DS> subtree to an RRD XML structure
 *
 * @param  (object) $dom     - the DOM object, where the RRD XML is stored
 * @param  (string) $version - rrd file version
 * @param  (string) $name    - name of the new ds
 * @param  (string) $type    - type of the new ds
 * @param  (int)    $min_hb  - heartbeat of the new ds
 * @param  (string) $min     - min value of the new ds or [NaN|U]
 * @param  (string) $max     - max value of the new ds or [NaN|U]
 *
 * @return (object) - modified DOM
 */
function rrd_append_ds($dom, $version, $name, $type, $min_hb, $min, $max)
{
    /* rrdtool version dependencies */
    if ($version === RRD_FILE_VERSION1) {
        $last_ds = 'U';
    } elseif ($version === RRD_FILE_VERSION3) {
        $last_ds = 'UNKN';
    }

    /* create <DS> subtree */
    $new_dom = new DOMDocument;
    /* pretty print */
    $new_dom->formatOutput = true;
    /* this defines the new node structure */
    $new_dom->loadXML("
			<ds>
				<name> $name </name>
				<type> $type </type>
				<minimal_heartbeat> $min_hb </minimal_heartbeat>
				<min> $min </min>
				<max> $max </max>

				<!-- PDP Status -->
				<last_ds> $last_ds </last_ds>
				<value> 0.0000000000e+00 </value>
				<unknown_sec> 0 </unknown_sec>
			</ds>");

    /* create a node element from new document */
    $new_node = $new_dom->getElementsByTagName('ds')->item(0);
    #print $new_dom->saveXML();	# print new node

    /* get XPATH notation required for positioning */
    #$xpath = new DOMXPath($dom);
    /* get XPATH for entry where new node will be inserted
     * which is the <rra> entry */
    #$insert = $xpath->query('/rrd/rra')->item(0);
    $insert = $dom->getElementsByTagName('rra')->item(0);

    /* import the new node */
    $new_node = $dom->importNode($new_node, true);
    /* and insert it at the correct place */
    $insert->parentNode->insertBefore($new_node, $insert);
}

/**
 * rrd_append_compute_ds - COMPUTE DS: appends a <DS> subtree to an RRD XML structure
 *
 * @param  (object) $dom     - the DOM object, where the RRD XML is stored
 * @param  (string) $version - rrd file version
 * @param  (string) $name    - name of the new ds
 * @param  (string) $type    - type of the new ds
 * @param  (int)    $cdef    - the cdef rpn used for COMPUTE
 *
 * @return (object) - modified DOM
 */
function rrd_append_compute_ds($dom, $version, $name, $type, $cdef)
{
    /* rrdtool version dependencies */
    if ($version === RRD_FILE_VERSION1) {
        $last_ds = 'U';
    } elseif ($version === RRD_FILE_VERSION3) {
        $last_ds = 'UNKN';
    }

    /* create <DS> subtree */
    $new_dom = new DOMDocument;
    /* pretty print */
    $new_dom->formatOutput = true;
    /* this defines the new node structure */
    $new_dom->loadXML("
			<ds>
				<name> $name </name>
				<type> $type </type>
				<cdef> $cdef </cdef>

				<!-- PDP Status -->
				<last_ds> $last_ds </last_ds>
				<value> 0.0000000000e+00 </value>
				<unknown_sec> 0 </unknown_sec>
			</ds>");

    /* create a node element from new document */
    $new_node = $new_dom->getElementsByTagName('ds')->item(0);

    /* get XPATH notation required for positioning */
    #$xpath = new DOMXPath($dom);
    /* get XPATH for entry where new node will be inserted
     * which is the <rra> entry */
    #$insert = $xpath->query('/rrd/rra')->item(0);
    $insert = $dom->getElementsByTagName('rra')->item(0);

    /* import the new node */
    $new_node = $dom->importNode($new_node, true);
    /* and insert it at the correct place */
    $insert->parentNode->insertBefore($new_node, $insert);
}

/**
 * rrd_append_cdp_prep_ds - append a <DS> subtree to the <CDP_PREP> subtrees of a RRD XML structure
 *
 * @param (object) $dom     - the DOM object, where the RRD XML is stored
 * @param (string) $version - rrd file version
 *
 * @return (object) - the modified DOM object
 */
function rrd_append_cdp_prep_ds($dom, $version)
{
    /* get all <cdp_prep><ds> entries */
    #$cdp_prep_list = $xpath->query('/rrd/rra/cdp_prep');
    $cdp_prep_list = $dom->getElementsByTagName('cdp_prep');

    /* get XPATH notation required for positioning */
    #$xpath = new DOMXPath($dom);

    /* get XPATH for source <ds> entry */
    #$src_ds = $xpath->query('/rrd/rra/cdp_prep/ds')->item(0);
    $src_ds = $dom->getElementsByTagName('rra')->item(0)->getElementsByTagName('cdp_prep')->item(0)->getElementsByTagName('ds')->item(0);
    /* clone the source ds entry to preserve RRDtool notation */
    $new_ds = $src_ds->cloneNode(true);

    /* rrdtool version dependencies */
    if ($version === RRD_FILE_VERSION3) {
        $new_ds->getElementsByTagName('primary_value')->item(0)->nodeValue = ' NaN ';
        $new_ds->getElementsByTagName('secondary_value')->item(0)->nodeValue = ' NaN ';
    }

    /* the new node always has default entries */
    $new_ds->getElementsByTagName('value')->item(0)->nodeValue = ' NaN ';
    $new_ds->getElementsByTagName('unknown_datapoints')->item(0)->nodeValue = ' 0 ';


    /* iterate all entries found, equals 'number of <rra>' times 'number of <ds>' */
    if ($cdp_prep_list->length) {
        foreach ($cdp_prep_list as $cdp_prep) {
            /* $cdp_prep now points to the next <cdp_prep> XML Element
             * and append new ds entry at end of <cdp_prep> child list */
            $cdp_prep->appendChild($new_ds->cloneNode(true));
        }
    }
}

/**
 * rrd_append_value - append a <V>alue element to the <DATABASE> subtrees of a RRD XML structure
 *
 * @param  (object) $dom - the DOM object, where the RRD XML is stored
 *
 * @return (object) - the modified DOM object
 */
function rrd_append_value($dom)
{
    /* get XPATH notation required for positioning */
    #$xpath = new DOMXPath($dom);

    /* get all <cdp_prep><ds> entries */
    #$itemList = $xpath->query('/rrd/rra/database/row');
    $itemList = $dom->getElementsByTagName('row');

    /* create <V> entry to preserve RRDtool notation */
    $new_v = $dom->createElement('v', ' NaN ');

    /* iterate all entries found, equals 'number of <rra>' times 'number of <ds>' */
    if ($itemList->length) {
        foreach ($itemList as $item) {
            /* $item now points to the next <cdp_prep> XML Element
             * and append new ds entry at end of <cdp_prep> child list */
            $item->appendChild($new_v->cloneNode(true));
        }
    }
}

/**
 * rrd_delete_rra - delete an <RRA> subtree from the <RRD> XML structure
 *
 * @param  (object) $dom     - the DOM document, where the RRD XML is stored
 * @param  (array) $rra_parm - a single rra parameter set, given by the user
 *
 * @return (object) - the modified DOM object
 */
function rrd_delete_rra($dom, $rra_parm)
{
    /* find all RRA DOMNodes */
    $rras = $dom->getElementsByTagName('rra');

    /* iterate all entries found */
    $nb = $rras->length;
    for ($pos = 0; $pos < $nb; $pos++) {
        /* retrieve all RRA DOMNodes one by one */
        $rra = $rras->item($pos);
        $cf = $rra->getElementsByTagName('cf')->item(0)->nodeValue;
        $pdp_per_row = $rra->getElementsByTagName('pdp_per_row')->item(0)->nodeValue;
        $xff = $rra->getElementsByTagName('xff')->item(0)->nodeValue;
        $rows = $rra->getElementsByTagName('row')->length;

        if ($cf 			== $rra_parm['cf'] &&
            $pdp_per_row 	== $rra_parm['pdp_per_row'] &&
            $xff 			== $rra_parm['xff'] &&
            $rows 			== $rra_parm['rows']) {
            print(__("RRA (CF=%s, ROWS=%d, PDP_PER_ROW=%d, XFF=%1.2f) removed from RRD file", $cf, $rows, $pdp_per_row, $xff)) . PHP_EOL;
            /* we need the parentNode for removal operation */
            $parent = $rra->parentNode;
            $parent->removeChild($rra);
            break; /* do NOT accidentally remove more than one element, else loop back to forth */
        }
    }
    return $dom;
}

/**
 * rrd_copy_rra - clone an <RRA> subtree of the <RRD> XML structure, replacing cf
 *
 * @param  (object) $dom     - the DOM document, where the RRD XML is stored
 * @param  (string) $cf      - new consolidation function
 * @param  (array) $rra_parm - a single rra parameter set, given by the user
 *
 * @return (object) - the modified DOM object
 */
function rrd_copy_rra($dom, $cf, $rra_parm)
{
    /* find all RRA DOMNodes */
    $rras = $dom->getElementsByTagName('rra');

    /* iterate all entries found */
    $nb = $rras->length;
    for ($pos = 0; $pos < $nb; $pos++) {
        /* retrieve all RRA DOMNodes one by one */
        $rra          = $rras->item($pos);
        $_cf          = $rra->getElementsByTagName('cf')->item(0)->nodeValue;
        $_pdp_per_row = $rra->getElementsByTagName('pdp_per_row')->item(0)->nodeValue;
        $_xff         = $rra->getElementsByTagName('xff')->item(0)->nodeValue;
        $_rows        = $rra->getElementsByTagName('row')->length;

        if ($_cf 			== $rra_parm['cf'] &&
            $_pdp_per_row 	== $rra_parm['pdp_per_row'] &&
            $_xff 			== $rra_parm['xff'] &&
            $_rows 			== $rra_parm['rows']) {
            print(__("RRA (CF=%s, ROWS=%d, PDP_PER_ROW=%d, XFF=%1.2f) adding to RRD file", $cf, $_rows, $_pdp_per_row, $_xff)) . PHP_EOL;
            /* we need the parentNode for append operation */
            $parent = $rra->parentNode;

            /* get a clone of the matching RRA */
            $new_rra = $rra->cloneNode(true);
            /* and find the 'old' cf */
            #$old_cf = $new_rra->getElementsByTagName('cf')->item(0);
            /* now replace old cf with new one */
            #$old_cf->childNodes->item(0)->replaceData(0,20,$cf);
            $new_rra->getElementsByTagName('cf')->item(0)->nodeValue = $cf;

            /* append new rra entry at end of the list */
            $parent->appendChild($new_rra);
            break; /* do NOT accidentally clone more than one element, else loop back to forth */
        }
    }

    return $dom;
}

function rrdtool_parse_error($string)
{
    global $config;

    if (preg_match('/ERROR. opening \'(.*)\': (No such|Permiss).*/', $string, $matches)) {
        if (cacti_sizeof($matches) >= 2) {
            $filename = $matches[1];
            $rra_name = basename($filename);
            $rra_path = dirname($filename) . "/";
            if (!is_resource_writable($rra_path)) {
                $message = __('Website does not have write access to %s, may be unable to create/update RRDs', 'folder');
                $rra_name = strncmp($rra_path, $config['base_path'] . '/', strlen($config['base_path']) + 1) === 0 ? substr($rra_path, strlen($config['base_path'])) : $rra_path;
                $rra_path = "";
            } else {
                // Only a file under the install's rra/ folder has a folder to show.
                $rra_root = $config['base_path'] . '/rra/';
                if (strncmp($filename, $rra_root, strlen($rra_root)) === 0) {
                    $rra_file = substr($filename, strlen($rra_root));
                    $rra_name = basename($rra_file);
                    $rra_path = dirname($rra_file);
                } else {
                    $rra_name = basename($filename);
                    $rra_path = __('(Custom)');
                }

                if (!is_resource_writable($filename)) {
                    $message = __('Website does not have write access to %s, may be unable to create/update RRDs', 'data file');
                } else {
                    $message = __('Failed to open data file, poller may not have run yet');
                }

                $rra_path = '(' . __('RRA Folder') . ': ' . ((empty($rra_path) || $rra_path == ".") ? __('Root') : $rra_path) . ')';
            }

            // rrdtool_create_error_image() keeps the blank line as a gap before the file name.
            $string = $message . ":\n\n" . $rra_name;
            if (!empty($rra_path)) {
                $string .= "\n" . $rra_path;
            }
        }
    }

    return $string;
}

/**
 * rrdtool_error_image_font - the TrueType font for the graph error image
 *
 * include/fonts ships only the Bold DejaVu faces, so it is the last resort
 * after any system DejaVu Sans.
 *
 * @return - a readable font file, or '' when none is available
 */
function rrdtool_error_image_font()
{
    global $config, $dejavu_paths;

    $candidates = array();

    if ($config['cacti_server_os'] != 'unix') {
        $candidates[] = 'C:/Windows/Fonts/Arial.ttf';
    }

    foreach (array('DejaVuSans.ttf', 'DejaVuSans-Bold.ttf') as $face) {
        foreach ($dejavu_paths as $dejavupath) {
            $candidates[] = rtrim($dejavupath, '/') . '/' . $face;
        }
    }

    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            return $candidate;
        }
    }

    return '';
}

/**
 * rrdtool_error_image_layout - wrap error text into the 450x200 error image
 *
 * Text is measured in pixels and broken between characters, never inside a
 * UTF-8 sequence. Without FreeType the GD built-in fonts draw only ASCII, so
 * other characters become '?' one for one.
 *
 * @param $text      - the error text, lines separated by "\n"
 * @param $font_file - a TrueType font, or '' for the GD built-in font
 * @param $font_size - the size in points
 *
 * @return - array('font', 'size', 'line_height', 'lines' => array(array('text', 'x', 'y', 'width')))
 */
function rrdtool_error_image_layout($text, $font_file, $font_size)
{
    $left   = 125;
    $right  = 440;
    $top    = 4;
    $bottom = 195;

    // The error image has room for a handful of lines, so theme sizes are kept small.
    $font_size = min(graph_font_size($font_size, 8), 12);
    $ttf       = $font_file != '' && function_exists('imagettfbbox') && function_exists('imagettftext');

    $text = (string) $text;

    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    $text = trim(str_replace(array("\r\n", "\r"), "\n", $text));

    if ($text == '') {
        $text = __('Unknown RRDtool Error');
    }

    if ($ttf) {
        $box         = imagettfbbox($font_size, 0, $font_file, 'ÁHgjy');
        $line_height = -$box[7];
        $descent     = $box[1];
        $font        = $font_file;
        $measure     = function ($string) use ($font_size, $font_file) {
            if ($string == '') {
                return 0;
            }

            $box = imagettfbbox($font_size, 0, $font_file, $string);

            return max($box[2], $box[4]) - min($box[0], $box[6]);
        };
    } else {
        $font        = $font_size >= 10 ? 3 : 2;
        $line_height = imagefontheight($font);
        $descent     = 0;
        $char_width  = imagefontwidth($font);
        $text        = preg_replace('/[^\x20-\x7E\n]/u', '?', $text);
        $measure     = function ($string) use ($char_width) {
            return mb_strlen($string) * $char_width;
        };
    }

    $step      = $line_height + $descent + 3;
    $max_width = $right - $left;
    $max_lines = max(1, intdiv($bottom - $top - $line_height - $descent, $step) + 1);

    $lines = array();

    foreach (explode("\n", $text) as $paragraph) {
        $line = '';

        foreach (preg_split('/ +/u', trim($paragraph)) as $word) {
            $candidate = $line == '' ? $word : $line . ' ' . $word;

            if ($measure($candidate) <= $max_width) {
                $line = $candidate;

                continue;
            }

            if ($line != '') {
                $lines[] = $line;
            }

            $line = '';

            foreach (mb_str_split($word) as $character) {
                if ($line != '' && $measure($line . $character) > $max_width) {
                    $lines[] = $line;
                    $line    = '';
                }

                $line .= $character;
            }
        }

        $lines[] = $line;
    }

    if (count($lines) > $max_lines) {
        $lines = array_slice($lines, 0, $max_lines);
        $last  = rtrim($lines[$max_lines - 1]);

        while ($last != '' && $measure($last . '...') > $max_width) {
            $last = mb_substr($last, 0, -1);
        }

        $lines[$max_lines - 1] = $last . '...';
    }

    $block = count($lines) * $step - $step + $line_height + $descent;
    $ypos  = max($top, intdiv(200 - $block, 2));

    $layout = array(
        'font'        => $font,
        'size'        => $font_size,
        'line_height' => $line_height,
        'lines'       => array(),
    );

    foreach ($lines as $line) {
        $layout['lines'][] = array(
            'text'  => $line,
            'x'     => $left,
            // imagettftext() places the baseline at y, imagestring() the top edge.
            'y'     => $ttf ? $ypos + $line_height : $ypos,
            'width' => $measure($line),
        );

        $ypos += $step;
    }

    return $layout;
}

function rrdtool_create_error_image($string, $width = '', $height = '')
{
    global $config;

    $string = rrdtool_parse_error($string);

    /* put image in buffer */
    ob_start();

    $image_data  = false;
    $font_color  = '000000';
    $back_color  = 'F3F3F3';
    $shadea      = 'CBCBCB';
    $shadeb      = '999999';

    $font_file = rrdtool_error_image_font();

    $themefile  = $config['base_path'] . '/include/themes/' . get_selected_theme() . '/rrdtheme.php';

    if (file_exists($themefile) && is_readable($themefile)) {
        include($themefile);

        if (isset($rrdcolors['font'])) {
            $font_color  = $rrdcolors['font'];
        }

        if (isset($rrdcolors['canvas'])) {
            $back_color  = $rrdcolors['canvas'];
        }

        if (isset($rrdcolors['shadea'])) {
            $shadea = $rrdcolors['shadea'];
        }

        if (isset($rrdcolors['shadeb'])) {
            $shadeb = $rrdcolors['shadeb'];
        }
    }

    /* the error text is drawn at the size the graph legend would have been */
    $legend    = rrdtool_graph_font_profile(isset($rrdfonts) && is_array($rrdfonts) ? $rrdfonts : array(), array('legend'))->element('legend');
    $font_size = $legend !== null ? $legend->size : 8;

    $image = imagecreatetruecolor(450, 200);
    imagesavealpha($image, true);

    /* create a transparent color */
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    imagefill($image, 0, 0, $transparent);

    /* background the entire image with the frame */
    list($red, $green, $blue) = sscanf($shadeb, '%02x%02x%02x');
    $shadeb = imagecolorallocate($image, $red, $green, $blue);
    imagefill($image, 0, 0, $shadeb);

    /* set the background color */
    list($red, $green, $blue) = sscanf($shadea, '%02x%02x%02x');
    $shadea = imagecolorallocate($image, $red, $green, $blue);
    imagefilledrectangle($image, 1, 1, 448, 198, $shadea);

    /* set the background color */
    list($red, $green, $blue) = sscanf($back_color, '%02x%02x%02x');
    $back_color = imagecolorallocate($image, $red, $green, $blue);
    imagefilledrectangle($image, 2, 2, 447, 197, $back_color);

    /* allocate the image */
    $logo_path = $config['base_path'] . '/images/kadupul-logo.png';
    $logo = is_readable($logo_path) ? @imagecreatefrompng($logo_path) : false;

    /* merge the two images */
    if ($logo !== false) {
        imagecopyresampled($image, $logo, 20, 50, 0, 0, 100, 100, imagesx($logo), imagesy($logo));
    }

    /* set the background color */
    list($red, $green, $blue) = sscanf($font_color, '%02x%02x%02x');
    $text_color = imagecolorallocate($image, $red, $green, $blue);

    $layout = rrdtool_error_image_layout($string, $font_file, $font_size);

    foreach ($layout['lines'] as $line) {
        if ($line['text'] == '') {
            continue;
        }

        if (is_string($layout['font'])) {
            if (@imagettftext($image, $layout['size'], 0, $line['x'], $line['y'], $text_color, $layout['font'], $line['text']) === false) {
                cacti_log('TTF text overlay failed');
            }
        } elseif (@imagestring($image, $layout['font'], $line['x'], $line['y'], $line['text'], $text_color) === false) {
            cacti_log('Text overlay failed');
        }
    }

    if ($width != '' && $height != '') {
        $nimage = imagecreatetruecolor($width, $height);
        imagecopyresized($nimage, $image, 0, 0, 0, 0, $width, $height, 450, 200);

        /* create the image */
        imagepng($nimage);
    } else {
        /* create the image */
        imagepng($image);
    }

    /* get the image from the buffer */
    $image_data = ob_get_contents();

    /* flush the buffer */
    ob_end_clean();

    return $image_data;
}

/**
 * gradient - Add gradient support for AREA type charts. This function adds several CDEF with different shading
 *
 * @param  (bool)   $vname       - the data source name
 * @param  (string) $start_color - the start color for the gradient
 * @param  (string) $end_color   - the end color for the gradient
 * @param  (bool)   $label       - any label attached to it
 * @param  (string) $steps       - defaults to 20
 * @param  (bool)   $lower       - defaults to faulse
 * @param  (string) $alpha       - Alpha channel to be used
 *
 * @return (string) - the additional CDEF/AREA command lines for rrdtool
 *
 * License: GPLv2
 * Original Code: https://github.com/lingej/pnp4nagios/blob/master/share/pnp/application/helpers/rrd.php
 */
function gradient($vname = false, $start_color = '#0000a0', $end_color = '#f0f0f0', $label = false, $steps = 20, $lower = false, $alpha = 'FF')
{
    if (preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i', $start_color, $matches)) {
        $r1 = hexdec($matches[1]);
        $g1 = hexdec($matches[2]);
        $b1 = hexdec($matches[3]);
    }

    if (preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i', $end_color, $matches)) {
        $r2 = hexdec($matches[1]);
        $g2 = hexdec($matches[2]);
        $b2 = hexdec($matches[3]);
    }

    $diff_r = $r2 - $r1;
    $diff_g = $g2 - $g1;
    $diff_b = $b2 - $b1;
    $spline =  '';
    $spline_vname = 'var' . substr(sha1(rand()), 1, 4);
    $vnamet = $vname . substr(sha1(rand()), 1, 4);

    if (preg_match('/^([0-9]{1,3})%$/', $lower, $matches)) {
        $lower   = $matches[1];
        $spline .= sprintf("CDEF:%sminimum=%s,100,/,%d,* " . RRD_NL, $vnamet, $vname, $lower);
    } elseif (preg_match('/^([0-9]+)$/', $lower, $matches)) {
        $lower   = $matches[1];
        $spline .= sprintf("CDEF:%sminimum=%s,%d,- " . RRD_NL, $vnamet, $vname, $lower);
    } else {
        $lower   = 0;
        $spline .= sprintf("CDEF:%sminimum=%s,%s,- " . RRD_NL, $vnamet, $vname, $vname);
    }

    for ($i = $steps; $i > 0; $i--) {
        $spline .=  sprintf("CDEF:%s%d=%s,%sminimum,-,%d,/,%d,*,%sminimum,+ " . RRD_NL, $spline_vname, $i, $vname, $vnamet, $steps, $i, $vnamet);
    }

    // We don't use alpha blending for the area right now
    $alpha = 'ff';

    // Double quotes keep existing graph commands unchanged. RRDtool ends a
    // double-quoted run at the next ", so a label with one uses the encoder.
    $legend = '';
    if ($label != false && strlen($label) > 2) {
        $legend = strpbrk($label, "\"\0\r\n") === false ? '"' . $label . '"' : rrdtool_pipe_quote($label);
    }

    for ($i = $steps; $i > 0; $i--) {
        $factor = $i / $steps;
        $r = round($r1 + $diff_r * $factor);
        $g = round($g1 + $diff_g * $factor);
        $b = round($b1 + $diff_b * $factor);

        if ($i == $steps && $legend !== '') {
            $spline .=  sprintf("AREA:%s%d#%02X%02X%02X%s:%s " . RRD_NL, $spline_vname, $i, $r, $g, $b, $alpha, $legend);
        } else {
            $spline .=  sprintf("AREA:%s%d#%02X%02X%02X%s " . RRD_NL, $spline_vname, $i, $r, $g, $b, $alpha);
        }
    }

    $spline .=  sprintf("AREA:%s%d#%02X%02X%02X%s " . RRD_NL, $spline_vname, $steps, $r2, $g2, $b2, '00', $label);

    return $spline;
}

/**
 * colourBrightness - Adjust the brightness of a hex color for gradient charts.
 * Positive percent lightens; negative percent darkens.
 *
 * @param  (string) $hex     - The hex representation of a color (with or without leading #)
 * @param  (float)  $percent - Brightness adjustment: decimal in [-1, 1] (e.g. 0.4 = +40%)
 *                             or coerced integer in [-100, 100] (e.g. 40 = +40%). Values
 *                             outside [-100, 100] are normalized then clamped to [-1, 1].
 *                             NOTE: values in the open interval (1.0, 2.0) are treated as
 *                             integers and divided by 100 (e.g. 1.5 -> 0.015). The value
 *                             1.0 itself is NOT divided — it means 100% original color
 *                             (the identity). Use 0.01 to express "1% brighter".
 *
 * @return (string) - the adjusted color in the same format as the input
 *
 * License:			GPLv2
 * Original Code		http://www.barelyfitz.com/projects/csscolor/
 */
function colourBrightness($hex, $percent)
{
    // Work out if hash given
    $hash = '';

    if (stristr($hex, '#')) {
        $hex  = str_replace('#', '', $hex);
        $hash = '#';
    }

    /// HEX TO RGB
    $rgb = array(hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));

    //// CALCULATE
    if (abs($percent) > 1) {
        $percent = $percent / 100;
    }

    for ($i = 0; $i < 3; $i++) { // See if brighter or darker
        if ($percent > 0) {
            // Lighter
            $rgb[$i] = round($rgb[$i] * $percent) + round(255 * (1 - $percent));
        } else {
            // Darker
            $positivePercent = abs($percent);
            $rgb[$i] = round($rgb[$i] * (1 - $positivePercent));
        }

        if ($rgb[$i] < 0) {
            $rgb[$i] = 0;
        }

        // In case rounding up causes us to go to 256
        if ($rgb[$i] > 255) {
            $rgb[$i] = 255;
        }
    }

    //// RBG to Hex
    $hex = '';

    for ($i = 0; $i < 3; $i++) {
        // Convert the decimal digit to hex
        $hexDigit = dechex($rgb[$i]);

        // Add a leading zero if necessary
        if (strlen($hexDigit) == 1) {
            $hexDigit = '0' . $hexDigit;
        }

        // Append to the hex string
        $hex .= $hexDigit;
    }

    return $hash . $hex;
}

/**
 * add_business_hours - Add business hours highlight support for all rrdtool based charts
 *
 * @param  (array)  $data    - The graph_array data containing all rrdtool graph options
 *
 * @return (array) - the graph_array containing AREA definitions for the business hours
 *
 */
/** Add business-hour shading using the graph render's captured time.
 *
 * @param array<string, mixed> $data Graph data and options.
 * @param \DateTimeImmutable|null $now Shared time snapshot.
 *
 * @return array<string, mixed> Graph data with shading options added.
 */
function add_business_hours($data, ?\DateTimeImmutable $now = null)
{
    if (read_config_option('business_hours_enable') == 'on') {
        $now ??= rrdtool_clock_now();
        if ($data['start'] < 0) {
            $bh_graph_start = $now->getTimestamp() + $data['start'];
            $bh_graph_end   = $now->getTimestamp() + $data['end'];
        } else {
            $bh_graph_start = $data['start'];
            $bh_graph_end   =  $data['end'];
        }

        preg_match('/(\d+)\:(\d+)/', read_config_option('business_hours_start'), $bh_start_matches);
        preg_match('/(\d+)\:(\d+)/', read_config_option('business_hours_end'), $bh_end_matches);

        $start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $bh_graph_start), date('d', $bh_graph_start), date('Y', $bh_graph_start));
        $end_bh_time   = mktime($bh_end_matches[1], $bh_end_matches[2], 0, date('m', $bh_graph_end), date('d', $bh_graph_end), date('Y', $bh_graph_end));

        if ($start_bh_time < $bh_graph_start) {
            if ($start_bh_time < $end_bh_time) {
                $start_bh_time = $bh_graph_start;
            } else {
                $start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $bh_graph_start), date('d', $bh_graph_start) + 1, date('Y', $bh_graph_start));
            }
        }

        // Get the number of days:
        $datediff    = $bh_graph_end - $bh_graph_start;
        $num_of_days = round($datediff / (60 * 60 * 24)) + 1;

        if ($num_of_days <= read_config_option('business_hours_max_days')) {
            for ($day = 0; $day < $num_of_days; $day++) {
                $current_start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $start_bh_time), date('d', $start_bh_time) + $day, date('Y', $start_bh_time));
                $current_end_bh_time   = mktime($bh_end_matches[1], $bh_end_matches[2], 0, date('m', $start_bh_time), date('d', $start_bh_time) + $day, date('Y', $start_bh_time));

                if ($current_start_bh_time < $bh_graph_start) {
                    $current_start_bh_time = $bh_graph_start;
                }

                if ($current_end_bh_time > $bh_graph_end) {
                    $current_end_bh_time = $bh_graph_end;
                }

                $data['graph_defs'] .= 'CDEF:officehours' . $day . '=a,POP,TIME,' . $current_start_bh_time . ',LT,1,0,IF,TIME,' . $current_end_bh_time . ',GT,1,0,IF,MAX,0,GT,0,1,IF' . RRD_NL;
                $data['graph_defs'] .= 'CDEF:dslimit' . $day . '=INF,officehours' . $day . ',*' . RRD_NL;

                if (preg_match('/[0-9A-Fa-f]{6,8}/', read_config_option('business_hours_color'))) {
                    $bh_color = read_config_option('business_hours_color');
                } else {
                    $bh_color = 'ccccccff';
                }

                if (date('N', $current_start_bh_time) < 6) {
                    $data['graph_defs'] .= 'AREA:dslimit' . $day . '#' . $bh_color . RRD_NL;
                }

                if ((date('N', $current_start_bh_time) > 5) && (read_config_option('business_hours_hideWeekends') == '')) {
                    $data['graph_defs'] .= 'AREA:dslimit' . $day . '#' . $bh_color . RRD_NL;
                }
            }
        }
    }

    return $data;
}

/** Keep XPORT rows within the numeric end bound used by graph statistics.
 *
 * @param array<string, mixed> $xport_array Parsed RRDtool export response.
 * @return array<string, mixed> Response with matching row-count and end metadata.
 */
function rrdtool_trim_xport_window(array $xport_array, int|float $export_start, int|float $export_end): array
{
    // XPORT rounds an unaligned end up; statistics use complete samples
    // at or before the requested end. Keep their observed window equal.
    if (isset($xport_array['meta']['end'], $xport_array['meta']['step']) &&
        $xport_array['meta']['step'] > 0 && is_array($xport_array['data'] ?? null)) {
        while ($xport_array['meta']['end'] > $export_end && !empty($xport_array['data'])) {
            array_pop($xport_array['data']);
            $xport_array['meta']['end'] = (string) ($xport_array['meta']['end'] - $xport_array['meta']['step']);
            $xport_array['meta']['rows'] = (string) count($xport_array['data']);
            if (empty($xport_array['data'])) {
                $xport_array['meta']['start'] = (string) $export_start;
                $xport_array['meta']['end'] = (string) $export_end;
            }
        }
    }

    return $xport_array;
}
