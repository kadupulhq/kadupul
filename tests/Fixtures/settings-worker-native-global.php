<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// include/global.php for the settings worker in a disposable root: the shared
// installation fixture, then the libraries production include/global.php also
// loads for settings.php: collector replication and the SNMP agent cache. With a local DSN the worker runs as remote Data Collector 2, whose
// path settings live in its own database.
require __DIR__ . '/browser-realm-denial-global.php';
require_once $sourceRoot . '/lib/mib_cache.php';
require_once $sourceRoot . '/lib/poller.php';
require_once $sourceRoot . '/lib/snmpagent.php';
$settingsLocalDsn = getenv('KADUPUL_SETTINGS_LOCAL_DSN');
if (is_string($settingsLocalDsn) && $settingsLocalDsn !== '') {
    $config['poller_id'] = 2;
    $local_db_cnn_id = new PDO($settingsLocalDsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
unset($settingsLocalDsn);
