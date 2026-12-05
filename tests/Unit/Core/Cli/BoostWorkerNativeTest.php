<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('production Boost owns, supervises and reaps actual worker processes', function ($mode) {
    $master = strpos($mode, 'master-') === 0;
    $masterSuccess = strpos($mode, 'master-success') === 0;
    $prepare = strpos($mode, 'prepare-') === 0;
    $fullRun = $master || $prepare || $mode === 'archive-retry';
    // The child checks the master's hand-off before it touches the database.
    $arguments = $mode === 'child-invalid'
        ? array('--child=1', '--run=not-a-run', '--archive-tables=poller_output_boost_arch_1700000000', '--total-rows=1', '--data-sources=1')
        : array($fullRun ? '--force' : '--help');
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/boost-worker-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    mkdir($dir . '/include', 0700);
    mkdir($dir . '/lib', 0700);
    foreach (array('poller','boost','dsstats','rrdcheck','rrd') as $lib) {
        file_put_contents($dir . '/lib/' . $lib . '.php', '<?php');
    }
    copy($root . '/lib/rrd_maintenance.php', $dir . '/lib/rrd_maintenance.php');
    touch($dir . '/workers.log');
    copy($root . '/poller_boost.php', $dir . '/poller_boost.php');
    $parent = $this->getTestResultObject()->getCodeCoverage();
    $bootstrap = '<?php ';
    if ($parent !== null) {
        $bootstrap .= 'if (in_array("--help",$_SERVER["argv"],true) || in_array("--force",$_SERVER["argv"],true) || in_array("--run=not-a-run",$_SERVER["argv"],true)) {' .
            'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/poller_boost.php', true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/poller_boost.php', true) . ');' .
            'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';}';
    }
    $bootstrap .= 'require ' . var_export($root . '/tests/Fixtures/boost-worker-bootstrap.php', true) . ';';
    file_put_contents($dir . '/include/cli_check.php', $bootstrap);
    try {
        $process = proc_open(array(PHP_BINARY,'-d','pcov.directory=/','-d','pcov.exclude=~/(include/vendor|tests)/~',$dir . '/poller_boost.php',...$arguments), array(1 => array('pipe','w'),2 => array('pipe','w')), $pipes, null, array_merge(getenv(), array('BOOST_FIXTURE' => $dir,'BOOST_MODE' => $mode)));
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($error !== '') {
            throw new RuntimeException($error . $output);
        }
        expect($status)->toBe(($fullRun && !$masterSuccess) || $mode === 'child-invalid' ? 1 : 0);
        $result = $mode === 'child-invalid' ? null : json_decode(file_get_contents($dir . '/result.json'), true);
        $preparationErrors = array(
            'prepare-create' => 'could not create its data source assignment table',
            'prepare-engine' => 'could not make its data source assignment table durable',
            'prepare-reset' => 'could not reset its data source assignment table',
            'prepare-assign' => 'could not assign data sources from archive table',
            'prepare-count' => 'could not count its assigned data sources',
            'prepare-truncated' => 'could not count its assigned data sources',
            'prepare-sources' => 'could not calculate its child data source workloads',
            'prepare-sources-range' => 'data source assignment outside the configured child range',
            'prepare-rows' => 'could not calculate child workloads for archive table',
            'prepare-rows-range' => 'archive workload outside the configured child range',
            'prepare-mismatch' => 'workloads account for 0 rows and 2 of 2 data sources',
        );
        if ($mode === 'child-invalid') {
            expect($output)->toContain('ERROR: Boost child requires a valid run, partition, archive ownership and measured workload')
                ->and(is_file($dir . '/result.json'))->toBeFalse();
        } elseif (isset($preparationErrors[$mode])) {
            // Each failed step stops the run before any worker starts or any archive is dropped.
            expect($result['boost_poller_status'])->toBe('failed - preparation')
                ->and(implode("\n", $result['log']))->toContain($preparationErrors[$mode])
                ->and($result)->not->toHaveKey('dropped_archive');
            expect(file($dir . '/reaped'))->toHaveCount(1);
            if ($mode === 'prepare-truncated') {
                expect($result['log'])->toContain('WARNING: Boost found 1100 retained archive tables; this run claims the oldest 1024.');
            }
        } elseif ($mode === 'master-stale') {
            expect($result['boost_poller_status'])->toBe('failed - stale workers')
                ->and($result['boost_last_run_time'])->toBe(1700000000)
                ->and(implode("\n", $result['log']))->toContain('Child PID 1003 did not stop; leaving it registered.')
                ->and($result)->not->toHaveKey('dropped_archive');
            // The exited and the unsignalable workers are unregistered, then the master; 1003 stays registered.
            $reaped = array_map(static fn(string $line): array => json_decode($line, true), file($dir . '/reaped'));
            expect($reaped)->toHaveCount(3)
                ->and(array_slice($reaped, 0, 2))->toBe(array(array(1, 1001), array(2, 1002)))
                ->and(array_column($reaped, 1))->not->toContain(1003);
        } elseif ($masterSuccess) {
            expect($result['boost_poller_status'])->toStartWith('complete - end time:')
                ->and($result['boost_last_run_time'])->toBeGreaterThan(1700000000)
                ->and($result['stats_boost'])->toContain('RRDUpdates:5')
                ->and($result['dsstats_called'])->toBeTrue()
                ->and($result['rrdcheck_called'])->toBeTrue()
                ->and($result['plugin_hook'])->toBe('boost_poller_bottom')
                ->and($result['dropped_archive'])->toContain('DROP TABLE IF EXISTS `poller_output_boost_arch_');
            expect(file($dir . '/reaped'))->toHaveCount(3);
        } elseif ($master) {
            expect($result['boost_poller_status'])->toStartWith('failed - end time:')
                ->and($result['boost_last_run_time'])->toBe(1700000000)
                ->and($result)->not->toHaveKey('stats_boost');
            expect(file($dir . '/reaped'))->toHaveCount(3);
        } elseif ($mode === 'prepare-failure') {
            expect($result['boost_poller_status'])->toBe('failed - preparation');
            expect(file($dir . '/reaped'))->toHaveCount(1);
        } elseif ($mode === 'output-legacy-lock') {
            expect($result)->toBe(array(-1, true, 60, 0));
        } elseif (strpos($mode, 'output-') === 0) {
            $expected = array('output-empty' => 0, 'output-session-kept' => 0)[$mode] ?? -1;
            $closed = !in_array($mode, array('output-init', 'output-archives', 'output-empty'), true);
            expect($result)->toBe(array($expected, $closed));
        } else {
            expect($result[0])->toBe($mode === 'shutdown' ? null : $mode === 'success');
            expect(file($dir . '/reaped'))->toHaveCount(2);
            foreach ($result[1] as $pid) {
                expect(posix_kill($pid, 0))->toBeFalse();
            }
            if ($mode !== 'shutdown') {
                expect($result[2])->toBeLessThan(5.0)->and($result[3])->toBe($mode === 'success');
            }
        }
        if ($parent !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $child = unserialize(file_get_contents($reports[0]));
            expect($child->filter()->files())->not->toContain($dir . '/poller_boost.php')
                ->and($child->filter()->files())->toContain($root . '/poller_boost.php');
            $parent->merge($child);
        }
    } finally {
        // Child reports carry canonical source paths before merging, so each
        // test owns and removes its complete scratch directory immediately.
        foreach (array('/include','/lib','') as $suffix) {
            foreach (glob($dir . $suffix . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir . $suffix);
        }

    }
})->with(array('success','early-crash','timeout','launch-failure','shutdown','output-init','output-archives','output-empty','output-last','output-legacy-lock','output-select','output-session-set','output-session-lost','output-session-kept','prepare-failure','prepare-create','prepare-engine','prepare-reset','prepare-assign','prepare-count','prepare-truncated','prepare-sources','prepare-sources-range','prepare-rows','prepare-rows-range','prepare-mismatch','master-stale','child-invalid','master-failed-count','master-child-failed','master-invalid-total','master-missing-child','master-success'));
