<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

function per_cs_review_run($test, string $mode, string $argument = ''): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/per-cs-review-' . bin2hex(random_bytes(8));
    foreach (array('', '/include', '/lib', '/cli') as $folder) {
        mkdir($directory . $folder, 0700);
    }
    foreach (array('include/auth.php', 'include/cli_check.php', 'lib/functions.php', 'lib/rrd.php', 'lib/poller.php', 'lib/utility.php') as $file) {
        file_put_contents($directory . '/' . $file, '<?php');
    }
    copy($root . '/cli/refresh_csrf.php', $directory . '/cli/refresh_csrf.php');
    $coverage = $test->getTestResultObject()->getCodeCoverage();
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'display_errors=stderr', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/per-cs-review-native.php', $mode, $directory, $argument, $coverage === null ? '' : 'coverage'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            $test->assertCount(1, $reports);
            $sources = array('composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'tests/Unit/PerCsReviewRegressionTest.php', 'lib/clog_webapi.php');
            if ($mode === 'csrf') {
                $sources[] = 'cli/refresh_csrf.php';
            }
            $markers = array($mode . '-production-observed');
            $hitSources = array($mode === 'csrf' ? 'cli/refresh_csrf.php' : 'lib/clog_webapi.php');
            $scenario = json_encode(array($mode, $argument), JSON_THROW_ON_ERROR);
            $child = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/per-cs-review-native.php', $scenario, $sources, $markers, $hitSources);
            if ($mode === 'clog') {
                $test->assertSame(26, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/per-cs-review-native.php', $scenario, $sources, $markers, $hitSources, 'lib/boost.php'));
            }
            $coverage->merge($child);
        }
        return array($status, $output, $error);
    } finally {
        foreach (glob($directory . '/*/*') as $file) {
            unlink($file);
        }
        foreach (glob($directory . '/*') as $folder) {
            is_dir($folder) ? rmdir($folder) : unlink($folder);
        }
        rmdir($directory);
    }
}

test('CSRF metadata identifies its utility and never rotates a secret', function ($argument) {
    list($status, $output, $error) = per_cs_review_run($this, 'csrf', $argument);
    expect($status)->toBe(0)->and($error)->toBe('')->and($output)->toContain('Kadupul CSRF Refresh Utility, Version fixture-version');
    expect($output)->not->toContain('Rebuild Poller Cache', 'on a the', 'Updating csrf_secret file');
})->with(array('--version', '--help'));

test('clog title caching accepts repeated scalar and list identifiers without warnings', function () {
    list($status, $output, $error) = per_cs_review_run($this, 'clog');
    expect($status)->toBe(0)->and($error)->toBe('');
    expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toBe(array(array(7 => 'Title 7', 8 => 'Title 8'), array(7 => 'Title 7'), array(7, 8)));
});
