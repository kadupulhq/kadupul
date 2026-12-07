<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/** Runs the production archive consumer in a child and returns its recorded effects. */
function boost_archive_run($coverage, $mode, bool $renamed = false, array $environment = array())
{
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/boost-archive-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    mkdir($dir . '/include', 0700);
    mkdir($dir . '/lib', 0700);
    foreach (array('poller', 'boost', 'dsstats', 'rrdcheck', 'rrd') as $library) {
        file_put_contents($dir . '/lib/' . $library . '.php', '<?php');
    }
    $entrypoint = $dir . ($renamed ? '/poller.php' : '/poller_boost.php');
    copy($root . '/poller_boost.php', $entrypoint);
    $bootstrap = '<?php ';
    if ($coverage !== null) {
        $bootstrap .= 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($entrypoint, true) . ');' .
            'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/poller_boost.php', true) . ');' .
            'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $bootstrap .= 'require ' . var_export($root . '/tests/Fixtures/boost-archive-bootstrap.php', true) . ';';
    file_put_contents($dir . '/include/cli_check.php', $bootstrap);
    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $entrypoint, '--help'),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            null,
            array_merge(getenv(), $environment, array('BOOST_FIXTURE' => $dir, 'BOOST_MODE' => $mode))
        );
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
        $result = json_decode(file_get_contents($dir . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $child = unserialize(file_get_contents($reports[0]));
            expect($child->filter()->files())->not->toContain($entrypoint)
                ->and($child->filter()->files())->toContain($root . '/poller_boost.php');
            $coverage->merge($child);
            $result['scratch_directory'] = $dir;
        }
        return $result;
    } finally {
        // The merged report no longer references the copied entrypoint.
        foreach (array('/include', '/lib', '') as $suffix) {
            foreach (glob($dir . $suffix . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir . $suffix);
        }

    }
}

test('the scheduled Boost writer normalizes scalar and both MULTI sample mappings without deleting archive rows', function ($sample, $expected, $format) {
    $result = boost_archive_run(
        $this->getTestResultObject()->getCodeCoverage(),
        'finite-sample',
        false,
        array('BOOST_SAMPLE' => $sample, 'BOOST_FORMAT' => $format)
    );

    expect($result['result'])->toBe($format === 'scalar' ? 2 : 1)
        ->and($result['updates'][0][2])->toBe('1699999800:' . $expected . ':7')
        ->and($result['metadata_fallbacks'])->toBe(0)
        ->and(array_filter($result['writes'], fn($write) => str_starts_with($write[0], 'DELETE')))->toBe([]);
})->with(array(
    array('1e999', 'U'), array('-1e999', 'U'), array('0', '0'),
    array('-1.5', '-1.5'), array('1e3', '1e3'), array('U', 'U'),
))->with(array('scalar', 'cached', 'uncached'));

test('scheduled Boost returns failed sources to the live queue and leaves archive rows to the parent', function ($mode) {
    $result = boost_archive_run($this->getTestResultObject()->getCodeCoverage(), $mode);
    $failed = in_array($mode, array('next-id-failure', 'split-failure', 'last-failure', 'lookup-failure', 'carry-failure'), true);
    expect($result['result'])->toBe($mode === 'carry-failure' ? -1 : 2)
        ->and($result['handler_restored'])->toBeTrue();
    $deletes = array_values(array_filter($result['writes'], fn($write) => str_starts_with($write[0], 'DELETE')));
    expect($deletes)->toBe([])
        ->and($result['updates'])->toHaveCount($mode === 'next-id-failure' ? 2 : 1)
        ->and($result['metadata_fallbacks'])->toBe(in_array($mode, array('lookup-failure', 'deleted-source'), true) ? 1 : 0);
    if ($mode === 'lookup-failure') {
        expect(array_column($result['updates'], 0))->toBe(array(43));
    }

    // Only the failed source's samples are copied, from every owned archive, into the live queue.
    $returned = array_values(array_filter($result['writes'], fn($write) => str_starts_with($write[0], 'INSERT IGNORE INTO `poller_output_boost`')));
    expect($returned)->toHaveCount($failed ? 1 : 0);
    if ($failed) {
        expect($returned[0][0])->toContain('FROM `poller_output_boost_arch_fixture`')
            ->and($returned[0][1])->toBe(array(42));
    }

    // A refusal with a reason is bounded by the dead-letter policy in the live queue;
    // a lost reply or a failed lookup is not a refusal.
    expect($result['dead_letters'])->toBe(in_array($mode, array('next-id-failure', 'split-failure'), true)
        ? array(array(42, 'sample-42.rrd', "unknown DS name 'value'", array('poller_output_boost'))) : array());
    $returnedMessages = array_values(array_filter($result['messages'], fn($message) => str_contains($message, 'Local Data IDs 42')));
    expect($returnedMessages)->toBe(match (true) {
        $mode === 'carry-failure' => array('ERROR: Boost could not carry forward samples for Local Data IDs 42; owned archives retained for retry.'),
        $failed => array('WARNING: Boost returned samples for Local Data IDs 42 to poller_output_boost after RRD update failures.'),
        default => array(),
    });
})->with(array('next-id-failure', 'split-failure', 'last-failure', 'lookup-failure', 'carry-failure', 'deleted-source', 'success'));

test('unmapped MULTI and invalid Boost outputs are acknowledged without an RRD write', function () {
    $result = boost_archive_run($this->getTestResultObject()->getCodeCoverage(), 'multi');
    $invalid = array_values(array_filter($result['messages'], fn($message) => str_starts_with($message, 'WARNING: Invalid output! MULTI DS')));
    expect($result['result'])->toBe(4)
        ->and($result['updates'])->toBe(array())
        ->and($result['dead_letters'])->toBe(array())
        ->and($invalid)->toHaveCount(2)
        ->and(array_filter($result['writes'], fn($write) => str_starts_with($write[0], 'DELETE')))->toBe([]);
});


test('a renamed Boost entrypoint reports the original source and removes its scratch directory', function () {
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $result = boost_archive_run($coverage, 'success', true);
    expect($result['result'])->toBe(2);
    if ($coverage !== null) {
        expect(is_dir($result['scratch_directory']))->toBeFalse();
        expect($coverage->filter()->files())->not->toContain($result['scratch_directory'] . '/poller.php');
    }
});
