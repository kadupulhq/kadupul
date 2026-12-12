<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

const COLLECTOR_SYNC_WORKER = 'bin/legacy-collector-sync.php';

/**
 * A private copy of bin/legacy-collector-sync.php and bin/worker-io.php
 * beside a fixture legacy bootstrap. The bootstrap's poller table is a
 * JSON file; replicate_out() succeeds for the hosts it lists, and stamping
 * last_sync fails for the ones $stampFails lists. Under a coverage run the
 * copy is measured as the real worker (tests/Symfony/WorkerIoCoverage.php).
 */
function collector_sync_worker_copy(int $pollerId, array $dbhosts, array $replicates, array $stampFails = []): string
{
    $root = dirname(__DIR__, 4);
    $dir = realpath(sys_get_temp_dir()) . '/collector-sync-' . bin2hex(random_bytes(8));
    foreach (['/bin', '/include', '/lib'] as $sub) {
        expect(mkdir($dir . $sub, 0700, true))->toBeTrue();
    }
    $state = ['poller_id' => $pollerId, 'dbhosts' => $dbhosts, 'replicates' => $replicates, 'stamp_fails' => $stampFails];
    $bootstrap = '<?php $config = ["base_path" => ' . var_export($dir, true) . ', "poller_id" => ' . $pollerId . '];' . <<<'PHP'

function collector_sync_state(): array { return json_decode(file_get_contents(dirname(__DIR__) . '/state.json'), true); }
function collector_sync_note(string $line): void { file_put_contents(dirname(__DIR__) . '/calls', $line . "\n", FILE_APPEND); }
function db_fetch_cell_prepared($sql, $params = []) {
    if ($sql !== 'SELECT dbhost FROM poller WHERE id = ?') { throw new LogicException('Unexpected query'); }
    return collector_sync_state()['dbhosts'][(string) $params[0]] ?? false;
}
function replicate_out($id) { collector_sync_note('replicate ' . $id); return in_array($id, collector_sync_state()['replicates'], true); }
function db_execute_prepared($sql, $params = []) {
    if ($sql !== 'UPDATE poller SET last_sync = NOW() WHERE id = ?') { throw new LogicException('Unexpected statement'); }
    collector_sync_note('stamp ' . $params[0]);
    return !in_array($params[0], collector_sync_state()['stamp_fails'], true);
}
function get_username($id) { return 'user' . $id; }
function cacti_log($message, $output = false, $environ = 'CMDPHP') { collector_sync_note($environ . ' ' . $message); }
PHP;
    expect(copy($root . '/' . COLLECTOR_SYNC_WORKER, $dir . '/' . COLLECTOR_SYNC_WORKER))->toBeTrue()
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

/**
 * The collector options and environment for one scenario, or none outside a
 * coverage run.
 *
 * @return array{list<string>, array<string, string>}
 */
function collector_sync_worker_coverage(?object $coverage, string $dir, string $scenario): array
{
    if ($coverage === null) {
        return [[], []];
    }
    require_once dirname(__DIR__, 4) . '/tests/Symfony/WorkerIoCoverage.php';

    return Kadupul\Tests\WorkerIoCoverage::configuration(dirname(__DIR__, 4), $dir, COLLECTOR_SYNC_WORKER, $scenario);
}

/** Merges the scenario's one admitted report into the parent run. */
function collector_sync_worker_merge(?object $coverage, string $dir, string $scenario, bool $helperExecuted = true): void
{
    if ($coverage === null) {
        return;
    }
    $reports = glob($dir . '/*.coverage');
    expect($reports)->toHaveCount(1);
    $coverage->merge(Kadupul\Tests\WorkerIoCoverage::load($reports[0], dirname(__DIR__, 4), COLLECTOR_SYNC_WORKER, $scenario, $helperExecuted));
}

/** @return array{int, array<string, mixed>, list<string>} the exit status, the result line and the recorded calls */
function collector_sync_worker_run(?object $coverage, string $dir, string $input): array
{
    $scenario = hash('sha256', (string) file_get_contents($dir . '/state.json') . "\0" . $input);
    [$options, $environment] = collector_sync_worker_coverage($coverage, $dir, $scenario);
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', ...$options, $dir . '/' . COLLECTOR_SYNC_WORKER],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $dir,
        array_merge(getenv(), $environment),
    );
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
    collector_sync_worker_merge($coverage, $dir, $scenario);

    return [$status, json_decode($match[1], true, 4, JSON_THROW_ON_ERROR), $calls];
}

