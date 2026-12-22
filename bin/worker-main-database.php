<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Makes the main database the default connection of a worker that writes from a
// remote collector. Like include/global.php, it works on the variables of the
// worker that requires it, after that bootstrap. Returns false while the main
// server cannot be reached, and the worker must then stop: its default
// connection is still the collector's own copy.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!isset($rdatabase_hostname) || $rdatabase_hostname === '' || ($config['poller_id'] ?? 1) <= 1) {
    return true;
}
if (($config['connection'] ?? 'online') !== 'online') {
    return false;
}
$remote = is_object($remote_db_cnn_id ?? null)
    ? $remote_db_cnn_id
    : db_connect_real(
        $rdatabase_hostname,
        $rdatabase_username,
        $rdatabase_password,
        $rdatabase_default,
        $rdatabase_type,
        $rdatabase_port,
        $rdatabase_retries ?? 2,
        $rdatabase_ssl,
        $rdatabase_ssl_key,
        $rdatabase_ssl_cert,
        $rdatabase_ssl_ca,
    );
if (!is_object($remote)) {
    return false;
}
$database_default = $rdatabase_default;
$database_hostname = $rdatabase_hostname;
$database_username = $rdatabase_username;
$database_password = $rdatabase_password;
$database_port = $rdatabase_port;
$database_ssl = $rdatabase_ssl;
$database_ssl_key = $rdatabase_ssl_key;
$database_ssl_cert = $rdatabase_ssl_cert;
$database_ssl_ca = $rdatabase_ssl_ca;
$database_sessions["$database_hostname:$database_port:$database_default"] = $remote;

return true;
