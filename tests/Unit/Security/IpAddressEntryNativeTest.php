<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The library and ping address validators refuse values that are not scalars
 * and load the address contract on first use. The shipped files run in a
 * child process so their own lines are measured.
 */

test('the address validators refuse non-scalar values and still validate zones', function (string $order, array $expected) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/ip-address-entry-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);

    $coverage = method_exists($this, 'getTestResultObject') ? $this->getTestResultObject()->getCodeCoverage() : null;
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("NETWORK_ADDRESS_ENTRY_TEST_COVERAGE",true);'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }

    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'display_errors=stderr', '-r', $prelude . 'require ' . var_export($root . '/tests/Fixtures/network-address-entry-native.php', true) . ';', $root, $order),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $root
        );
        expect(is_resource($process))->toBeTrue();
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout);

        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize((string) file_get_contents($reports[0])));
        }

        expect(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
    } finally {
        foreach (glob($dir . '/*') ?: array() as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})->with(array(
    'ping validator first' => array('ping-first', array('ping_array_before_load' => false, 'ping_zone' => true, 'ping_object' => false)),
    'library validator first' => array('library-first', array('library_zone' => true, 'library_array' => false, 'library_null' => false, 'library_bad_zone' => false)),
));
