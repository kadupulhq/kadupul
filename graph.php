<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$guest_account = true;
include('./include/auth.php');
include_once('./lib/rrd.php');
include_once('./lib/graph_zoom.php');

/* set default action */
set_default_action('view');

if (!isset_request_var('view_type')) {
    set_request_var('view_type', '');
}

/* ================= input validation ================= */
get_filter_request_var('rra_id', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+|all)$/')));
get_filter_request_var('local_graph_id');
get_filter_request_var('graph_end');
get_filter_request_var('graph_start');
get_filter_request_var('view_type', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-zA-Z0-9]+)$/')));
/* ==================================================== */

api_plugin_hook_function('graph');
include_once('./lib/html_tree.php');
if (!isset_request_var('rra_id')) {
    set_request_var('rra_id', 'all');
}
require_once __DIR__ . '/lib/graph_display.php';

graph_display_forward(\Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage::Detail, $config['url_path'], $config['poller_id'] == 1);

function graph_detail_exists(): bool
{
    $exists = db_fetch_cell_prepared(
        'SELECT local_graph_id
        FROM graph_templates_graph
        WHERE local_graph_id = ?',
        array(get_request_var('local_graph_id'))
    );

    return (bool) $exists;
}

function graph_detail_missing(): void
{
    top_graph_header();
    print '<strong><font class="txtErrorTextBox">' . __('GRAPH DOES NOT EXIST') . '</font></strong>';
    bottom_footer();
}

function graph_detail_archives(): array
{
    if (get_request_var('rra_id') == 'all' || isempty_request_var('rra_id')) {
        $sql_where  = ' AND dspr.id IS NOT NULL';
        $rra_filter = null;
    } else {
        $sql_where  = '';
        $rra_filter = get_request_var('rra_id');
    }

    return get_associated_rras(get_request_var('local_graph_id'), $sql_where, $rra_filter);
}

