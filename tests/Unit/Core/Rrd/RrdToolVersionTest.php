<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('installer selects the closest supported RRDtool release', function (string $installed, string $expected) {
    $binary = tempnam(sys_get_temp_dir(), 'rrd-version-');
    try {
        file_put_contents($binary, "#!/bin/sh\necho 'RRDtool $installed  Copyright'\n");
        chmod($binary, 0700);

        // Each detection must start with an empty static version cache.
        $probe = <<<'PHP'
chdir($argv[2]);
$config = ['base_path' => getcwd(), 'poller_id' => 1, 'connection' => 'local', 'is_web' => false, 'url_path' => '/', 'cacti_server_os' => 'unix',
    'config_options_array' => ['path_rrdtool' => $argv[1], 'rrdtool_version' => '1.8.0', 'path_spine' => '', 'reports_allow_ln' => '']];
function __($text, ...$arguments) { return $text; }
function __x($context, $text, ...$arguments) { return $text; }
function get_auth_realms() { return []; }
function api_plugin_hook(...$arguments) {}
require 'lib/functions.php';
require 'include/global_constants.php';
require 'include/global_arrays.php';
echo get_installed_rrdtool_version();
PHP;
        $process = proc_open([PHP_BINARY, '-r', $probe, $binary, dirname(__DIR__, 4)], [1 => ['pipe', 'w']], $pipes);
        $selected = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        expect(proc_close($process))->toBe(0);
        expect($selected)->toBe($expected);
    } finally {
        unlink($binary);
    }
})->with([
    ['1.7.2', '1.7.2'],
    ['1.8.0', '1.8.0'],
    ['1.9.3', '1.9.0'],
    ['1.10.1', '1.10.0'],
    ['1.11.0', '1.11.0'],
    ['1.12.2', '1.11.0'],
]);
