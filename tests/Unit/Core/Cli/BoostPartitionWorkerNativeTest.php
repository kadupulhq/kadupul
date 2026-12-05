<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/** A copy of bin/legacy-boost-partition.php beside a fixture install whose poller_boost.php is a stub child. */
function boost_partition_fixture(): string
{
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/boost-partition-' . bin2hex(random_bytes(8));
    mkdir($dir . '/bin', 0700, true);
    mkdir($dir . '/include', 0700);
    copy($root . '/bin/legacy-boost-partition.php', $dir . '/bin/legacy-boost-partition.php');
    $bootstrap = '<?php ';
    if (boost_partition_parent_coverage() !== null) {
        // Measure the copied worker and attribute it to bin/legacy-boost-partition.php.
        $bootstrap .= 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/bin/legacy-boost-partition.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/bin/legacy-boost-partition.php', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    file_put_contents($dir . '/include/cli_check.php', $bootstrap . 'require ' . var_export($root . '/tests/Fixtures/boost-partition-bootstrap.php', true) . ';');
    // The real child writes its own status row; the stub does the same.
    file_put_contents($dir . '/poller_boost.php', <<<'PHP'
<?php
file_put_contents(getenv('BOOST_FIXTURE') . '/spawned', json_encode(array_slice($_SERVER['argv'], 1)));
$mode = getenv('BOOST_MODE');
if ($mode === 'hang' || $mode === 'ignore-term') {
    if ($mode === 'ignore-term') {
        pcntl_signal(SIGTERM, SIG_IGN);
    }
    file_put_contents(getenv('BOOST_FIXTURE') . '/child.pid', (string) getmypid());
    sleep(30);
}
$arguments = array_combine(array_map(static fn($argument) => strstr($argument, '=', true), array_slice($_SERVER['argv'], 1)), array_map(static fn($argument) => substr(strstr($argument, '='), 1), array_slice($_SERVER['argv'], 1)));
$run = $arguments['--run'];
$child = $arguments['--child'];
$rows = ['success' => '7', 'child-failed' => '-1', 'garbage' => 'many'][$mode] ?? null;
if ($rows !== null) {
    file_put_contents(getenv('BOOST_FIXTURE') . '/status-' . $run . '-' . $child, $rows);
}
exit($mode === 'child-failed' ? 1 : 0);
PHP);

    return $dir;
}

function boost_partition_parent_coverage(): ?object
{
    $test = \Pest\TestSuite::getInstance()->test;

    return $test?->getTestResultObject()->getCodeCoverage();
}

function boost_partition_remove(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($dir);
}

/**
 * Runs the worker once. Returns the marker payload, the stub child's argv (null
 * when it was not started) and the worker's exit status.
 */
function boost_partition_worker_run(string $input, string $mode, string $active): array
{
    $dir = boost_partition_fixture();
    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/bin/legacy-boost-partition.php'),
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            null,
            array_merge(getenv(), array('BOOST_FIXTURE' => $dir, 'BOOST_MODE' => $mode, 'BOOST_ACTIVE_RUN' => $active))
        );
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        preg_match('/^BOOST_PARTITION=(.*)$/m', $output, $match);
        $parent = boost_partition_parent_coverage();
        if ($parent !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $child = unserialize(file_get_contents($reports[0]));
            expect($child->filter()->files())->toContain(dirname(__DIR__, 4) . '/bin/legacy-boost-partition.php');
            $parent->merge($child);
        }

        return array(json_decode($match[1] ?? 'null', true), is_file($dir . '/spawned') ? json_decode(file_get_contents($dir . '/spawned'), true) : null, $exit);
    } finally {
        boost_partition_remove($dir);
    }
}

/** @return array{run: string, partition: int, archives: list<string>, total_rows: int, data_sources: int} */
function boost_partition_command(string $run, int $partition = 1): array
{
    return array(
        'run' => $run,
        'partition' => $partition,
        'archives' => array('poller_output_boost_arch_10', 'poller_output_boost_arch_20'),
        'total_rows' => 70,
        'data_sources' => 7,
    );
}

