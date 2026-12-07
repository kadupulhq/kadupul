<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * A private copy of bin/legacy-collector-sync.php and bin/worker-io.php
 * beside a fixture legacy bootstrap. The bootstrap's poller table is a
 * JSON file; replicate_out() succeeds for the hosts it lists.
 */
function collector_sync_worker_copy(int $pollerId, array $dbhosts, array $replicates): string
{
    $root = dirname(__DIR__, 4);
    $dir = realpath(sys_get_temp_dir()) . '/collector-sync-' . bin2hex(random_bytes(8));
    foreach (['/bin', '/include', '/lib'] as $sub) {
        expect(mkdir($dir . $sub, 0700, true))->toBeTrue();
    }
    $state = ['poller_id' => $pollerId, 'dbhosts' => $dbhosts, 'replicates' => $replicates];
    $bootstrap = '<?php $config = ["base_path" => ' . var_export($dir, true) . ', "poller_id" => ' . $pollerId . '];' . <<<'PHP'

function collector_sync_state(): array { return json_decode(file_get_contents(dirname(__DIR__) . '/state.json'), true); }
function collector_sync_note(string $line): void { file_put_contents(dirname(__DIR__) . '/calls', $line . "\n", FILE_APPEND); }
function db_fetch_cell_prepared($sql, $params = []) {
    if ($sql !== 'SELECT dbhost FROM poller WHERE id = ?') { throw new LogicException('Unexpected query'); }
    return collector_sync_state()['dbhosts'][(string) $params[0]] ?? false;
}
function replicate_out($id) { collector_sync_note('replicate ' . $id); return in_array($id, collector_sync_state()['replicates'], true); }
function db_execute_prepared($sql, $params = []) { collector_sync_note('stamp ' . $params[0]); return true; }
function get_username($id) { return 'user' . $id; }
function cacti_log($message, $output = false, $environ = 'CMDPHP') { collector_sync_note($environ . ' ' . $message); }
PHP;
    expect(copy($root . '/bin/legacy-collector-sync.php', $dir . '/bin/legacy-collector-sync.php'))->toBeTrue()
        ->and(copy($root . '/bin/worker-io.php', $dir . '/bin/worker-io.php'))->toBeTrue()
        ->and(file_put_contents($dir . '/include/cli_check.php', $bootstrap))->not->toBeFalse()
        ->and(file_put_contents($dir . '/lib/poller.php', '<?php '))->not->toBeFalse()
        ->and(file_put_contents($dir . '/state.json', json_encode($state)))->not->toBeFalse();

    return $dir;
}

function collector_sync_worker_remove(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($dir);
}

/** @return array{int, array<string, mixed>, list<string>} the exit status, the result line and the recorded calls */
function collector_sync_worker_run(string $dir, string $input): array
{
    $process = proc_open([PHP_BINARY, $dir . '/bin/legacy-collector-sync.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    expect(preg_match('/^KADUPUL_COLLECTOR_SYNC_RESULT=(.*)$/m', (string) $stdout, $match))->toBe(1);
    $calls = is_file($dir . '/calls') ? explode("\n", trim((string) file_get_contents($dir . '/calls'))) : [];

    return [$status, json_decode($match[1], true, 4, JSON_THROW_ON_ERROR), $calls];
}

it('replicates each remote collector, skips the main and local ones, and logs the outcome', function (): void {
    $dir = collector_sync_worker_copy(1, ['2' => 'db2.example.net', '3' => 'localhost', '4' => 'db4.example.net'], [2]);
    try {
        [$status, $result, $calls] = collector_sync_worker_run($dir, '{"actor":7,"ids":[1,2,3,4]}');
        expect($status)->toBe(0)
            ->and($result)->toBe(['status' => 'ok', 'synchronized' => [2], 'failed' => [4], 'skipped' => [1, 3]])
            ->and($calls)->toBe([
                'replicate 2',
                'stamp 2',
                'replicate 4',
                'WEBUI WARNING: Some selected Remote Data Collectors in [2, 3, 4] failed synchronization by user user7, Successful/Failed[1/1].  See log for details.',
            ]);
    } finally {
        collector_sync_worker_remove($dir);
    }
});

it('refuses a malformed command and a remote collector without replicating', function (string $input, int $pollerId, string $expected): void {
    $dir = collector_sync_worker_copy($pollerId, ['2' => 'db2.example.net'], [2]);
    try {
        [$status, $result, $calls] = collector_sync_worker_run($dir, $input);
        expect($status)->toBe(1)
            ->and($result)->toBe(['status' => $expected, 'synchronized' => [], 'failed' => [], 'skipped' => []])
            ->and($calls)->toBe(['WEBLOG ERROR: Collector synchronization worker failed: RuntimeException']);
    } finally {
        collector_sync_worker_remove($dir);
    }
})->with([
    'remote collector' => ['{"actor":7,"ids":[2]}', 2, 'not_primary'],
    'id out of range' => ['{"actor":7,"ids":[65536]}', 1, 'failed'],
    'extra key' => ['{"actor":7,"ids":[2],"x":1}', 1, 'failed'],
    'empty selection' => ['{"actor":7,"ids":[]}', 1, 'failed'],
]);
