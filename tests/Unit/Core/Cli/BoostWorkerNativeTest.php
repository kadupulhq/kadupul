<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('production Boost owns, supervises and reaps actual worker processes', function ($mode) {
    $master = strpos($mode, 'master-') === 0;
    $masterSuccess = strpos($mode, 'master-success') === 0;
    $prepare = strpos($mode, 'prepare-') === 0;
    $fullRun = $master || $prepare || $mode === 'archive-retry';
    // The child checks the master's hand-off before it touches the database.
    $childRun = $mode === 'child-valid' ? str_repeat('c', 32) : 'not-a-run';
    $arguments = strpos($mode, 'child-') === 0
        ? array('--child=1', '--run=' . $childRun, '--archive-tables=poller_output_boost_arch_1700000000', '--total-rows=1', '--data-sources=1')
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
    if ($mode === 'master-success-queue') {
        // A kernel whose dispatcher records the hand-off instead of queueing it.
        mkdir($dir . '/config', 0700);
        file_put_contents($dir . '/config/bootstrap.php', '<?php return new class {
            public function boot(): void {}
            public function shutdown(): void {}
            public function getContainer(): object { return $this; }
            public function get(string $id): object { $GLOBALS["settings_written"]["dispatcher"] = $id; return $this; }
            public function dispatch(string $run, array $workloads, object $archives): void {
                $GLOBALS["settings_written"]["dispatched"] = array($workloads, $archives->tables);
            }
        };');
    }
    $parent = $this->getTestResultObject()->getCodeCoverage();
    $bootstrap = '<?php ';
    if ($parent !== null) {
        $bootstrap .= 'if (in_array("--help",$_SERVER["argv"],true) || in_array("--force",$_SERVER["argv"],true) || getenv("BOOST_CHILD_COVERAGE") === "1") {' .
            'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/poller_boost.php', true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/poller_boost.php', true) . ');' .
            'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';}';
    }
    $bootstrap .= 'require ' . var_export($root . '/tests/Fixtures/boost-worker-bootstrap.php', true) . ';';
    file_put_contents($dir . '/include/cli_check.php', $bootstrap);
    try {
        $process = proc_open(array(PHP_BINARY,'-d','pcov.directory=/','-d','pcov.exclude=~/(include/vendor|tests)/~',$dir . '/poller_boost.php',...$arguments), array(1 => array('pipe','w'),2 => array('pipe','w')), $pipes, null, array_merge(getenv(), array('BOOST_FIXTURE' => $dir,'BOOST_MODE' => $mode,'BOOST_CHILD_COVERAGE' => strpos($mode, 'child-') === 0 ? '1' : '0')));
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($error !== '') {
            throw new RuntimeException($error . $output);
        }
        expect($status)->toBe(($fullRun && !$masterSuccess) || in_array($mode, array('child-invalid', 'child-valid'), true) ? 1 : 0);
        $result = strpos($mode, 'child-') === 0 ? null : json_decode(file_get_contents($dir . '/result.json'), true);
        $preparationErrors = array(
            'prepare-create' => 'could not create its data source assignment table',
            'prepare-engine' => 'could not make its data source assignment table durable',
            'prepare-reset' => 'could not reset its data source assignment table',
            'prepare-assign' => 'could not assign data sources from archive table',
            'prepare-count' => 'could not count its assigned data sources',
            'prepare-truncated' => 'could not count its assigned data sources',
            'prepare-budget-count' => 'could not count the rows of archive table: poller_output_boost_arch_',
            'prepare-sources' => 'could not calculate its child data source workloads',
            'prepare-sources-range' => 'data source assignment outside the configured child range',
            'prepare-rows' => 'could not calculate child workloads for archive table',
            'prepare-rows-range' => 'archive workload outside the configured child range',
            'prepare-mismatch' => 'workloads account for 0 rows and 2 of 2 data sources',
            'prepare-rotate' => 'could not create its replacement live output table',
        );
        if ($mode === 'child-valid') {
            // A valid hand-off writes the partition's status row for its own run.
            expect(json_decode(file_get_contents($dir . '/child-status.json'), true))->toBe(array(str_repeat('c', 32), 1, -1));
        } elseif ($mode === 'helpers') {
            expect($result['results'])->toBe(array(
                'drop-invalid' => false,
                'drop-failed' => false,
                'launch-invalid' => array(),
                'rotate-create' => false,
                'rotate-cleanup' => false,
                'rotate-rename' => false,
                'rotate-exhausted' => false,
                'budget-off' => array(array('poller_output_boost_arch_1', 'poller_output_boost_arch_2'), array()),
                'budget-fit' => array(array('poller_output_boost_arch_1', 'poller_output_boost_arch_2'), array('6', '4')),
                'budget-next-too-big' => array(array('poller_output_boost_arch_1'), array('6', '3')),
                'budget-oldest-too-big' => array(array('poller_output_boost_arch_1'), array('6')),
                // Anything but a whole number from 1 up leaves the claim unbounded.
                'budget-setting' => array(1000000, 5, 0, 0, 0, 0, 0, 0, 0, 0),
                'budget-empty' => array(array('poller_output_boost_arch_1', 'poller_output_boost_arch_2'), array('6', '6')),
                'launch-workload' => array(array(false, -1)),
                'carry-invalid' => false,
                'carry-listing' => false,
                'carry-newer' => true,
                'carry-target' => array('INSERT IGNORE INTO `poller_output_boost_arch_2` (local_data_id, rrd_name, time, output) SELECT local_data_id, rrd_name, time, output FROM `poller_output_boost_arch_1` WHERE local_data_id IN (?)'),
                'metadata-failed' => false,
                'metadata-null' => array(7 => array('rrd_path' => '/rra/7.rrd', 'rrd_template' => 'value')),
                'range-invalid' => -1,
                'range-metadata' => -1,
                // Both rows of the removed source are consumed and none is written.
                'range-removed' => 2,
                'range-lock' => -1,
            ))->and(array_slice($result['log'], 0, 7))->toBe(array(
                'ERROR: Boost refusing to drop an invalid archive ownership set.',
                'ERROR: Boost could not drop its completed archive ownership set.',
                'ERROR: Boost refusing to launch children without valid ownership and workloads.',
                'ERROR: Boost could not create its replacement live output table.',
                'ERROR: Boost could not remove a failed replacement output table.',
                'ERROR: Boost could not atomically rotate the live output table.',
                'ERROR: Boost could not allocate a unique archive table name.',
            ))->and($result['log'])->toContain('ERROR: Boost child 1 has an invalid measured workload.')
                ->and($result['log'])->toContain('ERROR: Boost writer lock attempts exhausted for data source 7; queued samples retained');
        } elseif ($mode === 'child-invalid') {
            expect($output)->toContain('ERROR: Boost child requires a valid run, partition, archive ownership and measured workload')
                ->and(is_file($dir . '/result.json'))->toBeFalse();
        } elseif (isset($preparationErrors[$mode])) {
            // Each failed step stops the run before any worker starts or any archive is dropped.
            expect($result['boost_poller_status'])->toBe('failed - preparation')
                ->and(implode("\n", $result['log']))->toContain($preparationErrors[$mode])
                ->and($result)->not->toHaveKey('dropped_archive');
            expect(file($dir . '/reaped'))->toHaveCount(1);
            if ($mode === 'prepare-truncated') {
                expect($result['log'])->toContain('WARNING: Boost found 1100 retained archive tables; this run claims the oldest 1024 within its table and queued row limits.');
            }
        } elseif ($mode === 'master-stale') {
            expect($result['boost_poller_status'])->toBe('failed - stale workers')
                ->and($result['boost_last_run_time'])->toBe(1700000000)
                ->and(implode("\n", $result['log']))->toContain('Child PID 1003 did not stop; leaving it registered.')
                ->and($result)->not->toHaveKey('dropped_archive');
            // The exited and the unsignalable workers are unregistered, then the master; 1003 stays registered.
            $reaped = array_map(static fn(string $line): array => json_decode($line, true), file($dir . '/reaped'));
            expect($reaped)->toHaveCount(4)
                ->and(array_slice($reaped, 0, 2))->toBe(array(array(1, 1001), array(2, 1002)))
                ->and($reaped[2])->toBe(array(4, 1004))
                ->and(array_column($reaped, 1))->not->toContain(1003);
        } elseif ($masterSuccess) {
            expect($result['boost_poller_status'])->toStartWith('complete - end time:')
                ->and($result['boost_last_run_time'])->toBeGreaterThan(1700000000)
                ->and($result['stats_boost'])->toContain('RRDUpdates:5')
                ->and($result['dsstats_called'])->toBeTrue()
                ->and($result['rrdcheck_called'])->toBeTrue()
                ->and($result['plugin_hook'])->toBe('boost_poller_bottom')
                ->and($result['dropped_archive'])->toContain('DROP TABLE IF EXISTS `poller_output_boost_arch_');
            if ($mode === 'master-success-queue') {
                // Queue mode hands both measured partitions and the claimed archive to Messenger and forks nothing.
                expect($result['dispatcher'])->toBe('Kadupul\\Graphing\\Infrastructure\\Symfony\\BoostPartitionDispatcher')
                    ->and($result['dispatched'][0])->toBe(array(1 => array('total_rows' => 1, 'data_sources' => 1), 2 => array('total_rows' => 1, 'data_sources' => 1)))
                    ->and($result['dispatched'][1])->toHaveCount(1)
                    ->and($result['dropped_archive'])->toBe('DROP TABLE IF EXISTS `' . $result['dispatched'][1][0] . '`');
                expect(file($dir . '/reaped'))->toHaveCount(1);
            } else {
                expect(file($dir . '/reaped'))->toHaveCount(3);
            }
            if ($mode === 'master-success-reset') {
                // A failed reset after the drop is a warning; the run still completes.
                expect($result['log'])->toContain('WARNING: Boost could not reset its completed data source assignment table.');
            }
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
        foreach (array('/include','/lib','/config','') as $suffix) {
            if (!is_dir($dir . $suffix)) {
                continue;
            }
            foreach (glob($dir . $suffix . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir . $suffix);
        }

    }
})->with(array('success','early-crash','timeout','launch-failure','shutdown','output-init','output-archives','output-empty','output-last','output-legacy-lock','output-select','output-session-set','output-session-lost','output-session-lost-late','output-session-kept','prepare-failure','prepare-create','prepare-engine','prepare-reset','prepare-assign','prepare-count','prepare-truncated','prepare-budget-count','prepare-sources','prepare-sources-range','prepare-rows','prepare-rows-range','prepare-mismatch','prepare-rotate','master-stale','child-invalid','child-valid','helpers','master-success-queue','master-success-reset','master-failed-count','master-child-failed','master-invalid-total','master-missing-child','master-success'));
