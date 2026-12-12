<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace CsrfRefusalRedirectTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function source(string $file, string $function): string
{
    return \test_php_function_source(file_get_contents(dirname(__DIR__, 3) . '/' . $file), $function);
}

/**
 * Run the shipped csrf_error_callback(), with the shipped redirect validation,
 * in its own process so exit cannot end Pest. header() is captured in place
 * of the SAPI; the result is [Location value, status, raised messages].
 *
 * @param array<string, string> $server
 * @param array<string, mixed>  $session
 *
 * @return array{0: string, 1: int, 2: list<string>}
 */
function refuse(string $urlPath, array $server, array $session, bool $viaConstant = false): array
{
    $code = 'namespace IsolatedCsrfRefusal;'
        . ($viaConstant ? '\\define("URL_PATH", ' . var_export($urlPath, true) . ');' : '')
        . '$_SERVER = ' . var_export($server + ['REQUEST_METHOD' => 'POST', 'SERVER_NAME' => 'kadupul.example', 'SERVER_PORT' => '443'], true) . ';'
        . '$_SESSION = ' . var_export($session, true) . ';'
        . 'const POLLER_VERBOSITY_DEBUG = 5;'
        . 'function header(string $line, bool $replace = true, int $status = 0): void { $GLOBALS["sent"] = [$line, $status]; }'
        . 'function raise_message(string $name): void { $GLOBALS["raised"][] = $name; }'
        . 'function cacti_log(...$args): void {}'
        . 'function kadupul_csrf_token(): string { return "fresh"; }'
        . source('lib/functions.php', 'is_urlencoded')
        . source('lib/functions.php', 'sanitize_uri')
        . source('lib/html_utility.php', 'validate_redirect_url')
        . source('include/csrf.php', 'csrf_error_callback')
        . 'register_shutdown_function(function () { echo json_encode([substr($GLOBALS["sent"][0] ?? "", strlen("Location: ")), $GLOBALS["sent"][1] ?? 0, $GLOBALS["raised"] ?? []]); });'
        . ($viaConstant ? 'csrf_error_callback();' : 'csrf_error_callback(' . var_export($urlPath, true) . ');')
        . 'echo "REACHED_CALLER";';
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->not->toBeFalse();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0)->and($errors)->toBe('');

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

/** A Location stays in the installation when it is a path under url_path with no scheme or authority. */
function staysInside(string $location, string $urlPath): bool
{
    $parts = parse_url($location);

    return $parts !== false && !isset($parts['scheme']) && !isset($parts['host'])
        && !str_starts_with($location, '//') && !str_contains($location, '\\')
        && (str_starts_with($location, $urlPath) || !str_starts_with($location, '/'));
}

test('an anonymous refusal goes to the fixed login entry under url_path', function (string $urlPath, string $requestUri) {
    [$location, $status, $raised] = refuse($urlPath, ['REQUEST_URI' => $requestUri], []);

    expect($location)->toBe($urlPath . 'login.php')
        ->and($status)->toBe(303)
        ->and($raised)->toBe(['csrf_timeout']);
})->with([
    'root install' => ['/', '/graphs.php?action=save&id=1'],
    'subdirectory install' => ['/kadupul/', '/kadupul/graphs.php?action=save&id=1'],
    'nested subdirectory page' => ['/kadupul/', '/kadupul/install/install.php'],
]);

test('a plugin csrf_check() refusal uses the URL_PATH global.php defines', function () {
    [$location, $status] = refuse('/kadupul/', ['REQUEST_URI' => '/kadupul/plugins/example/form.php'], [], true);

    expect($location)->toBe('/kadupul/login.php')->and($status)->toBe(303);
});

test('a signed-in refusal returns to the same page', function (string $urlPath, string $requestUri, string $expected) {
    [$location, $status, $raised] = refuse($urlPath, ['REQUEST_URI' => $requestUri], ['sess_user_id' => 1]);

    expect($location)->toBe($expected)
        ->and($status)->toBe(302)
        ->and($raised)->toBe(['csrf_timeout']);
})->with([
    'root install' => ['/', '/graphs.php?id=1', '/graphs.php?id=1'],
    'subdirectory install' => ['/kadupul/', '/kadupul/graphs.php?id=1', '/kadupul/graphs.php?id=1'],
]);

test('an anonymous XMLHttpRequest keeps the same-page refusal', function () {
    [$location, $status] = refuse('/kadupul/', ['REQUEST_URI' => '/kadupul/graphs.php', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], []);

    expect($location)->toBe('/kadupul/graphs.php')->and($status)->toBe(302);
});

test('no refusal redirect leaves the installation', function (string $requestUri, array $session) {
    $server = ['REQUEST_URI' => $requestUri, 'HTTP_HOST' => 'attacker.example', 'HTTP_REFERER' => 'https://attacker.example/'];
    [$location] = refuse('/kadupul/', $server, $session);

    expect(staysInside($location, '/kadupul/'))->toBeTrue()
        ->and($location)->not->toContain('attacker');
})->with([
    'anonymous absolute URI' => ['https://attacker.example/kadupul/graphs.php', []],
    'anonymous protocol-relative URI' => ['//attacker.example/kadupul/graphs.php', []],
    'anonymous backslash URI' => ['/\\attacker.example/graphs.php', []],
    'signed-in absolute URI' => ['https://attacker.example/kadupul/graphs.php', ['sess_user_id' => 1]],
    'signed-in protocol-relative URI' => ['//attacker.example/kadupul/graphs.php', ['sess_user_id' => 1]],
    'signed-in backslash URI' => ['/\\attacker.example/graphs.php', ['sess_user_id' => 1]],
]);
