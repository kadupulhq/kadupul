<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\RealtimeGraphHttp;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

test('popup polling and cached image use the admitted physical entry', function (): void {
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
    expect($socket)->toBeResource();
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
        expect($headers[0])->toContain('200 OK')
            ->and($popup)->toMatch('/nonce="([^"]+)"/');
        preg_match('/nonce="([^"]+)"/', $popup, $nonce);
        expect($headers)->toContain("Content-Security-Policy: script-src 'nonce-" . $nonce[1] . "'")
            ->and($popup)->toContain('id="gform"')
            ->toContain("var cactiVersion='realtime-fixture';")
            ->toContain("var urlPath='/';")
            ->toMatch('/var csrfToken="[^"\\s]+";/')
            ->toContain('var csrfMagicToken=csrfToken;')
            ->toContain('<option value="60" selected>1 minute</option>')
            ->toContain('<option value="60" selected>60%</option>');
        [$json, $headers] = $get($url . '&action=init');
        expect($headers)->toContain('Content-Type: application/json')
            ->and(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['data'])->toBe(base64_encode("image\0data"));
        foreach (['' => 60, '&size=40' => 40, '&size=55' => 100, '&size=-1' => 100, '&size=110' => 100] as $query => $size) {
            $files->remove($dir . '/cache/dimensions.json');
            [$reply] = $get($url . '&action=countdown' . $query);
            expect(json_decode($reply, true, 512, JSON_THROW_ON_ERROR)['size'])->toBe((string) $size)
                ->and(json_decode(file_get_contents($dir . '/cache/dimensions.json'), true, 512, JSON_THROW_ON_ERROR))->toBe([8 * $size, 2 * $size]);
        }
        [$image, $headers] = $get($url . '&action=view');
        expect($image)->toBe(base64_encode("image\0data"))
            ->and($headers)->toContain('Cache-Control: private, no-store')
            ->and($get($url . '&action=view', 'HEAD')[0])->toBe('');
        [$denied, $headers] = $get(str_replace('id=7', 'id=8', $url) . '&action=view');
        expect($headers[0])->toContain('403')
            ->and($denied)->toBe('');
        [$body, $headers] = $get('http://' . $address . '/app.php/graphing/viewer/realtime?action=view&local_graph_id=7');
        expect($headers[0])->toContain('403')
            ->and($body)->toBe('');
    } finally {
        $server->stop(1);
        $files->remove($dir);
    }
});
