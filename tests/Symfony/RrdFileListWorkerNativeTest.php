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
final class RrdFileListWorkerNativeTest extends TestCase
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

    public function testLocalStorageLeavesTheScanToTheCaller(): void
    {
        self::assertSame(['status' => 'local', 'listing' => ''], $this->runWorker('[]', 0));
    }

    public function testTheProxyListingIsReturnedForTheCallerToRecord(): void
    {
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

        self::assertSame(['status' => 'ok', 'listing' => $listing], $result);
        // Only the listing is asked for: the worker writes nothing through the proxy.
        self::assertSame(['setcnn encryption off', 'setcnn timeout off', 'rrd-list', 'quit'], $commands);
        // The caller records exactly what the proxy stores, named relative to the RRA directory.
        self::assertEquals(
            [new RrdFileRecord('a.rrd', 3, 1700000000), new RrdFileRecord('host/7/b.rrd', 6, 1700000300)],
            LegacyRrdFileInventory::proxyFiles($result['listing'], $rra)
        );
    }

    public function testAnUnreachableProxyIsAFailureNotAnEmptyListing(): void
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertNotFalse($socket);
        self::assertTrue(socket_bind($socket, '127.0.0.1', 0));
        self::assertTrue(socket_getsockname($socket, $address, $port));
        // Nothing listens on the port once the socket is closed.
        socket_close($socket);
        require_once dirname(__DIR__) . '/Helpers/RrdFakeProxy.php';
        $client = rrd_proxy_interop_key();
        $this->useProxy((string) $port, ['rsa_public_key' => $client['public'], 'rsa_private_key' => $client['private'], 'rrdp_fingerprint' => '']);

        self::assertSame(['status' => 'failed', 'listing' => ''], $this->runWorker('[]', 1));
        self::assertStringContainsString('Unable to connect to RRDtool Proxy Server #1', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAnyCommandButTheEmptyOneListsNothing(): void
    {
        foreach (['{"path":"/etc"}', '["rra"]', 'not json'] as $stdin) {
            self::assertSame(['status' => 'failed', 'listing' => ''], $this->runWorker($stdin, 1), $stdin);
        }
        self::assertStringContainsString('ERROR: RRD file listing worker failed: RuntimeException', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAWebRequestIsRefusedBeforeTheWorkerReadsInputOrLoadsCacti(): void
    {
        [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp('legacy-rrd-file-list.php'), 2);

        self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
        self::assertSame('', $body);
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
    }

    /** @return array{status: string, listing: string} */
    private function runWorker(string $stdin, int $exitCode): array
    {
        $process = $this->runMeasuredWorker('legacy-rrd-file-list.php', $stdin);
        $lines = preg_grep('/^' . LegacyRrdFileInventory::MARKER . '=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        self::assertSame($exitCode, $process->getExitCode(), $process->getErrorOutput());

        return json_decode(substr((string) reset($lines), strlen(LegacyRrdFileInventory::MARKER . '=')), true, 4, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $credentials */
    private function useProxy(string $port, array $credentials): void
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
    private function startProxy(array $setup): array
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
    private function finishProxy($process, $stdout): array
    {
        fclose($stdout);
        $status = proc_close($process);
        $stderr = (string) file_get_contents($this->directory . '/proxy.stderr');
        self::assertSame([0, ''], [$status, $stderr]);

        return json_decode((string) file_get_contents($this->directory . '/commands.json'), true, 4, JSON_THROW_ON_ERROR);
    }
}
