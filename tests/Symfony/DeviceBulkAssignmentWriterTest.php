<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceBulkAssignmentWriter;

use Symfony\Component\Process\Process;

function observe(string $mode): array
{
    $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/bulk-assignment-writer-native.php', $mode]);
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('');
    return json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
}

test('existing template repairs missing association and invokes host hook', function (): void {
    $result = observe('template-existing');
    expect($result['error'])->toBeNull()
        ->and($result['graphs'])->toBe([['host_id' => 7, 'graph_template_id' => 5]])
        ->and($result['events'])->toBe([['template_api', [7, 9]], ['host_save', ['host_id' => 7]]])
        ->and($result['active'])->toBeTrue();
});

test('remote preflight disabled state is preserved and revalidated', function (): void {
    $result = observe('site-drift');
    expect($result['error'])->toBeNull()
        ->and($result['primary'][0]['site_id'])->toBe(5)
        ->and($result['remote'][0]['site_id'])->toBe(5)
        ->and($result['remote'][0]['disabled'])->toBe('on');
    foreach (['site-drift-changed', 'site-wrong-owner', 'site-template-mismatch', 'site-primary-owner-mismatch', 'site-primary-site-mismatch'] as $mode) {
        expect(observe($mode)['error'])->toBe('Assignment could not be confirmed');
    }
});

test('unassignment hooks and noops match the legacy contract', function (): void {
    $result = observe('template-remove');
    expect($result['error'])->toBeNull()
        ->and($result['events'])->toBe([['device_template_change', ['device_id' => 7, 'device_template_id' => 0]], ['host_save', ['host_id' => 7]]])
        ->and($result['primary'][0]['host_template_id'])->toBe(0)
        ->and($result['remote'][0]['host_template_id'])->toBe(0);
    foreach (['site-noop', 'collector-noop'] as $mode) {
        $result = observe($mode);
        expect($result['error'])->toBeNull()
            ->and($result['events'])->toBe([])
            ->and($result['active'])->toBeTrue();
    }
});

test('unchanged collector rejects mismatched polling ownership', function (): void {
    expect(observe('collector-wrong-polling-owner')['error'])->toBe('Polling ownership mismatch');
});

test('missing update does not invoke hooks or end caller transaction', function (): void {
    $result = observe('site-missing');
    expect($result['error'])->toBe('Assignment failed')
        ->and($result['events'])->toBe([])
        ->and($result['active'])->toBeTrue();
});
