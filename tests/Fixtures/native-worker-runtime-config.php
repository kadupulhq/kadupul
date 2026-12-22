<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Copied only into a task-owned candidate's include/config.php. Credentials
// remain in the native test environment, never in this fixture source.
$proofDsn = getenv('KADUPUL_TEST_MYSQL_DSN');
$proofSchema = getenv('KADUPUL_NATIVE_WORKER_TEST_SCHEMA');
if (!is_string($proofDsn) || !str_starts_with($proofDsn, 'mysql:') || !is_string($proofSchema)
    || preg_match('/^kadupul_(?:graph_template|graph_editor|aggregate_graph|graph_create|user_admin|user_group|tree_node|rule_preview)_[a-f0-9]{16}$/D', $proofSchema) !== 1) {
    throw new RuntimeException('An exclusively task-owned native worker fixture is required.');
}
$proofOptions = [];
foreach (explode(';', substr($proofDsn, 6)) as $part) {
    $pair = explode('=', $part, 2);
    if (count($pair) === 2) {
        $proofOptions[$pair[0]] = $pair[1];
    }
}
$database_type = 'mysql';
$database_default = $proofSchema;
$database_hostname = $proofOptions['unix_socket'] ?? $proofOptions['host'] ?? '';
$database_port = (int) ($proofOptions['port'] ?? 3306);
$database_username = getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root';
$database_password = getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '';
$database_ssl = false;
// A collector other than the primary refuses every operation; the test selects one through the environment.
$poller_id = (int) (getenv('KADUPUL_NATIVE_WORKER_TEST_POLLER') ?: 1);
$url_path = '/fixture/';
if ($poller_id > 1) {
    // The bootstrap of a collector also needs the primary's connection; here it is the same schema.
    $rdatabase_type = $database_type;
    $rdatabase_default = $database_default;
    $rdatabase_hostname = $database_hostname;
    $rdatabase_port = $database_port;
    $rdatabase_username = $database_username;
    $rdatabase_password = $database_password;
    $rdatabase_ssl = false;
}
