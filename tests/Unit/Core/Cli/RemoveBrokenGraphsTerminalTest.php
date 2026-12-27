<?php
// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('graph cleanup uses the default width without probing redirected input', function (): void {
    $source = file_get_contents(dirname(__DIR__, 4) . '/cli/remove_broken_graphs.php');
    $start = strpos($source, '$columns =');
    $end = strpos($source, 'if (cacti_sizeof($parms))', $start);
    $program = '$config = ["cacti_server_os" => "unix"];' . substr($source, $start, $end - $start) . 'echo $columns;';
    $directory = sys_get_temp_dir() . '/graph-tty-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        file_put_contents($directory . '/stty', "#!/bin/sh\necho '24 120'\n");
        chmod($directory . '/stty', 0700);
        $process = proc_open([PHP_BINARY, '-r', $program], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, ['PATH' => $directory]);
        expect(is_resource($process))->toBeTrue();
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0);
        expect($errors)->toBe('');
        expect($output)->toBe('80');
    } finally {
        unlink($directory . '/stty');
        rmdir($directory);
    }
});