test('partition worker refuses a run the master is not waiting on', function () {
    $run = str_repeat('a', 32);
    [$result, $spawned, $exit] = boost_partition_worker_run(json_encode(boost_partition_command($run, 2)), 'success', str_repeat('b', 32));

    expect($result)->toBe(array('status' => 'stale'))
        ->and($spawned)->toBeNull()
        ->and($exit)->toBe(0);
});

test('partition worker runs the child for the active run and reports its row count', function () {
    $run = str_repeat('a', 32);
    [$result, $spawned, $exit] = boost_partition_worker_run(json_encode(boost_partition_command($run, 2)), 'success', $run);

    expect($result)->toBe(array('status' => 'ok', 'rows' => 7))
        ->and($spawned)->toBe(array(
            '--child=2',
            '--run=' . $run,
            '--archive-tables=poller_output_boost_arch_10,poller_output_boost_arch_20',
            '--total-rows=70',
            '--data-sources=7',
        ))
        ->and($exit)->toBe(0);
});

test('partition worker reports failure when the child fails or leaves no usable status', function ($mode) {
    $run = str_repeat('a', 32);
    [$result, , $exit] = boost_partition_worker_run(json_encode(boost_partition_command($run)), $mode, $run);

    expect($result)->toBe(array('status' => 'failed'))->and($exit)->toBe(1);
})->with(array('child-failed', 'no-row', 'garbage', 'hang'));

test('partition worker rejects malformed input before starting a child', function ($input) {
    [$result, $spawned, $exit] = boost_partition_worker_run($input, 'success', str_repeat('a', 32));

    expect($result)->toBe(array('status' => 'failed'))->and($spawned)->toBeNull()->and($exit)->toBe(1);
})->with(array(
    'not json' => 'nope',
    'bad run' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('run' => 'AAAA'))),
    'newline run' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('run' => str_repeat('a', 32) . "\n"))),
    'zero partition' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('partition' => 0))),
    'string partition' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('partition' => '1'))),
    'foreign table' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('archives' => array('settings')))),
    'inconsistent workload' => json_encode(array_replace(boost_partition_command(str_repeat('a', 32)), array('data_sources' => 0))),
    'array' => '[]',
));

test('partition worker stops its child when the consumer terminates it', function ($mode) {
    if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix are required.');
    }
    $run = str_repeat('a', 32);
    $dir = boost_partition_fixture();
    $process = proc_open(
        array(PHP_BINARY, $dir . '/bin/legacy-boost-partition.php'),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        null,
        array_merge(getenv(), array('BOOST_FIXTURE' => $dir, 'BOOST_MODE' => $mode, 'BOOST_ACTIVE_RUN' => $run))
    );
    fwrite($pipes[0], json_encode(boost_partition_command($run)));
    fclose($pipes[0]);
    try {
        $deadline = microtime(true) + 5;
        while (!is_file($dir . '/child.pid') && microtime(true) < $deadline) {
            usleep(20000);
        }
        $pid = (int) @file_get_contents($dir . '/child.pid');
        expect($pid)->toBeGreaterThan(0);
        proc_terminate($process, 15);
        // The worker must not wait out a child that ignores SIGTERM (it sleeps 30 s).
        $deadline = microtime(true) + 10;
        do {
            $state = proc_get_status($process);
            $state['running'] && usleep(50000);
        } while ($state['running'] && microtime(true) < $deadline);
        $exited = !$state['running'];
        $exited || proc_terminate($process, 9);
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);
        $exit = $state['exitcode'];
        $gone = false;
        for ($i = 0; $i < 100 && !$gone; $i++) {
            $gone = !posix_kill($pid, 0);
            $gone || usleep(50000);
        }
        expect($exited)->toBeTrue()->and($gone)->toBeTrue()->and($exit)->toBe(1)->and($stdout)->toContain('BOOST_PARTITION={"status":"failed"}');
    } finally {
        if (($pid ?? 0) > 0) {
            @posix_kill($pid, 9);
        }
        boost_partition_remove($dir);
    }
})->with(array('child ends on SIGTERM' => 'hang', 'child ignores SIGTERM' => 'ignore-term'));
