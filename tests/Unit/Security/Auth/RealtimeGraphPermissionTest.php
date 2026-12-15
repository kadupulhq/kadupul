<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * graph_realtime.php is a guest page, so include/auth.php returns before it
 * checks the Real-time realm (25). The init, timespan, interval and countdown
 * actions start poller_realtime.php, which polls every device behind the
 * graph, and the graph permission was checked only afterwards by the
 * renderer. The page now refuses before polling when real-time is disabled,
 * the user lacks the realm or may not view the graph.
 *
 * graph_realtime.php runs in a child process with include/auth.php and
 * lib/rrd.php replaced by empty files and the helpers it calls stubbed.
 */

/**
 * @param array<string, mixed> $options
 *
 * @return array{status: int, polled: bool, rendered: bool, saved: array<string, mixed>, graph_checks: list<array{0: int, 1: int}>, output: string}
 */
function realtime_gate_run(array $options): array
{
    $options += array(
        'action'  => 'init',
        'graph'   => '7',
        'enabled' => 'on',
        'realm'   => true,
        'graph_allowed' => true,
        'method'  => 'GET',
        'request' => array(),
        'headers' => array(),
        'session' => array('sess_user_id' => 42, 'sess_realtime_hash' => 'abc123'),
        // RRDtool, the collector and the realtime image cache, as the page's helpers see them.
        'error_image' => true,
        'graph_row' => array(),
        'image_type' => '1',
        'interval_setting' => 10,
        'poll_status' => 0,
        'render' => 'IMAGE',
        'cache' => 'CACHED',
        'cache_link' => false,
        'cache_dir' => 'writable',
    );

    $root = dirname(__DIR__, 4);
    $dir  = sys_get_temp_dir() . '/realtime-gate-' . bin2hex(random_bytes(8));

    mkdir($dir . '/include', 0700, true);
    mkdir($dir . '/lib', 0700);
    file_put_contents($dir . '/include/auth.php', '<?php');
    file_put_contents($dir . '/include/global_session.php', '<?php');
    file_put_contents($dir . '/lib/rrd.php', '<?php');
    file_put_contents($dir . '/outside.png', 'OUTSIDE');
    if ($options['cache_dir'] !== 'missing') {
        mkdir($dir . '/cache', 0700);
        if ($options['cache_link']) {
            symlink($dir . '/outside.png', $dir . '/cache/user_abc123_lgi_7.png');
        } elseif ($options['cache'] !== null) {
            file_put_contents($dir . '/cache/user_abc123_lgi_7.png', $options['cache']);
        }
        if ($options['cache_dir'] === 'read-only') {
            chmod($dir . '/cache', 0500);
        }
    }

    $program = <<<'PHP'
$_SERVER['SCRIPT_FILENAME'] = $argv[1] . '/graph_realtime.php';
$_SERVER['SCRIPT_NAME'] = '/graph_realtime.php';
$_SERVER['REQUEST_URI'] = '/graph_realtime.php';
require $argv[1] . '/include/global_constants.php';
require $argv[1] . '/lib/html_utility.php';
require $argv[1] . '/lib/headers_secure.php';
$options = json_decode($argv[2], true);
function generate_hash() { $GLOBALS['trace']['hashes']++; return 'abc123'; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function die_html_input_error(...$args) { http_response_code(400); exit; }
function read_user_setting($name, $default = null) { return $name === 'realtime_interval' ? $GLOBALS['options']['interval_setting'] : $default; }
function set_user_setting($name, $value) { $GLOBALS['trace']['saved'][$name] = $value; }
function read_config_option($name) {
    if ($name === 'realtime_interval') return 10;
    if ($name === 'realtime_enabled') return $GLOBALS['options']['enabled'];
    if ($name === 'path_php_binary') return '/usr/bin/php';
    return getcwd() . '/cache';
}
function db_fetch_row_prepared(...$args) { return $GLOBALS['options']['graph_row']; }
function db_fetch_cell_prepared(...$args) { return $GLOBALS['options']['image_type']; }
function get_guest_account() { return 0; }
function cacti_log(...$args) {}
function __($text) { return $text; }
function html_escape($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function is_realm_allowed($realm) { return $realm === 25 && $GLOBALS['options']['realm']; }
function is_graph_allowed($local_graph_id, $user) {
    $GLOBALS['trace']['graph_checks'][] = array((int) $local_graph_id, (int) $user);
    return $GLOBALS['options']['graph_allowed'];
}
function rrdtool_create_error_image($message, ...$size) { return $GLOBALS['options']['error_image'] ? 'ERROR:' . $message . ($size === array() ? '' : '@' . implode('x', $size)) : false; }
function cacti_exec($binary, $args, &$output, $timeout) { $GLOBALS['trace']['polled'] = true; return $GLOBALS['options']['poll_status']; }
function rrdtool_function_graph(...$args) {
    $GLOBALS['trace']['rendered'] = true;
    $GLOBALS['trace']['graph_options'][] = $args[2];
    if (!empty($args[2]['get_error'])) {
        echo 'RRDtool: no data';
        return '';
    }
    return $GLOBALS['options']['render'];
}
function html_common_header($title, $theme = '', $printTitle = true) {
    echo ($printTitle ? '<title>' . htmlspecialchars($title, ENT_QUOTES) . '</title>' : '') . '<meta name="native-header">';
}
function get_selected_theme() { return 'modern'; }
$config = array('base_path' => getcwd(), 'url_path' => '/cacti/', 'include_path' => $argv[1] . '/include', 'is_web' => false);
$trace = array('hashes' => 0, 'polled' => false, 'rendered' => false, 'saved' => array(), 'graph_checks' => array());
$_SESSION = $options['session'];
$before = $_SESSION;
$realtime_window = array(60 => '1 minute');
$realtime_refresh = array(10 => '10 seconds', 20 => '20 seconds');
$_REQUEST = array('action' => $options['action'], 'local_graph_id' => $options['graph']) + $options['request'];
$_SERVER['REQUEST_METHOD'] = $options['method'];
$_SERVER['SERVER_NAME'] = 'kadupul.example.com';
foreach ($options['headers'] as $name => $value) { $_SERVER[$name] = $value; }
require $argv[1] . '/include/csrf.php';
register_shutdown_function(function () {
    $output = '';
    while (ob_get_level()) {
        $output = ob_get_clean() . $output;
    }
    echo json_encode($GLOBALS['trace'] + array('status' => http_response_code() ?: 200, 'output' => $output, 'before' => $GLOBALS['before'], 'session' => $_SESSION));
    $GLOBALS['nativeChildCoverageMarkers'][] = 'realtime-state-readback';
});
ob_start();
require $argv[1] . '/graph_realtime.php';
PHP;

    // include/csrf.php only declares functions, so it records executed lines
    // only when graph_realtime.php reaches its cross-site GET guard.
    $polling = array('init', 'timespan', 'interval', 'countdown');
    $guarded = in_array($options['action'], $polling, true)
        || ($options['action'] !== 'view' && array_intersect_key($options['request'], array_flip(array('ds_step', 'graph_start', 'size', 'graph_nolegend'))) !== array());
    $hits = $guarded ? array('graph_realtime.php', 'include/csrf.php', 'lib/html_utility.php') : array('graph_realtime.php', 'lib/html_utility.php');
    $registration = child_coverage_registration(__FILE__, 'realtime-controller', $options, array('realtime-state-readback'), $hits, array('include/global_constants.php', 'graph_realtime.php', 'lib/headers_secure.php',
        'src/Graphing/Infrastructure/Legacy/RealtimeGraphRequest.php', 'src/Graphing/Infrastructure/Legacy/RealtimeGraphImage.php',
        'src/Graphing/Infrastructure/Symfony/Controller/RealtimeGraphController.php', 'src/Graphing/Infrastructure/Symfony/Security/NativeGraphAdmissionVoter.php'));
    $registration['collectorPrelude'] = 'define("REALTIME_AUTH_TEST_COVERAGE", true);define("REALTIME_CONTROLLER_TEST_COVERAGE", true);';
    try {
        $process = proc_open(
            child_coverage_command(array(PHP_BINARY, '-r', $program, $root, json_encode($options)), $coverage_dir, $registration),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $dir
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start graph_realtime.php probe');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0 || $stderr !== '') {
            throw new RuntimeException($stderr . $stdout);
        }

        child_coverage_collect($coverage_dir);
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        if (is_dir($dir . '/cache')) {
            chmod($dir . '/cache', 0700);
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}

dataset('polling actions', array('init', 'timespan', 'interval', 'countdown'));

dataset('refusals', array(
    'real-time disabled' => array(array('enabled' => ''), 'Real-time has been disabled by your administrator.', array()),
    'no Real-time realm' => array(array('realm' => false), 'Permission Denied', array()),
    'graph not allowed'  => array(array('graph_allowed' => false), 'Permission Denied', array(array(7, 42))),
));

test('a refused real-time request polls nothing and saves nothing', function ($action, $options, $message, $checks) {
    $run   = realtime_gate_run(array('action' => $action) + $options);
    if ($message === 'Permission Denied') {
        expect($run['polled'])->toBeFalse()->and($run['rendered'])->toBeFalse()
            ->and($run['saved'])->toBe(array())->and($run['graph_checks'])->toBe($checks)
            ->and($run['status'])->toBe(403)->and($run['output'])->toBe('');
        return;
    }
    $reply = json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR);

    expect($run['polled'])->toBeFalse()
        ->and($run['rendered'])->toBeFalse()
        ->and($run['saved'])->toBe(array())
        ->and($run['graph_checks'])->toBe($checks)
        ->and($run['status'])->toBe(200)
        ->and(base64_decode($reply['data']))->toBe('ERROR:' . $message)
        ->and(array_keys($reply))->toBe(array('local_graph_id', 'top', 'left', 'ds_step', 'graph_start', 'size', 'thumbnails', 'data', 'image_format'))
        ->and($reply['ds_step'])->toBe('10')
        ->and($reply['graph_start'])->toBe('-60')
        ->and($reply['size'])->toBe('100');
})->with('polling actions')->with('refusals');

test('an allowed real-time request checks the graph and then polls', function ($action) {
    $run = realtime_gate_run(array('action' => $action));

    expect($run['graph_checks'])->toBe(array(array(7, 42)))
        ->and($run['polled'])->toBeTrue()
        ->and($run['rendered'])->toBeTrue()
        ->and($run['status'])->toBe(200);
})->with('polling actions');

test('a graph id that is not positive is still rejected before any permission lookup', function ($graph) {
    $run = realtime_gate_run(array('graph' => $graph));

    expect($run['status'])->toBe(400)
        ->and($run['graph_checks'])->toBe(array())
        ->and($run['polled'])->toBeFalse();
})->with(array('0', '-1', ''));

test('view refuses the cached image to a user who may not see the graph', function ($options) {
    $run = realtime_gate_run(array('action' => 'view') + $options);

    expect($run['status'])->toBe(403)
        ->and($run['output'])->toBe('');
})->with(array(
    'real-time disabled' => array(array('enabled' => '')),
    'no Real-time realm' => array(array('realm' => false)),
    'graph not allowed'  => array(array('graph_allowed' => false)),
));

test('view still returns the cached image to an allowed user', function () {
    $run = realtime_gate_run(array('action' => 'view'));

    expect($run['status'])->toBe(200)
        ->and($run['output'])->toBe(base64_encode('CACHED'));
});

test('the real-time page tells a user without the realm that permission is denied', function () {
    $run = realtime_gate_run(array('action' => '', 'realm' => false));

    expect($run['output'])->toContain('Permission Denied')
        ->and($run['polled'])->toBeFalse();
});

/*
 * The four real-time preferences were saved on every request, and
 * include/realtime.js sent them all by GET. The CSRF check applies only to
 * POST, so another site could rewrite a user's saved preferences. Polling
 * a graph stays a GET; only a POST, which has passed the CSRF check, saves.
 */
dataset('preference request', array(
    array(array('ds_step' => '30', 'graph_start' => '-300', 'size' => '50', 'graph_nolegend' => 'true')),
));

test('a real-time GET polls the graph without saving preferences', function ($action, $request) {
    $run = realtime_gate_run(array('action' => $action, 'method' => 'GET', 'request' => $request));

    expect($run['polled'])->toBeTrue()
        ->and($run['saved'])->toBe(array());
})->with('polling actions')->with('preference request');

test('a real-time POST saves the preferences', function ($action, $request) {
    $run = realtime_gate_run(array('action' => $action, 'method' => 'POST', 'request' => $request));

    expect($run['polled'])->toBeTrue()
        ->and($run['saved'])->toBe(array('realtime_interval' => 30, 'realtime_gwindow' => 300, 'realtime_size' => 50, 'realtime_nolegend' => 'true'));
})->with('polling actions')->with('preference request');

test('opening the real-time page saves preferences only from a POST', function ($request) {
    $get  = realtime_gate_run(array('action' => '', 'enabled' => '', 'method' => 'GET', 'request' => $request));
    $post = realtime_gate_run(array('action' => '', 'enabled' => '', 'method' => 'POST', 'request' => $request));

    expect($get['output'])->toContain('Real-time has been disabled')
        ->and($get['saved'])->toBe(array())
        ->and($post['saved'])->toBe(array('realtime_interval' => 30, 'realtime_gwindow' => 300, 'realtime_size' => 50, 'realtime_nolegend' => 'true'));
})->with('preference request');

dataset('realtime transient controls', array(
    'initialize' => array('init', array()),
    'timespan' => array('timespan', array('graph_start' => '-600')),
    'interval' => array('interval', array('ds_step' => '20')),
    'countdown' => array('countdown', array()),
    'unknown default dispatch' => array('unknown', array('size' => '150')),
    'page interval' => array('', array('ds_step' => '20')),
    'page timespan' => array('', array('graph_start' => '-600')),
    'page size' => array('', array('size' => '150')),
    'page legend' => array('', array('graph_nolegend' => 'true')),
));

test('foreign realtime controls refuse before transient state, graph lookup or work', function ($action, $request) {
    $run = realtime_gate_run(array('action' => $action, 'request' => $request,
        'enabled' => in_array($action, array('init', 'timespan', 'interval', 'countdown'), true) ? 'on' : '',
        'session' => array('sess_user_id' => 42, 'sess_realtime_ds_step' => '10'),
        'headers' => array('HTTP_ORIGIN' => 'https://foreign.example.com')));
    expect($run['status'])->toBe(405)->and($run['session'])->toBe($run['before'])
        ->and($run['hashes'])->toBe(0)->and($run['graph_checks'])->toBe(array())->and($run['polled'])->toBeFalse()
        ->and($run['rendered'])->toBeFalse()->and($run['saved'])->toBe(array())->and($run['output'])->toBe('');
})->with('realtime transient controls');

test('same-site cross-origin realtime polling is refused', function () {
    $run = realtime_gate_run(array('headers' => array('HTTP_SEC_FETCH_SITE' => 'same-site')));
    expect($run['status'])->toBe(405)->and($run['session'])->toBe($run['before'])
        ->and($run['polled'])->toBeFalse()->and($run['graph_checks'])->toBe(array());
});

test('supported realtime GET polling remains admitted', function ($headers) {
    $run = realtime_gate_run(array('action' => 'interval', 'request' => array('ds_step' => '20'), 'headers' => $headers));
    expect($run['status'])->toBe(200)->and($run['polled'])->toBeTrue()
        ->and($run['session']['sess_realtime_ds_step'])->toBe(20)->and($run['saved'])->toBe(array());
})->with(array(
    'header-less caller' => array(array()),
    'same-origin fetch' => array(array('HTTP_SEC_FETCH_SITE' => 'same-origin')),
    'origin fallback' => array(array('HTTP_ORIGIN' => 'https://kadupul.example.com')),
    'subdirectory referer' => array(array('HTTP_REFERER' => 'https://kadupul.example.com/cacti/graph.php?local_graph_id=7')),
));

test('read-only cached view preserves compatibility with foreign requests', function () {
    $run = realtime_gate_run(array('action' => 'view', 'headers' => array('HTTP_ORIGIN' => 'https://foreign.example.com')));
    expect($run['status'])->toBe(200)->and(base64_decode($run['output'], true))->toBe('CACHED')
        ->and($run['session'])->toBe($run['before'])->and($run['polled'])->toBeFalse()->and($run['saved'])->toBe(array());
});

test('untouched realtime page GET preserves ordinary display compatibility', function () {
    $run = realtime_gate_run(array('action' => '', 'enabled' => '', 'headers' => array('HTTP_ORIGIN' => 'https://foreign.example.com')));
    expect($run['status'])->toBe(200)->and($run['output'])->toContain('Real-time has been disabled')
        ->and($run['saved'])->toBe(array())->and($run['polled'])->toBeFalse();
});


test('enabled untouched realtime page GET renders its normal controls', function () {
    $run = realtime_gate_run(array('action' => '', 'headers' => array('HTTP_ORIGIN' => 'https://foreign.example.com')));
    $document = new DOMDocument();
    $document->loadHTML($run['output']);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//form[@id="gform"]/input[@id="url_path" and @value="/cacti/"]')->length)->toBe(1)
        ->and($xpath->query('//form[@id="gform"]/input[@id="local_graph_id" and @value="7"]')->length)->toBe(1)
        ->and($run['status'])->toBe(200)
        ->and($run['saved'])->toBe(array())->and($run['polled'])->toBeFalse();
});

test('same-origin page selection remains transient', function () {
    $run = realtime_gate_run(array('action' => '', 'request' => array('size' => '50'), 'headers' => array('HTTP_SEC_FETCH_SITE' => 'same-origin')));
    expect($run['status'])->toBe(200)->and($run['session']['sess_realtime_size'])->toBe(50)
        ->and($run['saved'])->toBe(array())->and($run['polled'])->toBeFalse()->and($run['output'])->toContain('id="gform"');
});

test('invalid legend preference is refused before polling or saving', function () {
    $run = realtime_gate_run(['request' => ['graph_nolegend' => 'maybe']]);
    expect($run['status'])->toBe(400)->and($run['polled'])->toBeFalse()->and($run['saved'])->toBe([]);
});

test('polling passes the display overrides and the stored graph size to RRDtool', function () {
    $run = realtime_gate_run(array('request' => array('graph_height' => '150', 'graph_width' => '500', 'graph_end' => '1700000000', 'show_source' => '1', 'ds_step' => '-5', 'size' => '50'),
        'graph_row' => array('width' => 600, 'height' => 200), 'image_type' => '3'));
    $options = $run['graph_options'][0];
    expect($run['status'])->toBe(200)
        ->and(array($options['graph_width'], $options['graph_height']))->toBe(array(300, 100))
        ->and($options['graph_end'])->toBe(1700000000)->and($options['print_source'])->toBe('1')
        ->and($options['ds_step'])->toBe(10)->and($options['image_format'])->toBe('svg+xml')
        ->and(json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR)['data'])->toBe(base64_encode('CACHED'));
});

test('polling takes the image format from the request or the stored graph', function (array $request, string $type, string $format) {
    $run = realtime_gate_run(array('request' => $request, 'image_type' => $type));
    expect($run['graph_options'][0]['image_format'])->toBe($format)
        ->and(json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR)['image_format'])->toBe($format);
})->with(array(
    'stored PNG' => array(array(), '1', 'png'),
    'stored unknown' => array(array(), '9', 'png'),
    'requested PNG' => array(array('image_format' => 'PNG'), '3', 'png'),
    'requested SVG' => array(array('image_format' => 'svg'), '1', 'svg+xml'),
    'requested other' => array(array('image_format' => 'gif'), '3', 'png'),
));

test('a timespan change without a size request draws the graph at its full size', function () {
    $run = realtime_gate_run(array('action' => 'timespan', 'session' => array('sess_user_id' => 42, 'sess_realtime_hash' => 'abc123', 'sess_realtime_size' => '50')));
    expect($run['status'])->toBe(200)
        ->and(array($run['graph_options'][0]['graph_width'], $run['graph_options'][0]['graph_height']))->toBe(array(425, 125));
});

test('polling refuses an unusable interval and a failed collector', function (array $options, int $status) {
    $run = realtime_gate_run($options);
    expect($run['status'])->toBe($status)->and($run['output'])->toBe('')->and($run['rendered'])->toBeFalse();
})->with(array(
    'interval that is not a number' => array(array('interval_setting' => 'often'), 400),
    'collector failure' => array(array('poll_status' => 2), 503),
));

test('a completed poll without a cached image returns empty image data', function () {
    $run = realtime_gate_run(array('cache' => null));
    expect($run['status'])->toBe(200)
        ->and($run['polled'])->toBeTrue()
        ->and($run['rendered'])->toBeTrue()
        ->and(json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR)['data'])->toBe('');
});

