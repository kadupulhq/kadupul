<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\DockerSessionCookieSecure;

// The container image marks session cookies Secure unless the operator opts
// out with KADUPUL_INSECURE_HTTP=1. This runs the image's own entrypoint and
// php.ini (the files the Dockerfile copies) and reads the effective setting.

/** @param array<string, string> $environment */
function effectiveSetting(array $environment): string
{
    $root = dirname(__DIR__, 2);
    $base = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'KADUPUL_'), ARRAY_FILTER_USE_KEY);
    $process = proc_open(
        ['sh', $root . '/docker/entrypoint.sh', PHP_BINARY, '-n', '-c', $root . '/docker/php.ini', '-r', 'echo ini_get("session.cookie_secure");'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge($base, $environment),
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error);

    return $output;
}

test('session cookies are secure unless the plain http opt out is set', function (array $environment, string $expected): void {
    expect(effectiveSetting($environment))->toBe($expected);
})->with('environments');

dataset('environments', function (): array {
    return [
        'default is Secure' => [[], '1'],
        'plain-HTTP opt-out' => [['KADUPUL_INSECURE_HTTP' => '1'], '0'],
        'any other opt-out value keeps Secure' => [['KADUPUL_INSECURE_HTTP' => '0'], '1'],
        'a stray derived variable cannot weaken the default' => [['KADUPUL_SESSION_COOKIE_SECURE' => '0'], '1'],
        'a stray derived variable does not undo the opt-out' => [['KADUPUL_INSECURE_HTTP' => '1', 'KADUPUL_SESSION_COOKIE_SECURE' => '1'], '0'],
    ];
});
