<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

function graph_view_setting_output(string $setting, string $stored, string $file): string
{
    $source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
    $pattern = '/<\?php (print [^?]*read_user_setting\(\'' . preg_quote($setting, '/') . '\'\)[^?]*;)\?>/';

    expect(preg_match_all($pattern, $source, $matches))->toBeGreaterThan(0);

    $program = 'function read_user_setting($name, $default = false, $force = false, $user = 0) { return $GLOBALS["argv"][1]; }' . "\n" . implode("\n", $matches[1]);

    $pipes = array();
    $process = proc_open(
        array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $stored),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    expect($stderr)->toBe('');

    return $stdout;
}

test('all graph refresh outputs tolerate a nonnumeric stored value', function (string $file) {
    expect(graph_view_setting_output('page_refresh', 'invalid', $file))->toBe($file === 'lib/html.php' ? '00' : '0');
})->with(array('lib/html.php', 'lib/html_graph.php'));
