<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\ProfileCollectorCliNative;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('cli retains failed poller synchronization', function (bool $failure, bool $selected, bool $state_failure = false, string $class = 'all'): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/profile-collector-cli-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $scenario = array('cli' => true, 'failure' => $failure, 'selected' => $selected, 'completion_failure' => $state_failure, 'class' => $class);
        $failure = $failure || $state_failure;
        $partial = !in_array($class, array('all', 'data'), true);
        $command = array(PHP_BINARY, $root . '/tests/Fixtures/profile-collector-replication-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = $directory;
        }
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $output)
            ->and($output)->toBe('');
        $state = json_decode(file_get_contents($directory . '/result.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($state['status'])->toBe($failure ? 1 : 0)
            ->and($state['stdout'])->toBe('')
            ->and($state['stderr'])->toBe('')
            ->and($state['unregistered'])->toBeTrue()
            ->and($state['pollers'][0]['requires_sync'])->toBe($failure || $partial ? 'on' : '')
            ->and($state['pollers'][0]['last_sync'] === '')->toBe($failure || $partial)
            ->and($state['pollers'][1]['requires_sync'])->toBe($selected || $partial ? 'on' : '')
            ->and($state['pollers'][1]['last_sync'] === '')->toBe($selected || $partial);
        expect(str_contains(implode('\n', $state['log']), 'replication failed'))->toBe($failure);
        if ($coverage !== null) {
            foreach (glob($directory . '/*.coverage') as $report) {
                $coverage->merge(unserialize(file_get_contents($report)));
            }
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
})->with('cases');

dataset('cases', function (): array {
    return array(array(false, false), array(true, false), array(false, true), array(true, true), array(false, false, true), array(false, true, true), array(false, false, false, 'auth'), array(false, true, false, 'settings'), array(false, false, false, 'data'));
});
