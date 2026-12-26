<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\TestCase;

abstract class BoostRecoveryContract extends TestCase
{
    use \PestCodeCoverageCompatibility;

    public static function scenarios(): array
    {
        $result = array();
        foreach (array('final-failure', 'partial-failure', 'success', 'delete-failure', 'oversized', 'missing-remote', 'missing-local', 'default-limit', 'split-boundary', 'exact-boundary', 'chunk-250', 'chunk-251', 'late-row', 'changed-row', 'retry', 'quote-output', 'main-failure', 'main-success', 'main-both-success', 'main-both-failure', 'main-max-failure', 'main-read-failure', 'main-missing-local', 'main-missing-remote', 'case-change', 'space-change', 'case-retry', 'space-retry', 'full-packet-exact', 'envelope-overflow') as $scenario) {
            foreach (array('poller_output_boost', 'poller_output') as $sourceTable) {
                $result[$scenario . '-' . $sourceTable] = array($scenario, $sourceTable);
            }
        }
        return $result;
    }

    protected function useMysql(): bool
    {
        return false;
    }

    protected function runNative(string $scenario, string $sourceTable): array
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/native-boost-recovery-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        mkdir($directory . '/lib', 0700);
        copy($root . '/poller_recovery.php', $directory . '/poller_recovery.php');
        file_put_contents($directory . '/include/cli_check.php', '<?php require ' . var_export($root . '/tests/Fixtures/boost-recovery-native.php', true) . ';');
        foreach (array('poller.php', 'boost.php', 'dsstats.php') as $stub) {
            file_put_contents($directory . '/lib/' . $stub, '<?php');
        }
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        try {
            $environment = getenv();
            $environment['BOOST_RECOVERY_ROOT'] = $root;
            $environment['BOOST_RECOVERY_DIRECTORY'] = $directory;
            $environment['BOOST_RECOVERY_SCENARIO'] = $scenario;
            $environment['BOOST_RECOVERY_SOURCE_TABLE'] = $sourceTable;
            $environment['BOOST_RECOVERY_COVERAGE'] = $coverage !== null ? '1' : '0';
            $environment['BOOST_RECOVERY_MYSQL'] = $this->useMysql() ? '1' : '0';
            $process = proc_open(array(PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'pcov.directory=/', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $directory . '/poller_recovery.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory, $environment);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            self::assertSame('', $stderr, $stdout);
            self::assertSame('', $stdout);
            self::assertFileExists($directory . '/result.json');
            $state = json_decode(file_get_contents($directory . '/result.json'), true, flags: JSON_THROW_ON_ERROR);
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                foreach ($reports as $report) {
                    $coverage->merge(unserialize(file_get_contents($report)));
                }
            }
            $state['exit'] = $exit;
            return $state;
        } finally {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }
}

function registerBoostRecoveryContract(): void
{
    dataset('scenarios', BoostRecoveryContract::scenarios(...));

    test('recovery keeps unacknowledged or changed samples', function (string $scenario, string $sourceTable): void {
        $state = $this->runNative($scenario, $sourceTable);
        $failures = array('final-failure', 'partial-failure', 'delete-failure', 'oversized', 'missing-remote', 'missing-local', 'exact-boundary', 'changed-row', 'case-change', 'space-change', 'envelope-overflow', 'main-failure');
        if (str_starts_with($scenario, 'main-')) {
            $succeeded = in_array($scenario, array('main-success', 'main-both-success'), true);
            expect($state['exit'])->toBe(!$succeeded ? 1 : 0);
            expect($state['status'])->toBe(!$succeeded ? 5 : 2);
            expect($state['local'])->toHaveCount(!$succeeded ? 3 : 0);
            expect($state['remote'])->toHaveCount(!$succeeded ? 0 : 3);
            expect($state['pid'] !== false)->toBe(!$succeeded);
            expect($state['rejectedPackets'])->toHaveCount(in_array($scenario, array('main-failure', 'main-both-failure'), true) ? 1 : 0);
            expect($state['otherLocal'])->toHaveCount($scenario === 'main-both-failure' ? 3 : 0);
            if ($scenario === 'main-both-success') {
                expect($state['records'])->toBe(6);
            }
            if (str_starts_with($scenario, 'main-missing-')) {
                expect($state['queries'])->toBe(array());
                expect($state['insertCalls'])->toBe(0);
                expect($state['deleteCalls'])->toBe(0);
            }
            return;
        }
        expect($state['otherLocal'])->toHaveCount(1);
        expect($state['otherLocal'][0]['output'])->toBe('other queue');
        expect($state['exit'])->toBe(0);
        expect($state['success'])->toBe(!in_array($scenario, $failures, true));
        if (in_array($scenario, array('missing-remote', 'missing-local', 'oversized', 'exact-boundary', 'envelope-overflow'), true)) {
            expect($state['records'])->toBe(0);
            expect($state['insertCalls'])->toBe(0);
            expect($state['deleteCalls'])->toBe(0);
            expect($state['local'])->toHaveCount(in_array($scenario, array('oversized','exact-boundary','envelope-overflow'), true) ? 1 : 3);
            expect($state['remote'])->toBe(array());
            return;
        }
        if (in_array($scenario, array('final-failure', 'partial-failure', 'delete-failure'), true)) {
            $expected = $scenario === 'final-failure' ? 0 : ($scenario === 'partial-failure' ? 1 : 3);
            expect($state['records'])->toBe($expected);
            expect($state['remote'])->toHaveCount($expected);
            expect($state['local'])->toHaveCount($scenario === 'final-failure' ? 1 : 3);
            if ($scenario !== 'delete-failure') {
                expect($state['deleteCalls'])->toBe(0);
            }
            return;
        }
        if (in_array($scenario, array('changed-row','late-row','case-change','space-change'), true)) {
            expect($state['records'])->toBe(3);
            expect($state['remote'])->toHaveCount(3);
            expect($state['local'])->toHaveCount($scenario === 'late-row' ? 1 : 2);
            expect((int) end($state['local'])['local_data_id'])->toBe(999);
            if ($scenario === 'changed-row') {
                expect($state['local'][0]['output'])->toBe('changed value');
                expect($state['remote'][1]['output'])->toBe('sample2');
            }
            if ($scenario === 'case-change' || $scenario === 'space-change') {
                expect($state['local'][0]['output'])->toBe($scenario === 'case-change' ? 'u' : '42 ');
                expect($state['remote'][1]['output'])->toBe($scenario === 'case-change' ? 'U' : '42');
            }
            return;
        }
        if ($scenario === 'case-retry' || $scenario === 'space-retry') {
            expect($state['success'])->toBeTrue();
            expect($state['retryBefore']['success'])->toBeFalse();
            expect($state['local'])->toBe(array());
            expect($state['remote'])->toHaveCount(4);
            expect($state['remote'][1]['output'])->toBe($scenario === 'case-retry' ? 'u' : '42 ');
            expect($state['records'])->toBe(2);
            return;
        }
        $expected = match ($scenario) {
            'full-packet-exact' => 1, 'chunk-250' => 250, 'chunk-251' => 251, default => 3
        };
        expect($state['records'])->toBe($expected);
        expect($state['remote'])->toHaveCount($expected);
        expect($state['local'])->toBe(array());
        expect($state['deleteCalls'])->toBe($scenario === 'chunk-251' ? 2 : 1);
        if ($scenario === 'retry') {
            expect($state['retryBefore'])->toBe(array('success' => false, 'records' => 1, 'local' => 3, 'remote' => 1));
            expect(array_map('intval', array_column($state['remote'], 'local_data_id')))->toBe(array(1, 2, 3));
        }
        if ($scenario === 'split-boundary') {
            expect($state['insertCalls'])->toBe(3);
        }
        if ($scenario === 'quote-output') {
            expect($state['remote'][0]['output'])->toBe("value'quoted\\\\data\n<x>");
        }
        foreach ($state['queries'] as $query) {
            if (str_starts_with($query['sql'], 'INSERT INTO poller_output_boost')) {
                self::assertLessThanOrEqual($state['limit'] ?: 1000000, strlen($query['sql']) + 1);
            }
            if (str_starts_with($query['sql'], 'DELETE FROM poller_output_boost')) {
                expect($query['remote'])->toBeFalse();
                expect($query['sql'])->toContain('CAST(CONVERT(output USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)');
                expect(count($query['params']) % 4)->toBe(0);
            }
        }
    })->with('scenarios');
}
