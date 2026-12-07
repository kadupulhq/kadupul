<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The master hands workers an explicit archive list and a partition count.
 * Load the shipped lib/boost.php in a child, not an extracted copy, so the
 * limits workers enforce are the ones measured here.
 */
test('production Boost clamps its partition count and bounds an archive hand-off', function () {
    $root = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir() . '/boost-archive-list-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $script = '<?php ';
    if ($coverage !== null) {
        $script .= 'define("RRD_TEST_COVERAGE_DIRECTORY",__DIR__);require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $script .= 'require ' . var_export($root . '/lib/boost.php', true) . ';';
    $script .= <<<'PROBE'
$names = array_map(static fn(int $index): string => 'poller_output_boost_arch_' . $index, range(1, 1025));
echo json_encode(array(
    'clamp' => array_map('boost_clamp_parallel', array('0', '-3', '', 'x', '1', '4')),
    'limit' => count(boost_parse_archive_table_list(implode(',', array_slice($names, 0, 1024)))),
    'over' => boost_parse_archive_table_list(implode(',', $names)),
    'duplicate' => boost_parse_archive_table_list('poller_output_boost_arch_1,poller_output_boost_arch_1'),
    'foreign' => boost_parse_archive_table_list('poller_output_boost_arch_1,settings'),
    'empty' => array(boost_parse_archive_table_list(''), boost_parse_archive_table_list(null)),
));
PROBE;
    try {
        file_put_contents($directory . '/probe.php', $script);
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $directory . '/probe.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)->and($error)->toBe('');
        expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toBe(array(
            // An unset, zero, negative or non-numeric setting runs one partition.
            'clamp' => array(1, 1, 1, 1, 1, 4),
            'limit' => 1024,
            'over' => false,
            'duplicate' => false,
            'foreign' => false,
            'empty' => array(false, false),
        ));
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $child = unserialize(file_get_contents($reports[0]));
            expect($child->filter()->files())->toContain($root . '/lib/boost.php');
            $coverage->merge($child);
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});
