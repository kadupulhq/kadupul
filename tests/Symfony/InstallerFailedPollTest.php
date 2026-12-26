<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\InstallerFailedPoll;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

function transition(array $state): array
{
    $result = test_php_run([PHP_BINARY, dirname(__DIR__) . '/Fixtures/installer-failed-poll.php', json_encode($state, JSON_THROW_ON_ERROR)]);
    expect($result['status'])->toBe(0, $result['err']);
    return json_decode($result['out'], true, flags: JSON_THROW_ON_ERROR);
}

test('stale browser poll preserves actual failed background state', function (): void {
    foreach ([97, '97'] as $step) {
        $state = transition(['version' => '1.2.33', 'install_step' => 99,
            'install_error' => 'contract refused', 'parameters' => ['Step' => $step]]);
        expect($state['install_step'])->toBe(99)
            ->and($state['install_error'])->toBe('contract refused');
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('cleared', $state);
    }
});

test('normal reload starts retry wizard and clears previous failure', function (): void {
    $state = transition(['version' => '1.2.33', 'install_step' => 99, 'install_error' => 'contract refused']);
    expect($state['install_step'])->toBe(1)
        ->and($state['cleared'])->toBeTrue();
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('install_error', $state);
});

test('healthy poll and explicit new wizard still progress', function (): void {
    foreach ([['install_step' => 97, 'parameters' => ['Step' => 97]],
        ['install_step' => 1, 'parameters' => ['Step' => 97]],
        ['install_step' => 99, 'install_error' => 'contract refused', 'parameters' => ['Step' => 1]]] as $initial) {
        $state = transition(['version' => '1.2.33'] + $initial);
        expect($state['install_step'])->toBe($initial['parameters']['Step']);
    }
});
