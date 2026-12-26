<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\CspReportServer;

// Runs the shipped csp_report.php under PHP's built-in server, so the body
// arrives through the real php://input stream rather than a test Request.

beforeEach(function (): void {
    $this->server = null;
    $this->address = '';
    $this->log = '';
    $root = dirname(__DIR__, 3);
    $reservation = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($reservation)->toBeResource($error);
    $this->address = (string) stream_socket_get_name($reservation, false);
    fclose($reservation);
    $this->log = (string) tempnam(sys_get_temp_dir(), 'kadupul-csp-server');
    $environment = getenv();
    $environment['APP_ENV'] = 'test';
    $environment['APP_DEBUG'] = '0';
    $server = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $this->log, '-S', $this->address, '-t', $root], [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $root, $environment);
    expect($server)->toBeResource();
    fclose($pipes[0]);
    $this->server = $server;
    $deadline = microtime(true) + 10;
    do {
        $connection = @stream_socket_client('tcp://' . $this->address, $errno, $error, 0.05);
        if (is_resource($connection)) {
            fclose($connection);

            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    $this->fail('The built-in server did not start: ' . file_get_contents($this->log));
});

afterEach(function (): void {
    if (is_resource($this->server)) {
        proc_terminate($this->server);
        proc_close($this->server);
    }
    if (is_file($this->log)) {
        unlink($this->log);
    }
});

test('the shipped forwarder bounds the real request body', function (): void {
    $prefix = '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://example.test/';
    $suffix = '"}}';
    $atLimit = $prefix . str_repeat('p', 16384 - strlen($prefix) - strlen($suffix)) . $suffix;

    expect(request('GET', ''))->toBe([405, ''])
        ->and(request('POST', str_repeat(' ', 1048576) . $atLimit))->toBe([400, 'Body exceeds size limit'])
        ->and(request('POST', ' ' . $atLimit))->toBe([400, 'Body exceeds size limit'])
        ->and(request('POST', $atLimit))->toBe([204, '']);
    // Logging and its per-address cap are asserted in CspReportRouteTest; every
    // run here posts from 127.0.0.1 into the persistent test limiter.
    assertProcessAlive($this->server);
});

/** @param resource|null $server */
function assertProcessAlive($server): void
{
    expect($server)->toBeResource()
        ->and(proc_get_status($server)['running'])->toBeTrue('The built-in server exited.');
}

/** @return array{int, string} */
function request(string $method, string $body): array
{
    $context = stream_context_create(['http' => ['method' => $method, 'header' => 'Content-Type: application/csp-report', 'content' => $body, 'ignore_errors' => true, 'timeout' => 30]]);
    $content = file_get_contents('http://' . test()->address . '/csp_report.php', false, $context);
    $headers = http_get_last_response_headers() ?? [];
    expect($content)->toBeString()
        ->and($headers[0] ?? '')->toMatch('/\AHTTP\/1\.[01] \d{3} /');

    return [(int) substr($headers[0], 9, 3), $content];
}
