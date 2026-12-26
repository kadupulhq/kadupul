<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\GraphMediaHttp;

use Kadupul\Tests\GraphViewerCoverageRegistration;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

dataset('collectors', function (): array {
    return ['local' => [1], 'remote' => [2]];
});

test('physical media urls across collectors', function (int $poller): void {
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
    expect($socket)->toBeResource();
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $environment = [
        'APP_ENV' => getenv('APP_ENV') ?: 'test', 'APP_DEBUG' => '0', 'GRAPH_MEDIA_ROOT' => $root,
        'GRAPH_MEDIA_POLLER' => (string) $poller, 'GRAPH_MEDIA_TRACE' => $dir . '/remote-calls',
    ];
    $measure = [];
    $coverage = GraphViewerCoverageRegistration::active();
    $scenario = 'graph media served by collector ' . $poller;
    if ($coverage !== null) {
        $fs->mkdir($dir . '/coverage');
        $copies = [];
        foreach (['graph_image.php', 'graph_json.php', 'lib/graph_media.php'] as $file) {
            $copies[$dir . '/cacti/' . $file] = $file;
        }
        [$measure, $variables] = GraphViewerCoverageRegistration::child($dir . '/coverage', $scenario, $copies, true);
        $environment += $variables;
    }
    $server = new Process([PHP_BINARY, ...$measure, '-S', $address, '-t', $dir], $dir, $environment);
    $requests = 0;

    try {
        $server->start();
        $server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'started'));
        $get = static function (string $page, string $query, string $method = 'GET', string $headers = '') use ($address, &$requests): array {
            $requests++;
            $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true]]);
            $body = file_get_contents('http://' . $address . '/cacti/' . $page . '?' . $query, false, $context);
            $headers = http_get_last_response_headers();
            expect($headers[0])->toBe('HTTP/1.1 200 OK');
            return [$body, $headers];
        };
        $png = "\x89PNG\r\n\x1a\n\0tail\r\n";
        [$image, $headers] = $get('graph_image.php', 'local_graph_id=7&image_format=png&rra_id=all');
        expect($image)->toBe($png)
            ->and($headers)->toContain('Content-Type: image/png')
            ->and(array_values(preg_grep('/^Cache-Control:/i', $headers)))->toBe(['Cache-Control: max-age=15'])
            ->and(preg_grep('/^Set-Cookie: graph_fixture=admitted/i', $headers))->toHaveCount(1)
            ->and(array_values(preg_grep('/^Content-Security-Policy:/i', $headers)))->toBe(["Content-Security-Policy: default-src 'self'"]);

        [$json, $headers] = $get('graph_json.php', 'local_graph_id=7&image_format=png&rra_id=all');
        $graph = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        expect($graph['rra_id'])->toBe('all')
            ->and($graph['graph_left'])->toBe('52')
            ->and($graph['graph_width'])->toBe('100')
            ->and(base64_decode($graph['image'], true))->toBe($png)
            ->and(array_values(preg_grep('/^Content-Length:/i', $headers)))->toBe(['Content-Length: ' . strlen($json)]);
        [$head, $headers] = $get('graph_json.php', 'local_graph_id=7&image_format=png&rra_id=all', 'HEAD');
        expect($head)->toBe('')
            ->and(array_values(preg_grep('/^Content-Length:/i', $headers)))->toBe(['Content-Length: ' . strlen($json)]);

        [$svg, $headers] = $get('graph_image.php', 'local_graph_id=7');
        expect($headers)->toContain('Content-Type: image/svg+xml')
            ->and($svg)->toStartWith('<svg ');
        [$json] = $get('graph_json.php', 'local_graph_id=7');
        $graph = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        expect($graph['type'])->toBe('svg+xml')
            ->and(base64_decode($graph['image'], true))->toBe($svg);

        [$json] = $get('graph_json.php', 'local_graph_id=8&graph_width=200&graph_height=100&graph_nolegend=1');
        $error = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        expect([$error['image_width'], $error['image_height'], base64_decode($error['image'], true)])->toBe([248, 145, 'PNG error']);
        [$json] = $get('graph_json.php', 'local_graph_id=10');
        $fallback = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        expect([$fallback['image_width'], $fallback['image_height']])->toBe([400, 120])
            ->and(base64_decode($fallback['image'], true))->toBe(file_get_contents($root . '/images/kadupul-error.png'));
        [$denied] = $get('graph_image.php', 'local_graph_id=9');
        expect($denied)->toBe('GRAPH ACCESS DENIED');
        [$json] = $get('graph_json.php', 'local_graph_id=9');
        expect(base64_decode(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['image'], true))->toBe('PNG error');
        if ($poller === 2) {
            $urls = file_get_contents($dir . '/remote-calls');
            expect($urls)->toContain('/cacti/remote_agent.php?action=graph_json&local_graph_id=7&rra_id=all')
                ->not->toContain('local_graph_id=9');
        } else {
            expect($dir . '/remote-calls')->not->toBeFile();
        }
        [$loggedOut] = $get('graph_image.php', 'local_graph_id=7', 'GET', 'Cookie: graph_fixture_login=signed-out');
        expect($loggedOut)->toStartWith('FATAL:');
        [$loggedOut] = $get('graph_json.php', 'local_graph_id=7', 'GET', 'Cookie: graph_fixture_login=signed-out');
        expect(json_decode($loggedOut, true, 512, JSON_THROW_ON_ERROR)['statusText'])->toBe('Not Logged In');
        $options = 'show_source=1&disable_cache=1&graph_theme=dark';
        [$json] = $get('graph_json.php', 'local_graph_id=7&' . $options);
        expect(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['type'])->toBe('svg+xml');
        $calls = file_get_contents($dir . '/remote-calls' . ($poller === 2 ? '' : '-local'));
        expect($calls)->toContain($poller === 2 ? '&print_source=1&disable_cache=1&graph_theme=dark' : '"print_source":"1","disable_cache":true,"graph_theme":"dark"');
        [$json] = $get('graph_json.php', 'local_graph_id=8', 'GET', 'Cookie: graph_fixture_poller=never');
        expect(base64_decode(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['image'], true))->toBe('PNG error')
            ->and(file_get_contents($dir . '/remote-calls-errors'))->toEndWith("The Kadupul Poller has not run yet.\n");
        if ($coverage !== null) {
            // A response can reach the client before the server writes its report.
            for ($attempt = 0; $attempt < 1000 && count(glob($dir . '/coverage/*.coverage.json')) < $requests; $attempt++) {
                usleep(10000);
            }
            GraphViewerCoverageRegistration::admit($coverage, $dir . '/coverage', $scenario, ['graph_image.php', 'graph_json.php', 'lib/graph_media.php',
                'src/Graphing/Infrastructure/Legacy/GraphMediaRequest.php', 'src/Graphing/Infrastructure/Symfony/Controller/GraphMediaController.php'], $requests);
        }
    } finally {
        $server->stop();
        $fs->remove($dir);
    }
})->with('collectors');
