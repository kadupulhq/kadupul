<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Kadupul\Platform\Infrastructure\Legacy\LegacyRrdFileInventory;
use PHPUnit\Framework\TestCase;

/**
 * Runs bin/legacy-rrd-file-list.php unmodified through the real legacy
 * bootstrap, against a disposable schema and, for proxy storage, the
 * one-connection RRDtool proxy in tests/Fixtures/rrd-fake-proxy.php.
 */
abstract class RrdFileListWorkerNativeFixture extends TestCase
{
    use NativeLegacyInstallation;

    protected function setUp(): void
    {
        if (!function_exists('socket_create')) {
            self::markTestSkipped('The sockets extension is required for the RRDtool proxy session.');
        }
        $this->installLegacy('rrd-file-list', ['legacy-rrd-file-list.php']);
    }

    protected function tearDown(): void
    {
        $this->uninstallLegacy();
    }

    /** @return array{status: string, listing: string} */
    protected function runWorker(string $stdin, int $exitCode): array
    {
        $process = $this->runLegacyScript('legacy-rrd-file-list.php', $stdin);
        $lines = preg_grep('/^' . LegacyRrdFileInventory::MARKER . '=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        self::assertSame($exitCode, $process->getExitCode(), $process->getErrorOutput());

        return json_decode(substr((string) reset($lines), strlen(LegacyRrdFileInventory::MARKER . '=')), true, 4, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $credentials */
    protected function useProxy(string $port, array $credentials): void
    {
        $settings = $this->database->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)');
        foreach (['storage_location' => '1', 'rrdp_server' => '127.0.0.1', 'rrdp_port' => $port] + $credentials as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
    }

    /**
     * @param array<string, mixed> $setup
     * @return array{resource, resource, string}
     */
    protected function startProxy(array $setup): array
    {
        $root = dirname(__DIR__, 2);
        self::assertNotFalse(file_put_contents($this->directory . '/proxy.json', json_encode($setup + [
            'autoload' => $root . '/include/vendor/autoload.php', 'rrdproxy' => null, 'key_reply' => 'key',
        ], JSON_THROW_ON_ERROR)));
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'auto_prepend_file=', $root . '/tests/Fixtures/rrd-fake-proxy.php', $this->directory],
            [1 => ['pipe', 'w'], 2 => ['file', $this->directory . '/proxy.stderr', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $port = trim((string) fgets($pipes[1]));
        self::assertMatchesRegularExpression('/\A\d+\z/', $port, (string) @file_get_contents($this->directory . '/proxy.stderr'));

        return [$process, $pipes[1], $port];
    }

    /**
     * @param resource $process
     * @param resource $stdout
     * @return list<string|false>
     */
    protected function finishProxy($process, $stdout): array
    {
        fclose($stdout);
        $status = proc_close($process);
        $stderr = (string) file_get_contents($this->directory . '/proxy.stderr');
        self::assertSame([0, ''], [$status, $stderr]);

        return json_decode((string) file_get_contents($this->directory . '/commands.json'), true, 4, JSON_THROW_ON_ERROR);
    }
}

pest()->extend(RrdFileListWorkerNativeFixture::class);

test('local storage leaves the scan to the caller', function (): void {
    expect($this->runWorker('[]', 0))->toBe(['status' => 'local', 'listing' => '']);
});

test('the proxy listing is returned for the caller to record', function (): void {
    require_once dirname(__DIR__) . '/Helpers/RrdFakeProxy.php';
    $client = rrd_proxy_interop_key();
    $proxy = rrd_proxy_interop_key();
    $rra = $this->directory . '/rra/';
    $listing = $rra . "a.rrd,3,1700000000\r\n" . $rra . "host/7/b.rrd,6,1700000300";
    [$process, $stdout, $port] = $this->startProxy([
        'proxy_private_key' => $proxy['private'], 'proxy_public_key' => $proxy['public'], 'client_fingerprint' => $client['fingerprint'],
        'replies' => ['rrd-list' => [$listing . "\r\nOK u:0.00 s:0.00 r:0.00\n"]],
    ]);
    $this->useProxy($port, ['rsa_public_key' => $client['public'], 'rsa_private_key' => $client['private'], 'rrdp_fingerprint' => $proxy['fingerprint']]);

    $result = $this->runWorker('[]', 0);
    $commands = $this->finishProxy($process, $stdout);

    expect($result)->toBe(['status' => 'ok', 'listing' => $listing]);
    // Only the listing is asked for: the worker writes nothing through the proxy.
    expect($commands)->toBe(['setcnn encryption off', 'setcnn timeout off', 'rrd-list', 'quit']);
    // The caller records exactly what the proxy stores, named relative to the RRA directory.
    expect(LegacyRrdFileInventory::proxyFiles($result['listing'], $rra))->toEqual([new RrdFileRecord('a.rrd', 3, 1700000000), new RrdFileRecord('host/7/b.rrd', 6, 1700000300)]);
});

test('an unreachable proxy is a failure not an empty listing', function (): void {
    $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    self::assertNotFalse($socket);
    expect(socket_bind($socket, '127.0.0.1', 0))->toBeTrue();
    expect(socket_getsockname($socket, $address, $port))->toBeTrue();
    // Nothing listens on the port once the socket is closed.
    socket_close($socket);
    require_once dirname(__DIR__) . '/Helpers/RrdFakeProxy.php';
    $client = rrd_proxy_interop_key();
    $this->useProxy((string) $port, ['rsa_public_key' => $client['public'], 'rsa_private_key' => $client['private'], 'rrdp_fingerprint' => '']);

    expect($this->runWorker('[]', 1))->toBe(['status' => 'failed', 'listing' => '']);
    expect((string) file_get_contents($this->directory . '/log/cacti.log'))->toContain('Unable to connect to RRDtool Proxy Server #1');
});

test('any command but the empty one lists nothing', function (): void {
    foreach (['{"path":"/etc"}', '["rra"]', 'not json'] as $stdin) {
        expect($this->runWorker($stdin, 1))->toBe(['status' => 'failed', 'listing' => ''], $stdin);
    }
    expect((string) file_get_contents($this->directory . '/log/cacti.log'))->toContain('ERROR: RRD file listing worker failed: RuntimeException');
});

test('a web request is refused before the worker reads input or loads cacti', function (): void {
    [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp('legacy-rrd-file-list.php'), 2);

    self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
    expect($body)->toBe('');
    self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
});
