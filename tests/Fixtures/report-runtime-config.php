<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Copied only into ReportWorkerNativeTest's own worker root as include/config.php.
// Credentials stay in the native test environment, never in this fixture.
$reportDsn = getenv('KADUPUL_TEST_MYSQL_DSN');
$reportSchema = getenv('KADUPUL_REPORT_TEST_SCHEMA');
if (!is_string($reportDsn) || !str_starts_with($reportDsn, 'mysql:') || !is_string($reportSchema)
    || preg_match('/^report_worker_[a-f0-9]{16}$/D', $reportSchema) !== 1) {
    throw new RuntimeException('An exclusively task-owned native report fixture is required.');
}
$reportOptions = [];
foreach (explode(';', substr($reportDsn, 6)) as $part) {
    $pair = explode('=', $part, 2);
    if (count($pair) === 2) {
        $reportOptions[$pair[0]] = $pair[1];
    }
}
$database_type = 'mysql';
$database_default = $reportSchema;
$database_hostname = $reportOptions['unix_socket'] ?? $reportOptions['host'] ?? '';
$database_port = (int) ($reportOptions['port'] ?? 3306);
$database_username = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
$database_password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
$database_ssl = false;
$poller_id = 1;
$url_path = '/fixture/';
$cacti_session_name = 'BrowserRealmDenialFixture';