test('polling turns an RRDtool error into an error image of the graph size', function (array $options, string $image) {
    $run = realtime_gate_run($options);
    expect($run['status'])->toBe(200)
        ->and(base64_decode(json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR)['data'], true))->toBe($image);
})->with(array(
    'error written to the image file' => array(array('cache' => 'ERROR: opening the RRD file'), 'ERROR:ERROR: opening the RRD file@425x125'),
    'no image and no error' => array(array('render' => ''), 'ERROR:RRDtool: no data@425x125'),
    'no image library' => array(array('render' => '', 'error_image' => false), (string) file_get_contents(dirname(__DIR__, 4) . '/images/kadupul-error.png')),
));

test('a disabled poll without an image library returns the bundled error image', function () {
    $run = realtime_gate_run(array('enabled' => '', 'error_image' => false));
    expect(base64_decode(json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR)['data'], true))
        ->toBe(file_get_contents(dirname(__DIR__, 4) . '/images/kadupul-error.png'))->and($run['polled'])->toBeFalse();
});

test('a link in the realtime cache is neither written through nor read', function () {
    $poll = realtime_gate_run(array('cache_link' => true));
    $view = realtime_gate_run(array('action' => 'view', 'cache_link' => true));
    expect($poll['status'])->toBe(503)->and($poll['polled'])->toBeFalse()->and($poll['rendered'])->toBeFalse()
        ->and($view['status'])->toBe(200)->and($view['output'])->toBe('');
});

