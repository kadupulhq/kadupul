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
    $this->root = sys_get_temp_dir() . '/debug-file-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/log', 0700, true);
});

afterEach(function () {
    foreach (glob($this->root . '/{log/*,*}', GLOB_BRACE) ?: array() as $path) {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        }
    }
    rmdir($this->root . '/log');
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