function graph_detail_zoom_archive(array $rras): array
{
    $graph_no_data_message = __('This Graph has no stored data to zoom into.');

    /* fetch information for the current RRA */
    return graph_zoom_resolve_rra(
        $rras,
        get_request_var('rra_id'),
        static function ($selected_rra_id) {
            return db_fetch_row_prepared('SELECT dspr.id, step, steps, dspr.name, `rows`
            FROM data_source_profiles_rra AS dspr
            INNER JOIN data_source_profiles AS dsp
            ON dsp.id=dspr.data_source_profile_id
            WHERE dspr.id = ?', array($selected_rra_id));
        },
        static function () use ($graph_no_data_message): never {
            raise_message('graph_no_data', $graph_no_data_message, MESSAGE_LEVEL_ERROR);
            throw new \UnderflowException('Selected graph archive is unavailable.');
        }
    );
}

function graph_detail_row(): array
{
    $graph = db_fetch_row_prepared(
        'SELECT gtg.local_graph_id, width, height, title_cache, gtg.graph_template_id, h.id AS host_id, h.disabled
        FROM graph_templates_graph AS gtg
        INNER JOIN graph_local AS gl
        ON gtg.local_graph_id = gl.id
        LEFT JOIN host AS h
        ON gl.host_id = h.id
        WHERE gtg.local_graph_id = ?',
        array(get_request_var('local_graph_id'))
    );

    if (!is_array($graph) || $graph === []) {
        raise_message('graph_not_found', __('The Graph you requested does not exist.'), MESSAGE_LEVEL_ERROR);
        return [];
    }

    return $graph;
}

/** @return array{0: int, 1: int} */
function graph_detail_zoom_window(array $rras, array $rra): array
{
    /* find the maximum time span a graph can show */
    $max_timespan = 1;
    if (cacti_sizeof($rras)) {
        foreach ($rras as $associated_rra) {
            if ($associated_rra['steps'] * $associated_rra['rows'] * $associated_rra['rrd_step'] > $max_timespan) {
                $max_timespan = $associated_rra['steps'] * $associated_rra['rows'] * $associated_rra['rrd_step'];
            }
        }
    }


    /* define the time span, which decides which rra to use */
    $timespan = -($rra['timespan']);

    /* find the step and how often this graph is updated with new data */
    $ds_step = db_fetch_cell_prepared('SELECT
        data_template_data.rrd_step
        FROM (data_template_data, data_template_rrd, graph_templates_item)
        WHERE graph_templates_item.task_item_id = data_template_rrd.id
        AND data_template_rrd.local_data_id = data_template_data.local_data_id
        AND graph_templates_item.local_graph_id = ?
        LIMIT 0,1', array(get_request_var('local_graph_id')));
    $ds_step = empty($ds_step) ? 300 : $ds_step;
    $seconds_between_graph_updates = ($ds_step * $rra['steps']);

    $now = time();

    if (isset_request_var('graph_end') && (get_request_var('graph_end') <= $now - $seconds_between_graph_updates)) {
        $graph_end = get_request_var('graph_end');
    } else {
        $graph_end = $now - $seconds_between_graph_updates;
    }

    if (isset_request_var('graph_start')) {
        if (($graph_end - get_request_var('graph_start')) > $max_timespan) {
            $graph_start = $now - $max_timespan;
        } else {
            $graph_start = get_request_var('graph_start');
        }
    } else {
        $graph_start = $now + $timespan;
    }

    /* required for zoom out function */
    if ($graph_start == $graph_end) {
        $graph_start--;
    }

    return [(int) $graph_start, (int) $graph_end];
}

/** Only markup emitted by the established graph plugin hooks bypasses Twig's HTML escaping. */
function graph_detail_hook(callable $hook): \Twig\Markup
{
    ob_start();
    try {
        $hook();
        return new \Twig\Markup((string) ob_get_contents(), 'UTF-8');
    } finally {
        ob_end_clean();
    }
}

/** @return array<string, mixed> */
function graph_detail_model(array $graph, array $archives, array $archive, string $title, string $baseUrl): array
{
    $zoom = $archive !== [];
    $graphId = (int) $graph['local_graph_id'];
    $requestedRra = get_request_var('rra_id');
    $viewType = get_request_var('view_type');
    $utilities = is_realm_allowed(27);
    $rows = [];
    $pageButtons = $zoom ? '' : graph_detail_hook(static fn() => api_plugin_hook_function('page_buttons', [
        'lgid' => get_request_var('local_graph_id'), 'leafid' => '', 'mode' => 'mrtg', 'rraid' => $requestedRra,
    ]));
    $end = time() - 30;
    foreach ($zoom ? [$archive] : $archives as $rra) {
        if ($zoom) {
            [$start, $end] = graph_detail_zoom_window($archives, $rra);
        } else {
            $start = $end - (($rra['timespan'] ?? 0) ?: $rra['step'] * $rra['rows'] * $rra['steps']);
        }
        $id = (int) $rra['id'];
        $aggregate = $zoom ? '' : aggregate_build_children_url($graphId, $start, $end, $id);
        $rows[] = [
            'id' => $id, 'name' => $rra['name'], 'start' => (int) $start, 'end' => (int) $end,
            'csv_query' => http_build_query(['local_graph_id' => $graphId, 'rra_id' => $id,
                'view_type' => $viewType, 'graph_start' => $start, 'graph_end' => $end]),
            'aggregate_link' => new \Twig\Markup((string) $aggregate, 'UTF-8'),
            'plugin_buttons' => $utilities ? graph_detail_hook(static fn() => api_plugin_hook('graph_buttons', [
                'hook' => $zoom ? 'zoom' : 'view', 'local_graph_id' => get_request_var('local_graph_id'),
                'rra' => $zoom ? $requestedRra : $rra['id'], 'view_type' => $viewType,
            ])) : '',
        ];
    }
    $pageEnd = !$zoom && $archives !== [] ? graph_detail_hook(static fn() => api_plugin_hook_function('tree_view_page_end')) : '';
    return [
        'zoom' => $zoom, 'graph' => $graph, 'graph_id' => $graphId, 'title' => $title, 'rows' => $rows,
        'base' => $baseUrl, 'utilities' => $utilities, 'edit' => $utilities && is_realm_allowed(10) && $graph['graph_template_id'] > 0,
        'realtime' => !$zoom && $utilities && read_config_option('realtime_enabled') === 'on' && is_realm_allowed(25),
        'font_size' => read_user_setting('custom_fonts') === 'on' ? read_user_setting('title_size') : read_config_option('title_size'),
        'show_title' => $zoom && read_user_setting('show_graph_title') === 'on', 'thumbnails' => get_request_var('thumbnails'),
        'requested_rra' => $requestedRra, 'numeric_rra' => (int) $requestedRra, 'view_type' => $viewType,
        'refresh_ms' => (int) read_user_setting('page_refresh') * 1000, 'timezone_offset' => (int) date('Z'), 'nonce' => CactiSecureHeaders::getNonce(),
        'page_buttons' => $pageButtons, 'page_end' => $pageEnd,
        'labels' => ['heading' => $zoom ? __('Graph Utility View') : __('Viewing Graph'), 'utility' => __('Utility View'),
            'utils' => __('Graph Details, Zooming and Debugging Utilities'), 'csv' => __('CSV Export'), 'edit' => __('Edit Graph Template'),
            'realtime' => __('Click to view just this Graph in Real-time'), 'properties' => __('Graph Source/Properties'), 'data' => __('Graph Data')],
    ];
}

/** @return array<string, mixed> */
function graph_detail_properties(int $actorId, bool $primaryCollector): array
{
    $options = ['output_flag' => RRDTOOL_OUTPUT_STDERR];
    foreach (['graph_start', 'graph_end'] as $key) {
        if (!isempty_request_var($key)) {
            $options[$key] = get_request_var($key);
        }
    }
    $run = static function (array $options) use ($actorId): string {
        $metadata = [];
        ob_start();
        try {
            print @rrdtool_function_graph(get_request_var('local_graph_id'), get_request_var('rra_id'), $options, '', $metadata, $actorId);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    };
    // RRDtool's print_source mode emits its own escaped <pre> command. Stderr is plain text.
    return ['heading' => __('RRDtool Graph Syntax'), 'command_label' => __('RRDtool Command:'), 'result_label' => __('RRDtool Says:'),
        'command' => new \Twig\Markup($run($options + ['print_source' => 1]), 'UTF-8'), 'result' => $primaryCollector ? $run($options) : __('Not Checked')];
}
