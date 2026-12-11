<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Graphing\Infrastructure\Legacy\GraphMediaRequest;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphMediaController;
use Symfony\Component\HttpFoundation\Request;

function graph_media_serve(bool $json, array $config): void
{
    if ($json) {
        api_plugin_hook_function('graph_image');
        set_request_var('json', true);
    }
    foreach (['graph_start', 'graph_end', 'graph_height', 'graph_width', 'local_graph_id'] as $key) {
        get_filter_request_var($key);
    }
    if (isset_request_var('graph_nolegend')) {
        set_request_var('graph_nolegend', 'true');
    }
    get_filter_request_var('graph_theme', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);
    if (!$json) {
        api_plugin_hook_function('graph_image');
    }

    $graphId = get_request_var('local_graph_id');
    $user = isset($_SESSION['sess_user_id']) ? (int) $_SESSION['sess_user_id'] : null;
    if (isset_request_var('image_format')) {
        $value = get_nfilter_request_var('image_format');
        $format = is_string($value) && strcasecmp($value, 'svg') === 0 ? 'svg+xml' : 'png';
    } else {
        $formatId = db_fetch_cell_prepared('SELECT image_format_id FROM graph_templates_graph WHERE local_graph_id = ?', [$graphId]);
        $format = (int) $formatId === 3 ? 'svg+xml' : 'png';
    }
    cacti_session_close();

    $options = ['image_format' => $format];
    foreach (['graph_start' => FILTER_VALIDATE_MAX_DATE_AS_INT, 'graph_end' => FILTER_VALIDATE_MAX_DATE_AS_INT, 'graph_height' => 3000, 'graph_width' => 3000] as $key => $limit) {
        if (!isempty_request_var($key) && get_request_var($key) < $limit) {
            $options[$key] = get_request_var($key);
        }
    }
    if (!isempty_request_var('graph_nolegend')) {
        $options['graph_nolegend'] = get_request_var('graph_nolegend');
    }
    if (!isempty_request_var('show_source')) {
        $options['print_source'] = get_request_var('show_source');
    }
    if (isset_request_var('disable_cache')) {
        $options['disable_cache'] = true;
    }
    $local = $config['poller_id'] == 1 || read_config_option('storage_location');
    if (isset_request_var('graph_theme')) {
        $options['graph_theme'] = cacti_validate_theme(get_request_var('graph_theme'));
    } elseif ($json && !$local) {
        $options['graph_theme'] = cacti_validate_theme(get_selected_theme());
    }
    if ($json) {
        $options['graphv'] = true;
    }
    if ($user !== null && (!$json || !$local)) {
        $options['effective_user'] = $user;
    }
    $archive = isset_request_var('rra_id') ? (get_nfilter_request_var('rra_id') === 'all' ? 'all' : get_filter_request_var('rra_id')) : null;
    $graph = new GraphMediaRequest(
        $json,
        $graphId,
        $archive,
        $format,
        $local,
        static function () use ($graphId, $archive, $options, $user) {
            $meta = [];
            return rrdtool_function_graph($graphId, $archive, $options, '', $meta, $user);
        },
        static fn(): bool => $user !== null && is_graph_allowed($graphId, $user),
        static function () use ($config, $graphId, $archive, $options) {
            $url = $config['url_path'] . 'remote_agent.php?action=graph_json';
            $url .= '&local_graph_id=' . rawurlencode((string) $graphId);
            $url .= '&rra_id=' . rawurlencode((string) $archive);
            foreach ($options as $variable => $value) {
                $url .= '&' . rawurlencode((string) $variable) . '=' . rawurlencode((string) $value);
            }
            return call_remote_data_collector(1, $url);
        },
        static fn(): array => graph_media_error_image($json, $graphId, $archive, $options, $user)
    );

    // Image grids request this endpoint once per graph. Admission already ran in the physical page.
    $request = Request::createFromGlobals();
    $response = (new GraphMediaController())($request, $graph);
    ob_end_clean();
    if ($json && !headers_sent()) {
        header_remove('Content-Length');
    }
    $response->sendHeaders();
    // HttpFoundation adds "private" by default; keep the established wire value.
    header('Cache-Control: max-age=15');
    $response->sendContent();
}

function graph_media_error_image(bool $json, $id, $archive, array $options, ?int $user): array
{
    $options['get_error'] = true;
    $meta = [];
    ob_start();
    try {
        rrdtool_function_graph($id, $archive, $options, '', $meta, $user);
        $error = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
    if (read_config_option('stats_poller') == '') {
        $error = __('The Kadupul Poller has not run yet.');
    }
    $image = isset($options['graph_width'], $options['graph_height'])
        ? rrdtool_create_error_image($error, $options['graph_width'], $options['graph_height'])
        : rrdtool_create_error_image($error);
    $result = ['image' => $image === false ? file_get_contents(dirname(__DIR__) . '/images/kadupul-error.png') : $image];
    if ($json) {
        if (isset($options['graph_width'])) {
            $noLegend = isset($options['graph_nolegend']);
            $result['image_width'] = round($options['graph_width'] * ($noLegend ? 1.24 : 1.15));
            $result['image_height'] = round(($options['graph_height'] ?? 0) * ($noLegend ? 1.45 : 1.8));
        } else {
            $result['image_width'] = round((float) db_fetch_cell_prepared('SELECT width FROM graph_templates_graph WHERE local_graph_id = ?', [$id]));
            $result['image_height'] = round((float) db_fetch_cell_prepared('SELECT height FROM graph_templates_graph WHERE local_graph_id = ?', [$id]));
        }
    }
    return $result;
}
