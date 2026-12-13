<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class RealtimeGraphHttpTest extends TestCase
{
    public function testPopupPollingAndCachedImageUseTheAdmittedPhysicalEntry(): void
    {
        $root = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir() . '/realtime-graph-http-' . bin2hex(random_bytes(8));
        $files = new Filesystem();
        $files->mkdir([$dir . '/config', $dir . '/include', $dir . '/lib', $dir . '/public', $dir . '/cache'], 0700);
        $files->copy($root . '/app.php', $dir . '/app.php');
        $files->copy($root . '/public/index.php', $dir . '/public/index.php');
        $files->copy($root . '/graph_realtime.php', $dir . '/graph_realtime.php');
        $files->copy($root . '/tests/Fixtures/realtime-graph-http-auth.php', $dir . '/include/auth.php');
        $files->copy($root . '/include/global_session.php', $dir . '/include/global_session.php');
        $files->touch($dir . '/lib/rrd.php');
        $files->dumpFile($dir . '/config/bootstrap.php', '<?php return require ' . var_export($root . '/config/bootstrap.php', true) . ';');
        $files->dumpFile($dir . '/cache/user_fixture_lgi_7.png', "image\0data");
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, '-t', $dir], $dir, [
            'KADUPUL_REALTIME_HTTP_ROOT' => $root,
            'KADUPUL_REALTIME_HTTP_CSRF_SECRET' => bin2hex(random_bytes(32)),
        ]);
        try {
            $server->start();
            $server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'started'));
            $url = 'http://' . $address . '/graph_realtime.php?local_graph_id=7';
            $get = static function (string $path, string $method = 'GET') {
                $body = file_get_contents($path, false, stream_context_create(['http' => ['ignore_errors' => true, 'method' => $method]]));
                return [$body, http_get_last_response_headers()];
            };
            [$popup, $headers] = $get($url);
            self::assertStringContainsString('200 OK', $headers[0]);
            self::assertMatchesRegularExpression('/nonce="([^"]+)"/', $popup);
            preg_match('/nonce="([^"]+)"/', $popup, $nonce);
            self::assertContains("Content-Security-Policy: script-src 'nonce-" . $nonce[1] . "'", $headers);
            self::assertStringContainsString('id="gform"', $popup);
            self::assertStringContainsString("var cactiVersion='realtime-fixture';", $popup);
            self::assertStringContainsString("var urlPath='/';", $popup);
            self::assertMatchesRegularExpression('/var csrfToken="[^"\\s]+";/', $popup);
            self::assertStringContainsString('var csrfMagicToken=csrfToken;', $popup);
            self::assertStringContainsString('<option value="60" selected>1 minute</option>', $popup);
            [$json, $headers] = $get($url . '&action=init');
            self::assertContains('Content-Type: application/json', $headers);
            self::assertSame(base64_encode("image\0data"), json_decode($json, true, 512, JSON_THROW_ON_ERROR)['data']);
            [$image, $headers] = $get($url . '&action=view');
            self::assertSame(base64_encode("image\0data"), $image);
            self::assertContains('Cache-Control: private, no-store', $headers);
            self::assertSame('', $get($url . '&action=view', 'HEAD')[0]);
            [$denied, $headers] = $get(str_replace('id=7', 'id=8', $url) . '&action=view');
            self::assertStringContainsString('403', $headers[0]);
            self::assertSame('', $denied);
            [$body, $headers] = $get('http://' . $address . '/app.php/graphing/viewer/realtime?action=view&local_graph_id=7');
            self::assertStringContainsString('403', $headers[0]);
            self::assertSame('', $body);
        } finally {
            $server->stop(1);
            $files->remove($dir);
        }
    }
}
