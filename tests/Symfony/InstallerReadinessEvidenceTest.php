<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerReadinessEvidence;

use Kadupul\Platform\Infrastructure\Legacy\InstallerHealthAssessment;
use Kadupul\Platform\Infrastructure\Legacy\InstallerRuntimeChecks;
use Symfony\Component\Process\Process;

test('missing worker files are reported without creating them', function (): void {
    $directory = sys_get_temp_dir() . '/installer-readiness-' . bin2hex(random_bytes(12));
    mkdir($directory, 0700);
    try {
        $checks = InstallerRuntimeChecks::inspect($directory, false);
        foreach (array_slice($checks, 0, 2) as $check) {
            expect($check['ok'])->toBeFalse()
                ->and($check['remedy'])->toContain('Restore the complete release');
        }
        expect(scandir($directory))->toBe(['.', '..'])
            ->and(array_column($checks, 'name'))->not->toContain('Background worker launch');
    } finally {
        rmdir($directory);
    }
});

test('installed worker files and web launch facility are observed read only', function (): void {
    $checks = InstallerRuntimeChecks::inspect(dirname(__DIR__, 2), true);
    foreach (array_slice($checks, 0, 2) as $check) {
        expect($check['ok'])->toBeTrue($check['name']);
    }
    $launch = $checks[array_key_last($checks)];
    expect($launch['name'])->toBe('Background worker launch')
        ->and($launch['ok'])->toBe(PHP_OS_FAMILY === 'Windows' ? function_exists('popen') && function_exists('pclose') : function_exists('exec'))
        ->and($launch['observed'])->toContain('not exercised');
});

test('successful receipt does not claim poller or recovery verification', function (): void {
    $health = InstallerHealthAssessment::assess('1.2.38', '1.2.38', 'succeeded', 0);
    expect(array_column($health, 'status'))->toBe(['verified', 'verified', 'verified', 'not_assessed', 'not_assessed', 'not_assessed', 'not_assessed'])
        ->and($health[3]['observed'])->toContain('No poller or device')
        ->and($health[5]['remedy'])->toContain('isolated restore')
        ->and($health[6]['name'])->toBe('Database privileges')
        ->and($health[6]['observed'])->toContain('were not verified');
});

test('disabled native background launch function is actionable', function (): void {
    $function = PHP_OS_FAMILY === 'Windows' ? 'popen' : 'exec';
    $root = dirname(__DIR__, 2);
    $code = 'require $argv[1]; echo json_encode(Kadupul\\Platform\\Infrastructure\\Legacy\\InstallerRuntimeChecks::inspect($argv[2], true), JSON_THROW_ON_ERROR);';
    $process = new Process([PHP_BINARY, '-d', 'disable_functions=' . $function, '-r', $code,
        $root . '/src/Platform/Infrastructure/Legacy/InstallerRuntimeChecks.php', $root]);
    $process->mustRun();
    $checks = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
    $launch = $checks[array_key_last($checks)];
    expect($launch['name'])->toBe('Background worker launch')
        ->and($launch['ok'])->toBeFalse()
        ->and($launch['observed'])->toContain('disabled')
        ->and($launch['remedy'])->toContain($function);
});

test('schema alone cannot establish successful installation or collector completion', function (): void {
    $health = InstallerHealthAssessment::assess('1.2.38', '1.2.38', 'not_started', 0);
    expect(array_slice(array_column($health, 'status'), 0, 3))->toBe(['verified', 'not_assessed', 'not_assessed']);
});

test('partial collectors and failed schema remain actionable', function (): void {
    $partial = InstallerHealthAssessment::assess('1.2.38', '1.2.38', 'partial', 2);
    expect(array_slice(array_column($partial, 'status'), 0, 3))->toBe(['verified', 'action_required', 'action_required']);
    $failed = InstallerHealthAssessment::assess('1.2.37', '1.2.38', 'failed', 0);
    expect(array_slice(array_column($failed, 'status'), 0, 3))->toBe(['action_required', 'action_required', 'not_assessed']);
    $contradictory = InstallerHealthAssessment::assess('1.2.38', '1.2.38', 'succeeded', 2);
    expect(array_slice(array_column($contradictory, 'status'), 0, 3))->toBe(['verified', 'action_required', 'action_required']);
});

dataset('activity', function (): iterable {
    yield 'fresh missing' => [null, '300', '300', 'not_assessed'];
    yield 'fresh zero' => ['0', '300', '300', 'not_assessed'];
    yield 'native tolerance boundary' => ['692', '300', '300', 'verified'];
    yield 'native stale boundary' => ['691', '300', '300', 'action_required'];
    yield 'recent' => ['990', '300', '60', 'verified'];
    yield 'future' => ['1001', '300', '300', 'action_required'];
    yield 'malformed timestamp' => ['1e3', '300', '300', 'action_required'];
    yield 'whitespace timestamp' => [' 990', '300', '300', 'action_required'];
    yield 'oversized timestamp' => [str_repeat('9', 40), '300', '300', 'action_required'];
    yield 'invalid schedule' => ['990', '0', '300', 'action_required'];
    yield 'invalid poller interval' => ['990', '300', 'invalid', 'action_required'];
});

test('persisted poller activity uses the native scheduling tolerance', function (?string $lastStarted, string $cron, string $interval, string $status): void {
    $health = InstallerHealthAssessment::pollerActivity($lastStarted, $cron, $interval, 1000);
    expect($health['status'])->toBe($status);
    if ($status === 'verified') {
        expect($health['observed'])->toContain('Completion and device health are not verified');
    }
})->with('activity');
