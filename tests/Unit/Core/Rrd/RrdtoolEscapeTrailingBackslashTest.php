<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Legend and comment text can come from device fields. RRDtool reads a
 * backslash before ':' as an escaped colon, so text ending in a backslash
 * would merge with the next graph argument field.
 */

namespace RrdtoolEscapeTrailingBackslashTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\rrdtool_escape_string')) {
    $source = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, 'rrdtool_escape_string')); // nosemgrep: php.lang.security.eval-use.eval-use
}

test('escaped text never ends in a backslash that would escape the next separator', function (string $text, bool $ignore_percent, string $expected) {
    $escaped = rrdtool_escape_string($text, $ignore_percent);

    expect($escaped)->toBe($expected)
        ->and(str_ends_with($escaped, '\\'))->toBeFalse();
})->with(array(
    'one trailing backslash' => array('Uplink \\', true, 'Uplink '),
    'several trailing backslashes' => array('Uplink\\\\\\', false, 'Uplink'),
    'inner backslash kept' => array('C:\\rrd', true, 'C\\:\\rrd'),
    'trailing colon still escaped' => array('Total:', true, 'Total\\:'),
));
