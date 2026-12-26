<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Infection 0.35's PHPUnit adapter understands the native success marker.
// Only a nonempty, completed Pest JUnit run may produce that marker. Exit
// above 100 classifies an infrastructure failure as an error instead of a kill.
$args = array_slice($argv, 1);
$bin = dirname(__DIR__) . '/vendor/bin/';
if (in_array('--version', $args, true) || in_array('--validate-configuration', $args, true)) {
    $_SERVER['argv'] = [$bin . 'phpunit', ...array_diff($args, ['--test-directory=.'])];
    require $bin . 'phpunit';
    exit;
}
foreach ($args as $argument) {
    if (str_starts_with($argument, '--filter') || str_starts_with($argument, '--log-junit')) {
        fwrite(STDERR, "The mutation runner requires whole test files and owns its JUnit report.\n");
        exit(101);
    }
}
$report = tempnam(sys_get_temp_dir(), 'kadupul-infection-');
if ($report === false) {
    exit(101);
}
$status = 101;
try {
    // Startup diagnostics from the interceptor run before PHPUnit installs
    // its event handlers. Preserve them and classify the run as invalid.
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException('Cannot capture mutant output');
    }
    $process = proc_open(
        [PHP_BINARY, $bin . 'pest', ...array_diff($args, ['--test-directory=.']), '--test-directory=.', '--fail-on-empty-test-suite',
            '--fail-on-risky', '--fail-on-warning', '--fail-on-incomplete', '--colors=never', '--log-junit', $report],
        [STDIN, $output, $output],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot launch Pest');
    }
    $exit = proc_close($process);
    rewind($output);
    $diagnostic = false;
    while (($line = fgets($output)) !== false) {
        if (preg_match('/^\s*(?:INFO\s+)?(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error):/i', $line) === 1) {
            $diagnostic = true;
        }
    }
    if ($diagnostic) {
        throw new RuntimeException('Mutant emitted PHP diagnostics');
    }
    $xml = file_get_contents($report);
    if ($xml === false || $xml === '' || str_contains($xml, '<!DOCTYPE')) {
        throw new RuntimeException('Missing or invalid mutation report');
    }
    $data = simplexml_load_string($xml, options: LIBXML_NONET);
    if ($data === false) {
        throw new RuntimeException('Malformed mutation report');
    }
    $cases = $data->xpath('//testcase');
    $failures = $data->xpath('//testcase/failure');
    $ran = $data->xpath('//testcase[not(skipped)]');
    if ($ran === null || $ran === [] || $cases === null || $failures === null
        || count($cases) !== (int) $data->testsuite['tests'] || $data->xpath('//testcase/error') !== []) {
        throw new RuntimeException('No executed cases, incomplete report or errored mutant');
    }
    if ($exit === 0 && $failures === []) {
        printf("\nOK (%d tests, %d assertions)\n", count($ran), (int) $data->testsuite['assertions']);
        $status = 0;
    } elseif ($exit === 1 && $failures !== []) {
        $status = 1;
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
} finally {
    if (is_resource($output)) {
        if ($status !== 0) {
            rewind($output);
            stream_copy_to_stream($output, STDOUT);
        }
        fclose($output);
    }
    unlink($report);
}
exit($status);