it('replicates each remote collector, skips the main and local ones, and logs the outcome', function (): void {
    $dir = collector_sync_worker_copy(1, ['2' => 'db2.example.net', '3' => 'localhost', '4' => 'db4.example.net'], [2]);
    try {
        [$status, $result, $calls] = collector_sync_worker_run($this->getTestResultObject()->getCodeCoverage(), $dir, '{"actor":7,"ids":[1,2,3,4]}');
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
        [$status, $result, $calls] = collector_sync_worker_run($this->getTestResultObject()->getCodeCoverage(), $dir, $input);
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

it('logs a clean run as a note and counts a collector whose last_sync stamp fails as failed', function (): void {
    $dir = collector_sync_worker_copy(1, ['2' => 'db2.example.net', '3' => 'db3.example.net'], [2, 3]);
    try {
        [$status, $result, $calls] = collector_sync_worker_run($this->getTestResultObject()->getCodeCoverage(), $dir, '{"actor":7,"ids":[2,3]}');
        expect($status)->toBe(0)
            ->and($result)->toBe(['status' => 'ok', 'synchronized' => [2, 3], 'failed' => [], 'skipped' => []])
            ->and($calls)->toBe(['replicate 2', 'stamp 2', 'replicate 3', 'stamp 3', 'WEBUI NOTE: All selected Remote Data Collectors in [2, 3] synchronized correctly by user user7']);
    } finally {
        collector_sync_worker_remove($dir);
    }
    $dir = collector_sync_worker_copy(1, ['2' => 'db2.example.net'], [2], [2]);
    try {
        [$status, $result, $calls] = collector_sync_worker_run($this->getTestResultObject()->getCodeCoverage(), $dir, '{"actor":7,"ids":[2]}');
        expect($status)->toBe(0)
            ->and($result)->toBe(['status' => 'ok', 'synchronized' => [], 'failed' => [2], 'skipped' => []])
            ->and($calls[0] . '|' . $calls[1])->toBe('replicate 2|stamp 2')
            ->and($calls[2])->toStartWith('WEBUI WARNING: Some selected Remote Data Collectors in [2] failed synchronization by user user7, Successful/Failed[0/1].');
    } finally {
        collector_sync_worker_remove($dir);
    }
});

it('answers a web request for the worker with 404 before it reads anything', function (): void {
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $dir = collector_sync_worker_copy(1, ['2' => 'db2.example.net'], [2]);
    $server = null;
    try {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
        expect($socket)->not->toBeFalse();
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        [$options, $environment] = collector_sync_worker_coverage($coverage, $dir, 'cli-server');
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', ...$options, '-S', $address, '-t', $dir],
            [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.out', 'w'], 2 => ['file', $dir . '/server.err', 'w']],
            $pipes,
            $dir,
            array_merge(getenv(), $environment),
        );
        expect(is_resource($server))->toBeTrue();
        // Connect only once the server says it listens, so no refused connection is recorded.
        $deadline = microtime(true) + 10;
        while (!str_contains((string) @file_get_contents($dir . '/server.err'), 'started') && microtime(true) < $deadline) {
            usleep(10000);
        }
        $connection = stream_socket_client('tcp://' . $address, $errno, $message, 5);
        expect($connection)->toBeResource();
        stream_set_timeout($connection, 5);
        fwrite($connection, 'GET /' . COLLECTOR_SYNC_WORKER . " HTTP/1.0\r\nHost: localhost\r\n\r\n");
        $response = stream_get_contents($connection);
        fclose($connection);
        proc_terminate($server);
        proc_close($server);
        $server = null;

        expect($response)->toBeString();
        [$head, $body] = explode("\r\n\r\n", $response, 2);
        expect($head)->toStartWith('HTTP/1.0 404 Not Found')
            ->and($body)->toBe('')
            ->and(is_file($dir . '/calls'))->toBeFalse();
        collector_sync_worker_merge($coverage, $dir, 'cli-server', false);
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        collector_sync_worker_remove($dir);
    }
});
