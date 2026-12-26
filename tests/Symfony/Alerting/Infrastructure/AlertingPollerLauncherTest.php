<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\AlertingPollerLauncher;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// lib/alerting.php's launcher, which poller.php calls after each main
// poller cycle (ADR 0011 decision 2). Each test runs in a process of its own
// with recording stand-ins for the legacy helpers the launcher calls, so
// they never meet the real ones another test loads.
// tests/Unit/Core/Poller/AlertingPollerBottomTest.php pins where poller.php
// calls it.

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $root = dirname(__DIR__, 4);
    require_once $root . '/tests/Fixtures/alerting-poller-launcher-stubs.php';
    require_once $root . '/lib/alerting.php';
});

/**
 * @param array<string, string> $settings
 * @return list<array<mixed>> the exec_background() and cacti_log() calls, in order
 */
function launch(int $pollerId, array $settings): array
{
    $GLOBALS['alerting_launcher_settings'] = $settings;
    $GLOBALS['alerting_launcher_calls'] = [];
    $launched = \alerting_poller_bottom($pollerId, '/srv/kadupul');
    $calls = $GLOBALS['alerting_launcher_calls'];
    expect($launched)->toBe(array_filter($calls, static fn(array $call): bool => $call[0] === 'exec') !== []);

    return $calls;
}

test('a remote poller never launches the evaluator', function (): void {
    isolated(function (): void {
        expect(launch(2, ['alerting_enable' => 'on', 'path_php_binary' => PHP_BINARY]))->toBe([]);
    });
});

dataset('off', function (): iterable {
    yield 'missing' => [[]];
    yield 'empty' => [['alerting_enable' => '']];
    yield 'upper case' => [['alerting_enable' => 'ON']];
});

test('the main poller launches nothing while alerting is off', function (array $settings): void {
    isolated(function () use ($settings): void {
        expect(launch(1, $settings + ['path_php_binary' => PHP_BINARY]))->toBe([]);
    });
})->with('off');

test('the main poller launches the console command once in the background', function (): void {
    isolated(function (): void {
        expect(launch(1, ['alerting_enable' => 'on', 'path_php_binary' => PHP_BINARY]))->toBe([
            ['exec', PHP_BINARY, ['/srv/kadupul/bin/console', 'kadupul:alerting:evaluate', '--no-interaction'], ''],
        ]);
    });
});

dataset('unusable binaries', function (): iterable {
    yield 'relative' => ['php'];
    yield 'empty' => [''];
    yield 'missing file' => ['/nonexistent/kadupul/php'];
    yield 'directory' => [sys_get_temp_dir()];
});

test('a php binary that is not an absolute path to a file launches nothing and says why', function (string $php): void {
    isolated(function () use ($php): void {
        expect(launch(1, ['alerting_enable' => 'on', 'path_php_binary' => $php]))->toBe([
            ['log', 'WARNING: Alert evaluation was not started: the PHP Binary Path setting is not an absolute path to a file.', 'ALERTING'],
        ]);
    });
})->with('unusable binaries');
