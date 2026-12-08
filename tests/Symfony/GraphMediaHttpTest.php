<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class GraphMediaHttpTest extends TestCase
{
    public static function collectors(): array
    {
        return ['local' => [1], 'remote' => [2]];
    }

    #[DataProvider('collectors')]
    public function testPhysicalMediaUrlsAcrossCollectors(int $poller): void
    {
        $root = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir() . '/graph-media-http-' . bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->mkdir([$dir . '/cacti/include/vendor', $dir . '/cacti/lib']);
        foreach (['graph_image.php', 'graph_json.php', 'lib/graph_media.php', 'images/kadupul-error.png'] as $file) {
            $fs->copy($root . '/' . $file, $dir . '/cacti/' . $file);
        }
        $fs->dumpFile($dir . '/cacti/include/vendor/autoload.php', '<?php require_once ' . var_export($root . '/include/vendor/autoload.php', true) . ';');
        $fs->copy($root . '/tests/Fixtures/graph-media-native.php', $dir . '/cacti/include/auth.php');
        $fs->dumpFile($dir . '/cacti/lib/rrd.php', '<?php');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, '-t', $dir], $dir, [
            'APP_ENV' => getenv('APP_ENV') ?: 'test', 'APP_DEBUG' => '0', 'GRAPH_MEDIA_ROOT' => $root,
            'GRAPH_MEDIA_POLLER' => (string) $poller, 'GRAPH_MEDIA_TRACE' => $dir . '/remote-calls',
        ]);

        try {
            $server->start();
            $server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'started'));
            $get = static function (string $page, string $query, string $method = 'GET', string $headers = '') use ($address): array {
                $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true]]);
                $body = file_get_contents('http://' . $address . '/cacti/' . $page . '?' . $query, false, $context);
                $headers = http_get_last_response_headers();
                self::assertSame('HTTP/1.1 200 OK', $headers[0]);
                return [$body, $headers];
            };
            $png = "\x89PNG\r\n\x1a\n\0tail\r\n";
            [$image, $headers] = $get('graph_image.php', 'local_graph_id=7&image_format=png&rra_id=all');
            self::assertSame($png, $image);
            self::assertContains('Content-Type: image/png', $headers);
            self::assertSame(['Cache-Control: max-age=15'], array_values(preg_grep('/^Cache-Control:/i', $headers)));
            self::assertCount(1, preg_grep('/^Set-Cookie: graph_fixture=admitted/i', $headers));
            self::assertSame(["Content-Security-Policy: default-src 'self'"], array_values(preg_grep('/^Content-Security-Policy:/i', $headers)));

            [$json, $headers] = $get('graph_json.php', 'local_graph_id=7&image_format=png&rra_id=all');
            $graph = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('all', $graph['rra_id']);
            self::assertSame('52', $graph['graph_left']);
            self::assertSame('100', $graph['graph_width']);
            self::assertSame($png, base64_decode($graph['image'], true));
            self::assertSame(['Content-Length: ' . strlen($json)], array_values(preg_grep('/^Content-Length:/i', $headers)));
            [$head, $headers] = $get('graph_json.php', 'local_graph_id=7&image_format=png&rra_id=all', 'HEAD');
            self::assertSame('', $head);
            self::assertSame(['Content-Length: ' . strlen($json)], array_values(preg_grep('/^Content-Length:/i', $headers)));

            [$svg, $headers] = $get('graph_image.php', 'local_graph_id=7');
            self::assertContains('Content-Type: image/svg+xml', $headers);
            self::assertStringStartsWith('<svg ', $svg);
            [$json] = $get('graph_json.php', 'local_graph_id=7');
            $graph = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('svg+xml', $graph['type']);
            self::assertSame($svg, base64_decode($graph['image'], true));

            [$json] = $get('graph_json.php', 'local_graph_id=8&graph_width=200&graph_height=100&graph_nolegend=1');
            $error = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([248, 145, 'PNG error'], [$error['image_width'], $error['image_height'], base64_decode($error['image'], true)]);
            [$json] = $get('graph_json.php', 'local_graph_id=10');
            $fallback = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([400, 120], [$fallback['image_width'], $fallback['image_height']]);
            self::assertSame(file_get_contents($root . '/images/kadupul-error.png'), base64_decode($fallback['image'], true));
            [$denied] = $get('graph_image.php', 'local_graph_id=9');
            self::assertSame('GRAPH ACCESS DENIED', $denied);
            [$json] = $get('graph_json.php', 'local_graph_id=9');
            self::assertSame('PNG error', base64_decode(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['image'], true));
            if ($poller === 2) {
                $urls = file_get_contents($dir . '/remote-calls');
                self::assertStringContainsString('/cacti/remote_agent.php?action=graph_json&local_graph_id=7&rra_id=all', $urls);
                self::assertStringNotContainsString('local_graph_id=9', $urls);
            } else {
                self::assertFileDoesNotExist($dir . '/remote-calls');
            }
            [$loggedOut] = $get('graph_image.php', 'local_graph_id=7', 'GET', 'Cookie: graph_fixture_login=signed-out');
            self::assertStringStartsWith('FATAL:', $loggedOut);
            [$loggedOut] = $get('graph_json.php', 'local_graph_id=7', 'GET', 'Cookie: graph_fixture_login=signed-out');
            self::assertSame('Not Logged In', json_decode($loggedOut, true, 512, JSON_THROW_ON_ERROR)['statusText']);
        } finally {
            $server->stop();
            $fs->remove($dir);
        }
    }
}
