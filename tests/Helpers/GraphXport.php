<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\GraphXport;

require_once dirname(__DIR__) . '/Symfony/GraphViewerCoverageRegistration.php';

/** @param array<array-key, array<string, mixed>>|null $data */
function runExport(array $meta, ?array $data = null): array
{
    [$body, $headers] = runExportResponse(['meta' => $meta, 'data' => $data ?? [['col1' => '1', 'timestamp' => 0]]]);
    return [ltrim($body, "\xEF\xBB\xBF"), $headers];
}

/**
 * Invoke the physical endpoint over HTTP with only the native admission and RRDtool producer replaced.
 *
 * @param array<string, string> $server request variables such as HTTPS that the built-in server cannot supply
 */
function runExportResponse(mixed $result, array $query = [], string $method = 'POST', int $actor = 1, array $server = []): array
{
    $root = dirname(__DIR__, 2);
    $work = sys_get_temp_dir() . '/kadupul-xport-' . bin2hex(random_bytes(6));
    mkdir($work . '/include', 0700, true);
    mkdir($work . '/lib', 0700, true);

    file_put_contents($work . '/include/auth.php', <<<'PHP'
        <?php
        $_SESSION = array('sess_user_id' => (int) getenv('GRAPH_EXPORT_TEST_ACTOR'));
        header('Content-Security-Policy: script-src nonce-native-test');
        setcookie('display_fixture', 'native');
        function get_filter_request_var($name) {}
        function isempty_request_var($name) { return empty($_GET[$name]); }
        function isset_request_var($name) { return isset($_GET[$name]); }
        function get_request_var($name, $default = '') { return $_GET[$name] ?? ($name === 'local_graph_id' ? 5 : $default); }
        function get_nfilter_request_var($name, $default = '') { return get_request_var($name, $default); }
        function cacti_session_close() {}
        function cacti_log() {}
        define('POLLER_VERBOSITY_MEDIUM', 3);
        define('FILTER_VALIDATE_MAX_DATE_AS_INT', 2147483647);
        function html_escape($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
        function number_format_i18n($value, $precision, $base = 1000) { return number_format($value, $precision); }
        final class CactiSecureHeaders { public static function getNonce() { return 'fixture'; } }
        function db_fetch_row_prepared($sql, $params = array()) { return array('base_value' => 1000); }
        function __($text, ...$args) { return vsprintf($text, $args); }
        PHP);
    file_put_contents($work . '/lib/rrd.php', <<<'PHP'
        <?php
        function rrdtool_function_xport($local_graph_id, $rra_id, $data, &$meta, $user = 0) {
            $meta = is_array($GLOBALS['scenario']) ? ($GLOBALS['scenario']['xport_meta'] ?? array()) : array();
            file_put_contents(getcwd() . '/producer.json', json_encode([$local_graph_id, $rra_id, $data, $user]));
            return $GLOBALS['scenario'];
        }
        PHP);
    file_put_contents($work . '/result.json', json_encode($result, JSON_THROW_ON_ERROR));
    file_put_contents($work . '/server.json', json_encode($server, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
    // The regular and privileged suites both run this fixture. Profiler writes during
    // kernel termination must use a cache owned by the user serving this request.
    file_put_contents($work . '/run.php', '<?php $_SERVER = json_decode(file_get_contents(__DIR__ . "/server.json"), true) + $_SERVER; $_SERVER["APP_CACHE_DIR"] = __DIR__ . "/cache"; require ' . var_export($root . '/include/vendor/autoload.php', true)
        . '; $GLOBALS["scenario"] = json_decode(file_get_contents(__DIR__ . "/result.json"), true); require ' . var_export($root . '/graph_xport.php', true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error);
    if ($socket === false) {
        throw new \RuntimeException($error);
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $environment = ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'GRAPH_EXPORT_TEST_ACTOR' => (string) $actor];
    $measure = [];
    $coverage = \Kadupul\Tests\GraphViewerCoverageRegistration::active();
    // A digest keeps large RRDtool results out of the server's environment.
    $scenario = hash('sha256', json_encode([$result, $query, $method, $actor, $server], JSON_THROW_ON_ERROR));
    if ($coverage !== null) {
        mkdir($work . '/coverage', 0700);
        [$measure, $variables] = \Kadupul\Tests\GraphViewerCoverageRegistration::child($work . '/coverage', $scenario);
        $environment += $variables;
    }
    $server = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'display_errors=stderr', ...$measure, '-S', $address, 'run.php'], $work, $environment);
    try {
        $server->start();
        if (!$server->waitUntil(static fn($type, $text) => str_contains($text, 'Development Server'))) {
            throw new \RuntimeException('Could not start the graph export fixture.');
        }
        $options = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]);
        $body = file_get_contents('http://' . $address . '/graph_xport.php?' . http_build_query($query), false, $options);
        $headers = http_get_last_response_headers();
        if ($body === false || !is_array($headers)) {
            throw new \RuntimeException('Missing graph export response.');
        }
        $producer = is_file($work . '/producer.json') ? json_decode(file_get_contents($work . '/producer.json'), true, 512, JSON_THROW_ON_ERROR) : null;
        expect($server->getErrorOutput())->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
        if ($coverage !== null) {
            // The response can reach the client before the server writes its report.
            for ($attempt = 0; $attempt < 1000 && glob($work . '/coverage/*.coverage.json') === []; $attempt++) {
                usleep(10000);
            }
            \Kadupul\Tests\GraphViewerCoverageRegistration::admit($coverage, $work . '/coverage', $scenario, ['graph_xport.php', 'src/Graphing/Infrastructure/Legacy/NativeGraphDisplay.php'], 1);
        }
        return [$body, $headers, $producer];
    } finally {
        $server->stop();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($work);
    }
}

function parseCsv(string $csv): array
{
    return array_map(fn($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));
}

function exportMeta(array $override = array()): array
{
    return $override + array(
        'title_cache' => 'Traffic', 'vertical_label' => 'bits per second', 'start' => 0, 'end' => 60, 'step' => 60,
        'rows' => 1, 'local_graph_id' => 5, 'host_id' => 2, 'columns' => 1, 'legend' => array('col1' => 'Inbound'),
    );
}
