<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use PHPUnit\Framework\TestCase;

/**
 * Runs the shipped csp_report.php under PHP's built-in server, so the body
 * arrives through the real php://input stream rather than a test Request.
 */
final class CspReportServerTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $address = '';
    private string $log = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $reservation = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($reservation, $error);
        $this->address = (string) stream_socket_get_name($reservation, false);
        fclose($reservation);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'kadupul-csp-server');
        $environment = getenv();
        $environment['APP_ENV'] = 'test';
        $environment['APP_DEBUG'] = '0';
        $server = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $this->log, '-S', $this->address, '-t', $root], [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $root, $environment);
        self::assertIsResource($server);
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
        self::fail('The built-in server did not start: ' . file_get_contents($this->log));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testTheShippedForwarderBoundsTheRealRequestBody(): void
    {
        $prefix = '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://example.test/';
        $suffix = '"}}';
        $atLimit = $prefix . str_repeat('p', 16384 - strlen($prefix) - strlen($suffix)) . $suffix;

        self::assertSame([405, ''], $this->request('GET', ''));
        self::assertSame([400, 'Body exceeds size limit'], $this->request('POST', str_repeat(' ', 1048576) . $atLimit));
        self::assertSame([400, 'Body exceeds size limit'], $this->request('POST', ' ' . $atLimit));
        self::assertSame([204, ''], $this->request('POST', $atLimit));
        // Logging and its per-address cap are asserted in CspReportRouteTest; every
        // run here posts from 127.0.0.1 into the persistent test limiter.
        self::assertProcessAlive($this->server);
    }

    /** @param resource|null $server */
    private static function assertProcessAlive($server): void
    {
        self::assertIsResource($server);
        self::assertTrue(proc_get_status($server)['running'], 'The built-in server exited.');
    }

    /** @return array{int, string} */
    private function request(string $method, string $body): array
    {
        $context = stream_context_create(['http' => ['method' => $method, 'header' => 'Content-Type: application/csp-report', 'content' => $body, 'ignore_errors' => true, 'timeout' => 30]]);
        $content = file_get_contents('http://' . $this->address . '/csp_report.php', false, $context);
        $headers = http_get_last_response_headers() ?? [];
        self::assertIsString($content);
        self::assertMatchesRegularExpression('/\AHTTP\/1\.[01] \d{3} /', $headers[0] ?? '');

        return [(int) substr($headers[0], 9, 3), $content];
    }
}
