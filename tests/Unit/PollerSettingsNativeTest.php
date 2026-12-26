<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\PollerSettingsNative;

test('settings drop the inert option and preserve the adjacent checkbox', function (): void {
    $process = proc_open(array(PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'error_reporting=24575', __DIR__ . '/../Fixtures/poller-settings-native.php'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    expect($process)->toBeResource();
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $errors)
        ->and($errors)->toBe('');
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    foreach ($result['tabs'] as $keys) {
        expect($keys)->not->toContain('poller_refresh_output_table');
    }
    expect($result['neighbor']['method'])->toBe('checkbox')
        ->and($result['neighbor']['default'])->toBe('');
});
