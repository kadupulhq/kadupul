<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Developer debug output used to go to fixed names in the shared temporary
 * directory. cacti_debug_file_append() writes inside the log directory instead
 * and will not follow a link placed at the file name.
 */

namespace DebugFileLocationTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\cacti_debug_file_append')) {
    $source = file_get_contents(dirname(__DIR__, 4) . '/lib/database.php');

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, 'cacti_debug_file_append')); // nosemgrep: php.lang.security.eval-use.eval-use
}

beforeEach(function () {
    $this->savedConfig = $GLOBALS['config'] ?? null;
    $this->root = sys_get_temp_dir() . '/debug-file-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/log', 0700, true);
});

afterEach(function () {
    if ($this->savedConfig === null) {
        unset($GLOBALS['config']);
    } else {
        $GLOBALS['config'] = $this->savedConfig;
    }
    // Plain globs: GLOB_BRACE is not available on every libc (musl).
    foreach (array($this->root . '/log', $this->root . '/custom') as $directory) {
        foreach (array_merge(glob($directory . '/*') ?: array(), glob($directory . '/.*') ?: array()) as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
    foreach (glob($this->root . '/*') ?: array() as $path) {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        }
    }
    rmdir($this->root);
});

test('debug output is appended inside the log directory', function () {
    cacti_debug_file_append('cacti-sql.log', "first\n", $this->root . '/log');
    cacti_debug_file_append('../cacti-sql.log', "second\n", $this->root . '/log');

    expect(file_get_contents($this->root . '/log/cacti-sql.log'))->toBe("first\nsecond\n")
        ->and(file_exists($this->root . '/cacti-sql.log'))->toBeFalse();
});

test('a link at the debug file name is not followed', function () {
    file_put_contents($this->root . '/target', 'unchanged');
    symlink($this->root . '/target', $this->root . '/log/cacti-option.log');

    cacti_debug_file_append('cacti-option.log', 'appended', $this->root . '/log');

    expect(file_get_contents($this->root . '/target'))->toBe('unchanged');
});

test('the configured log file directory is used when no directory is given', function () {
    mkdir($this->root . '/custom', 0700);
    $GLOBALS['config'] = array('base_path' => $this->root, 'config_options_array' => array('path_cactilog' => $this->root . '/custom/cacti.log'));

    cacti_debug_file_append('cacti-sql.log', "configured\n");

    expect(file_get_contents($this->root . '/custom/cacti-sql.log'))->toBe("configured\n")
        ->and(file_exists($this->root . '/log/cacti-sql.log'))->toBeFalse();
});

test('the log path the request already resolved wins over the stored setting', function () {
    mkdir($this->root . '/custom', 0700);
    $GLOBALS['config'] = array('base_path' => $this->root, 'log_path' => $this->root . '/custom/cacti.log',
        'config_options_array' => array('path_cactilog' => $this->root . '/missing/cacti.log'));

    cacti_debug_file_append('cacti-sql.log', "resolved\n");

    expect(file_get_contents($this->root . '/custom/cacti-sql.log'))->toBe("resolved\n");
});

test('the installation log directory is used when no log file is configured or its directory is missing', function () {
    $GLOBALS['config'] = array('base_path' => $this->root, 'config_options_array' => array('path_cactilog' => $this->root . '/missing/cacti.log'));
    cacti_debug_file_append('cacti-sql.log', "one\n");
    $GLOBALS['config'] = array('base_path' => $this->root);
    cacti_debug_file_append('cacti-sql.log', "two\n");

    expect(file_get_contents($this->root . '/log/cacti-sql.log'))->toBe("one\ntwo\n");
});

test('a link at the debug file name in the configured directory is not followed', function () {
    mkdir($this->root . '/custom', 0700);
    file_put_contents($this->root . '/target', 'unchanged');
    symlink($this->root . '/target', $this->root . '/custom/cacti-sql.log');
    $GLOBALS['config'] = array('base_path' => $this->root, 'log_path' => $this->root . '/custom/cacti.log');

    cacti_debug_file_append('cacti-sql.log', 'appended');

    expect(file_get_contents($this->root . '/target'))->toBe('unchanged');
});

test('the end-to-end leak checks read the debug file where it is written', function () {
    $root = dirname(__DIR__, 3) . '/Symfony/';
    foreach (array('device_creation_review_scenarios.py', 'device_bulk_snmp_scenarios.py') as $file) {
        $source = file_get_contents($root . $file);
        expect($source)->not->toContain('sys_get_temp_dir')
            ->and($source)->toContain('dirname(cacti_log_file())');
    }
    // The creation scenario turns SQL debugging on, so a missing file there is a failure.
    expect(file_get_contents($root . 'device_creation_review_scenarios.py'))->toContain('echo "absent"')
        ->and(file_get_contents($root . 'device_creation_review_scenarios.py'))->toContain("result['stdout'] == 'clean'");
    // The bulk scenario writes no debug output of its own, so it probes the writer and fails if the probe is not found.
    expect(file_get_contents($root . 'device_bulk_snmp_scenarios.py'))->toContain('db_echo_sql("bulk-leak-check-probe', 'echo "absent"');
});