test('the real-time page explains a cache directory it cannot use', function (string $directory, string $message) {
    $run = realtime_gate_run(array('action' => '', 'cache_dir' => $directory));
    expect($run['status'])->toBe(200)->and($run['output'])->toContain($message)->not->toContain('id="gform"');
})->with(array(
    'missing' => array('missing', 'The Image Cache Directory does not exist.'),
    'read-only' => array('read-only', 'The Image Cache Directory is not writable.'),
));

test('the real-time page is a titled, labelled document in the session language', function () {
    $run = realtime_gate_run(array('action' => ''));
    $document = new DOMDocument();
    $document->loadHTML($run['output']);
    $xpath = new DOMXPath($document);
    expect($run['output'])->toStartWith('<!DOCTYPE html>')
        ->and($xpath->query('/html[@lang="en"]/head/title')->item(0)?->textContent)->toBe('Kadupul Real-time Graphing')
        ->and(substr_count($run['output'], '<title>'))->toBe(1)->and($xpath->query('/html/head/meta[@name="native-header"]')->length)->toBe(1)
        ->and(array_map(static fn(DOMElement $select): string => $select->getAttribute('aria-label'), iterator_to_array($xpath->query('//select'))))
        ->toBe(array('Timespan', 'Interval', 'Size'));
});
