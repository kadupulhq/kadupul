<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$guest_account = true;

include('./include/auth.php');
include_once('./lib/rrd.php');

/* Polling and explicit display controls update transient session state even on
 * GET. Admit their legacy same-origin requests before initializing the realtime
 * hash, looking up graphs, changing preferences or invoking the collector.
 * Cached-image reads and untouched page navigation retain their GET behavior.
 */
$realtime_action = get_nfilter_request_var('action');
if (in_array($realtime_action, array('init', 'timespan', 'interval', 'countdown'), true)
    || (!in_array($realtime_action, array('init', 'timespan', 'interval', 'countdown', 'view'), true)
        && (isset_request_var('ds_step') || isset_request_var('graph_start')
            || isset_request_var('size') || isset_request_var('graph_nolegend')))) {
    csrf_refuse_cross_site_get();
}

$config['force_storage_location_local'] = true;

/* ================= input validation ================= */
get_filter_request_var('graph_start');
get_filter_request_var('graph_end');
get_filter_request_var('graph_height');
get_filter_request_var('graph_width');
get_filter_request_var('graph_nolegend', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^(true|false)$/')));
get_filter_request_var('local_graph_id');
get_filter_request_var('size');
get_filter_request_var('ds_step');
get_filter_request_var('count');
get_filter_request_var('top');
get_filter_request_var('left');
/* ==================================================== */

$user_id = (int) ($_SESSION['sess_user_id'] ?? 0);

if ($user_id < 1 || !is_realm_allowed(25)) {
    http_response_code(403);
    if (get_request_var('action') === '') {
        print __('Permission Denied');
    }
    exit;
}

/*
 * csrf-magic checks the token only on POST. Polling stays available by GET, but
 * only a POST may change the saved real-time preferences.
 */
function graph_realtime_is_post()
{
    return isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
}

if (!isset($_SESSION['sess_realtime_hash'])) {
    $_SESSION['sess_realtime_hash'] = generate_hash();
}

$hash = $_SESSION['sess_realtime_hash'];
if (!is_string($hash) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $hash)) {
    http_response_code(400);
    exit;
}


set_default_action();

$kernel = require __DIR__ . '/config/bootstrap.php';
$request = \Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder::request(
    \Symfony\Component\HttpFoundation\Request::createFromGlobals(),
    __DIR__,
    '/graphing/viewer/realtime'
);
// The popup's document language follows the native session locale, as the graph browser does.
$request->attributes->set('_locale', defined('CACTI_LOCALE') ? (\Kadupul\Platform\Infrastructure\Symfony\ConsoleTranslations::normalize(CACTI_LOCALE, __DIR__) ?? 'en') : 'en');
$local_graph_id = get_filter_request_var('local_graph_id');
if (!is_int($local_graph_id) || $local_graph_id < 1) {
    $local_graph_id = null;
}
$action = get_request_var('action');
$context = new \Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphRequest(
    $user_id,
    $hash,
    is_string($action) ? $action : '',
    $local_graph_id,
    $config['base_path'] . '/poller_realtime.php',
    static fn(): array => graph_realtime_page($config['base_path'], $config['url_path'], $realtime_window, $realtime_refresh)
);
$request->attributes->set($context::class, $context);
$response = $kernel->handle($request);
// The native web bootstrap owns the session cookie and the CSP nonce used by its header.
http_response_code($response->getStatusCode());
header('Cache-Control: private, no-store');
header('Content-Type: ' . $response->headers->get('Content-Type', 'text/html; charset=UTF-8'));
if (!$request->isMethod('HEAD')) {
    $response->sendContent();
}
$kernel->terminate($request, $response);

