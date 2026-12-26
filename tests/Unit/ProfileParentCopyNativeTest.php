<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\ProfileParentCopyNative;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('parent copy acknowledges delivery before references', function (string $case): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/profile-parent-copy-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = array(PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'error_reporting=24575', '-d', 'pcov.directory=/', $root . '/tests/Fixtures/profile-parent-copy-unit.php', $case, $directory);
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
        expect($state['source_active'])->toBe(in_array($case, ['source-active', 'source-active-failure'], true))
            ->and($state['success'])->toBe(in_array($case, array('success', 'zero', 'missing-table', 'source-active'), true));
        if ($case === 'success') {
            expect($state['rows'])->toBe(array(array('id' => 1, 'name' => 'Updated default'), array('id' => 77, 'name' => 'Custom profile')));
        } elseif ($case === 'source-active') {
            expect($state['rows'])->toBe(array(array('id' => 1, 'name' => 'Old default'), array('id' => 77, 'name' => 'Custom profile')));
        } elseif ($case === 'missing-table') {
            expect($state['rows'])->toBe(array(array('id' => 77, 'name' => 'Custom profile')));
        } elseif ($case !== 'create-failure' && $case !== 'missing-definition') {
            expect($state['rows'])->toBe(array(array('id' => 1, 'name' => 'Old default')));
        } else {
            expect($state['rows'])->toBe(array());
        }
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
    return array_map(static fn($case) => array($case), array('success', 'zero', 'negative', 'invalid', 'missing-parent', 'query-failure', 'copy-failure', 'copy-exception', 'missing-table', 'create-failure', 'missing-definition', 'snapshot-begin', 'snapshot-commit', 'source-active', 'source-active-failure', 'source-unavailable'));
});
