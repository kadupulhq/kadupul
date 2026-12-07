<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The log exclusion filter hides lines from users who are not log
 * administrators. When the pattern fails on a line instead of matching or
 * not matching, the line stays hidden.
 */

namespace ClogExcludeFailureTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\clog_line_is_excluded')) {
    $source = file_get_contents(dirname(__DIR__, 4) . '/lib/clog_webapi.php');

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, 'clog_line_is_excluded')); // nosemgrep: php.lang.security.eval-use.eval-use
}

beforeEach(function () {
    $this->savedIni = array('pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'));
});

afterEach(function () {
    foreach ($this->savedIni as $name => $value) {
        ini_set($name, $value);
    }
});

test('the exclusion filter hides matching lines and keeps the rest', function () {
    expect(clog_line_is_excluded('/SNMP community/', 'SNMP community changed'))->toBeTrue()
        ->and(clog_line_is_excluded('/SNMP community/', 'Poller finished'))->toBeFalse();
});

test('a line the exclusion pattern fails on stays hidden', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '10');

    expect(clog_line_is_excluded('/(a+)+c$/', str_repeat('a', 30) . 'bc'))->toBeTrue()
        ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR);
});
