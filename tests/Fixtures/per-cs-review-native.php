<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$mode = $argv[1];
$directory = $argv[2];
if (($argv[4] ?? '') === 'coverage') {
    define('PER_CS_REVIEW_TEST_COVERAGE', true);
    define('RRD_TEST_COVERAGE_DIRECTORY', $directory);
    if ($mode === 'csrf') {
        define('RRD_TEST_CLI_COVERAGE_COPY', $directory . '/cli/refresh_csrf.php');
        define('RRD_TEST_CLI_COVERAGE_SOURCE', $root . '/cli/refresh_csrf.php');
    }
    require __DIR__ . '/rrd-process-coverage.php';
}
$config = array('base_path' => $directory, 'library_path' => $directory . '/lib', 'rra_path' => $directory, 'url_path' => '/kadupul/');
if ($mode === 'clog') {
    set_error_handler(static function ($severity, $message) {
        throw new RuntimeException($message);
    });
    $calls = array();
    function get_data_source_title($id)
    {
        $GLOBALS['calls'][] = $id;
        return 'Title ' . $id;
    }
    require $root . '/lib/clog_webapi.php';
    $result = array(clog_get_datasource_titles(array(7, 7, 8)), clog_get_datasource_titles(7), $calls);
    define('NATIVE_COVERAGE_COMPLETED', array('clog-production-observed'));
    echo json_encode($result);
    exit;
}

function cacti_sizeof($value)
{
    return is_array($value) ? count($value) : 0;
}
if ($mode === 'csrf') {
    function get_cacti_cli_version()
    {
        define('NATIVE_COVERAGE_COMPLETED', array('csrf-production-observed'));
        return 'fixture-version';
    }
    define('COPYRIGHT_YEARS', '2026');
    $_SERVER['argv'] = array('refresh_csrf.php', $argv[3]);
    require $directory . '/cli/refresh_csrf.php';
    throw new RuntimeException('Metadata request reached secret rotation');
}

throw new RuntimeException('Unknown review scenario: ' . $mode);