function graph_realtime_load_options(string $action): void
{
    if ($action !== 'timespan') {
        load_current_session_value('ds_step', 'sess_realtime_ds_step', read_user_setting('realtime_interval', 10));
        load_current_session_value('size', 'sess_realtime_size', read_user_setting('realtime_size', 100));
        load_current_session_value('graph_nolegend', 'sess_realtime_nolegend', read_user_setting('realtime_nolegend', 'false'));
    }
    load_current_session_value('graph_start', 'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
}

function graph_realtime_save_options(): void
{
    if (graph_realtime_is_post()) {
        set_user_setting('realtime_interval', get_request_var('ds_step'));
        set_user_setting('realtime_gwindow', abs(get_request_var('graph_start')));
        set_user_setting('realtime_size', get_request_var('size'));
        set_user_setting('realtime_nolegend', get_request_var('graph_nolegend'));
    }
}

function graph_realtime_disabled(int $local_graph_id): array
{
    $graph_contents = rrdtool_create_error_image(__('Real-time has been disabled by your administrator.'));

    if ($graph_contents === false) {
        $graph_contents = file_get_contents(__DIR__ . '/images/kadupul-error.png');
    }

    /* realtime.js resets its controls from every reply, so a refusal carries the same keys */
    return array(
        'local_graph_id' => $local_graph_id,
        'top'            => get_request_var('top'),
        'left'           => get_request_var('left'),
        'ds_step'        => html_escape($_SESSION['sess_realtime_ds_step'] ?? read_user_setting('realtime_interval', 10)),
        'graph_start'    => html_escape($_SESSION['sess_realtime_graph_start'] ?? -read_user_setting('realtime_gwindow', 60)),
        'size'           => html_escape($_SESSION['sess_realtime_size'] ?? read_user_setting('realtime_size', 100)),
        'thumbnails'     => html_escape($_SESSION['sess_realtime_nolegend'] ?? 'false'),
        'data'           => base64_encode($graph_contents),
        'image_format'   => 'png'
    );
}

function graph_realtime_poll(string $action, string $hash, int $local_graph_id, string $pollerScript): array
{
    graph_realtime_load_options($action);
    $graph_data_array = array();

    /* ds */
    $graph_data_array['ds_step'] = read_user_setting('realtime_interval', 10);
    if (!isempty_request_var('ds_step')) {
        $graph_data_array['ds_step']      = get_request_var('ds_step');
        $_SESSION['sess_realtime_dsstep'] = get_request_var('ds_step');
    }

    /* override: graph height (in pixels) */
    if (!isempty_request_var('graph_height') && get_request_var('graph_height') < 3000) {
        $graph_data_array['graph_height'] = get_request_var('graph_height');
    } else {
        $graph_data_array['graph_height'] = 125;
    }

    /* override: graph width (in pixels) */
    if (!isempty_request_var('graph_width') && get_request_var('graph_width') < 3000) {
        $graph_data_array['graph_width'] = get_request_var('graph_width');
    } else {
        $graph_data_array['graph_width'] = 425;
    }

    /* override: skip drawing the legend? */
    if (get_request_var('graph_nolegend') == 'true') {
        $graph_data_array['graph_nolegend'] = 'true';
    }

    if (isset_request_var('size') && get_request_var('size') > 0) {
        $_SESSION['sess_realtime_size'] = get_request_var('size');
        $size = get_request_var('size');
    } elseif (isset($_SESSION['sess_realtime_size']) && $_SESSION['sess_realtime_size'] != '') {
        $size = $_SESSION['sess_realtime_size'];
    } else {
        $size = 100;
    }

    if (isset_request_var('local_graph_id')) {
        $graph_data = db_fetch_row_prepared(
            'SELECT width, height
            FROM graph_templates_graph
            WHERE local_graph_id = ?',
            array(get_request_var('local_graph_id'))
        );

        if (cacti_sizeof($graph_data)) {
            $graph_data_array['graph_height'] = $graph_data['height'];
            $graph_data_array['graph_width']  = $graph_data['width'];
        }
    }

    if (isset_request_var('size') && get_request_var('size') < 100) {
        $graph_data_array['graph_height'] = $graph_data_array['graph_height'] * $size / 100;
        $graph_data_array['graph_width']  = $graph_data_array['graph_width']  * $size / 100;
    }

    /* override: graph start */
    if (!isempty_request_var('graph_start')) {
        $graph_data_array['graph_start']  = get_request_var('graph_start');
        if ($graph_data_array['graph_start'] < 0) {
            $graph_data_array['graph_start'] = time() + $graph_data_array['graph_start'];
        }
        $_SESSION['sess_realtime_window'] = abs(get_request_var('graph_start'));
    }

    /* override: graph end */
    if (!isempty_request_var('graph_end')) {
        $graph_data_array['graph_end'] = get_request_var('graph_end');
    } else {
        $graph_data_array['graph_end'] = time();
    }

    /* print RRDtool graph source? */
    if (!isempty_request_var('show_source')) {
        $graph_data_array['print_source'] = get_request_var('show_source');
    }

    /* check ds */
    if ($graph_data_array['ds_step'] < 1) {
        $graph_data_array['ds_step'] = read_user_setting('realtime_interval', 10);
    }

    // Determine the graph type of the output
    if (!isset_request_var('image_format')) {
        $type   = db_fetch_cell_prepared(
            'SELECT image_format_id
            FROM graph_templates_graph
            WHERE local_graph_id = ?',
            array(get_request_var('local_graph_id'))
        );

        switch ($type) {
            case '1':
                $gtype = 'png';
                break;
            case '3':
                $gtype = 'svg+xml';
                break;
            default:
                $gtype = 'png';
                break;
        }
    } else {
        switch (strtolower(get_nfilter_request_var('image_format'))) {
            case 'png':
                $gtype = 'png';
                break;
            case 'svg':
                $gtype = 'svg+xml';
                break;
            default:
                $gtype = 'png';
                break;
        }
    }

    $graph_data_array['image_format'] = $gtype;

    /* call poller */
    $interval = filter_var($graph_data_array['ds_step'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    if ($interval === false) {
        throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException();
    }
    $graph_rrd = \Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage::path((string) read_config_option('realtime_cache_path'), $hash, $local_graph_id);
    if (is_link($graph_rrd)) {
        // RRDtool would write the image through a link already placed there, to whatever file it names.
        throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException();
    }
    $poller_output = array();
    $status = cacti_exec(read_config_option('path_php_binary'), array(
        '-q', $pollerScript, '--graph=' . $local_graph_id,
        '--interval=' . $interval, '--poller_id=' . $hash
    ), $poller_output, null); // Preserve synchronous completion; direct-child timeouts cannot reap nested pollers.
    if ($status !== 0) {
        cacti_log('ERROR: Realtime poller failed with exit status ' . (int) $status, false, 'WEBLOG');
        throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException();
    }

    /* construct the image name  */
    $graph_data_array['export_realtime'] = $graph_rrd;
    $graph_data_array['output_flag']     = RRDTOOL_OUTPUT_GRAPH_DATA;
    $null_param = array();

    ob_start();
    try {
        $output = rrdtool_function_graph($local_graph_id, '', $graph_data_array, '', $null_param, $_SESSION['sess_user_id']);

        $error = '';
        $graph_contents = \Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage::read($graph_rrd);
        if ($graph_contents !== null && preg_match('/^ERROR/', $graph_contents)) {
            $error = $graph_contents;
            $output = '';
        }

        if (empty($output) && empty($error)) {
            $graph_data_array['get_error'] = true;
            $null_param = array();
            rrdtool_function_graph($local_graph_id, '', $graph_data_array, '', $null_param, $_SESSION['sess_user_id']);

            $error = ob_get_contents();

            if (read_config_option('stats_poller') == '') {
                $error = __('The Kadupul Poller has not run yet.');
            }
        }

        if (!empty($error)) {
            $graph_data_array['get_error'] = true;
            if (isset($graph_data_array['graph_width']) && isset($graph_data_array['graph_height'])) {
                $graph_contents = rrdtool_create_error_image($error, $graph_data_array['graph_width'], $graph_data_array['graph_height']);
            } else {
                $graph_contents = rrdtool_create_error_image($error);
            }



            if ($graph_contents === false) {
                $graph_contents = file_get_contents(__DIR__ . '/images/kadupul-error.png');
            }
        }
    } finally {
        ob_end_clean();
    }

    if (isset($graph_contents)) {
        $data = base64_encode($graph_contents);
    } else {
        $data = '';
    }

    graph_realtime_save_options();

    $_SESSION['sess_realtime_ds_step']     = get_request_var('ds_step');
    $_SESSION['sess_realtime_graph_start'] = get_request_var('graph_start');
    $_SESSION['sess_realtime_size']        = get_request_var('size');
    $_SESSION['sess_realtime_nolegend']    = get_request_var('graph_nolegend');

    /* send text information back to browser as well as image information */
    $return_array = array(
        'local_graph_id' => $local_graph_id,
        'top'            => get_request_var('top'),
        'left'           => get_request_var('left'),
        'ds_step'        => html_escape(isset($_SESSION['sess_realtime_ds_step']) ? $_SESSION['sess_realtime_ds_step'] : $graph_data_array['ds_step']),
        'graph_start'    => html_escape(isset($_SESSION['sess_realtime_graph_start']) ? $_SESSION['sess_realtime_graph_start'] : $graph_data_array['graph_start']),
        'size'           => html_escape(isset($_SESSION['sess_realtime_size']) ? $_SESSION['sess_realtime_size'] : read_user_setting('realtime_size', 100)),
        'thumbnails'     => html_escape(isset($_SESSION['sess_realtime_nolegend']) ? $_SESSION['sess_realtime_nolegend'] : 'false'),
        'data'           => (isset($data) ? $data : ''),
        'image_format'   => $graph_data_array['image_format']
    );

    return $return_array;
}

function graph_realtime_cached(string $hash, int $local_graph_id): string
{
    $image = \Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage::read(
        \Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage::path((string) read_config_option('realtime_cache_path'), $hash, $local_graph_id)
    );
    return $image === null ? '' : base64_encode($image);
}

function graph_realtime_page(string $basePath, string $urlPath, array $windows, array $refreshIntervals): array
{
    graph_realtime_load_options('');
    get_filter_request_var('ds_step');
    get_filter_request_var('local_graph_id');
    get_filter_request_var('graph_start');
    get_filter_request_var('size');

    if (!isset($_SESSION['sess_realtime_ds_step'])) {
        load_current_session_value('ds_step', 'sess_realtime_ds_step', read_user_setting('realtime_interval', 10));
    } else {
        set_request_var('ds_step', $_SESSION['sess_realtime_ds_step']);
    }

    if (!isset($_SESSION['sess_realtime_graph_start'])) {
        load_current_session_value('graph_start', 'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
    } else {
        set_request_var('graph_start', $_SESSION['sess_realtime_graph_start']);
    }
    graph_realtime_save_options();

    $title = __('Kadupul Real-time Graphing');
    $error = '';
    if (read_config_option('realtime_enabled') == '') {
        $error = __('Real-time has been disabled by your administrator.');
    } elseif (!is_dir(read_config_option('realtime_cache_path'))) {
        $error = __('The Image Cache Directory does not exist.  Please first create it and set permissions and then attempt to open another Real-time graph.');
    } elseif (!is_writable(read_config_option('realtime_cache_path'))) {
        $error = __('The Image Cache Directory is not writable.  Please set permissions and then attempt to open another Real-time graph.');
    }
    if ($error !== '') {
        return array('error' => $error, 'title' => $title);
    }
    ob_start();
    try {
        // The template prints the document title; the native header adds the rest of <head>.
        html_common_header($title, '', false);
        include $basePath . '/include/global_session.php';
        $head = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $minimum = read_config_option('realtime_interval');
    return array(
        'title' => $title, 'head' => $head, 'nonce' => CactiSecureHeaders::getNonce(), 'root' => $urlPath,
        'graphId' => get_request_var('local_graph_id'), 'windows' => $windows,
        'intervals' => array_filter($refreshIntervals, static fn($interval) => $interval >= $minimum, ARRAY_FILTER_USE_KEY),
        'window' => abs(get_request_var('graph_start')), 'step' => get_request_var('ds_step'),
        'size' => get_request_var('size'), 'thumbnails' => get_request_var('graph_nolegend') == 'true',
        'label' => __('Thumbnails'), 'labels' => array('window' => __('Timespan'), 'interval' => __('Interval'), 'size' => __('Size')),
        'countdown' => __('%d seconds left.', get_request_var('ds_step')), 'secondsLeft' => __(' seconds left.'),
    );
}
