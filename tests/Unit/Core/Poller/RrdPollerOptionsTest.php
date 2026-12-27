<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Core\Poller\RrdPollerOptions;

use Symfony\Component\Process\Process;

test('RRD pollers keep their option handling and command-specific help', function (string $script) {
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/rrd-options-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    mkdir($dir . '/lib', 0700);

    try {
        copy($root . '/' . $script, $dir . '/' . $script);
        file_put_contents($dir . '/lib/poller.php', '<?php require ' . var_export($root . '/lib/poller.php', true) . ';');
        foreach (['rrd', 'dsstats', 'rrdcheck'] as $library) {
            touch($dir . '/lib/' . $library . '.php');
        }
        // Stop at the first debug message, before either poller touches a database.
        file_put_contents($dir . '/include/cli_check.php', <<<'STUB'
            <?php
            $config = ['base_path' => dirname(__DIR__)];
            const COPYRIGHT_YEARS = 'fixture';
            function get_cacti_version() { return 'fixture'; }
            function dsstats_memory_limit() {}
            function dsstats_debug($message) { reportOptions(); }
            function rrdcheck_debug($message) { reportOptions(); }
            function reportOptions() {
                global $debug, $forcerun, $type, $thread_id;
                exit(json_encode([$debug, $forcerun, $type, $thread_id]));
            }
            STUB);

        $run = static function (int $status, string ...$args) use ($dir, $script): string {
            $process = new Process([PHP_BINARY, $script, ...$args], $dir);
            expect($process->run())->toBe($status, $process->getErrorOutput())
                ->and($process->getErrorOutput())->toBe('');

            return $process->getOutput();
        };

        expect($run(0))->toBe('[false,false,"pmaster",0]')
            ->and($run(0, '-d', '--force', '--type=child', '--child=08'))->toBe('[true,true,"child","08"]')
            ->and($run(0, '-f', '--debug', '--type=bmaster', '--type=bchild', '--child=5=6'))->toBe('[true,true,"bchild","5"]')
            ->and($run(0, '--version'))->toContain('Version fixture')
            ->and($run(0, '-h'))->toContain('usage: ' . $script)
            ->and($run(1, '--invalid'))->toContain('ERROR: Invalid Parameter --invalid', 'usage: ' . $script);
    } finally {
        foreach ([$dir . '/include', $dir . '/lib', $dir] as $folder) {
            array_map('unlink', glob($folder . '/*.php'));
            rmdir($folder);
        }
    }
})->with(['poller_dsstats.php', 'poller_rrdcheck.php']);
