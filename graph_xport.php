<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphDisplay;
use Kadupul\Platform\Infrastructure\Legacy\NativePageForwarder;

/* since we'll have additional headers, tell php when to flush them */
ob_start();

$guest_account = true;

include('./include/auth.php');
include_once('./lib/rrd.php');

/* ================= input validation ================= */
get_filter_request_var('graph_start');
get_filter_request_var('graph_end');
get_filter_request_var('graph_height');
get_filter_request_var('graph_width');
get_filter_request_var('local_graph_id');
get_filter_request_var('rra_id');
get_filter_request_var('stdout');
/* ==================================================== */

ob_end_clean();

cacti_session_close();
NativePageForwarder::forward(NativeGraphDisplay::request(GraphDisplayPage::Export));

/**
 * Neutralize CSV/DDE formula injection and apply RFC 4180 quoting for a single
 * spreadsheet cell. A leading =, +, -, @, tab or carriage return can be
 * interpreted as a formula by spreadsheet applications, so such values are
 * prefixed with a single quote; embedded double-quotes are doubled.
 */
function graph_xport_csv_cell($value)
{
    $value = (string) $value;

    if ($value !== '' && in_array($value[0], array('=', '+', '-', '@', "\t", "\r"), true)) {
        $value = "'" . $value;
    }

    return str_replace('"', '""', $value);
}


/** @return array{mixed, array<array-key, mixed>, mixed} RRDtool result, percentile/summation metadata and graph settings. */
function graph_export_read(int $actorId): array
{
    $graph_data_array = array();

    /* override: graph start time (unix time) */
    if (!isempty_request_var('graph_start') && is_numeric(get_request_var('graph_start')) && get_request_var('graph_start') < FILTER_VALIDATE_MAX_DATE_AS_INT) {
        $graph_data_array['graph_start'] = get_request_var('graph_start');
    }

    /* override: graph end time (unix time) */
    if (!isempty_request_var('graph_end') && is_numeric(get_request_var('graph_end')) && get_request_var('graph_end') < FILTER_VALIDATE_MAX_DATE_AS_INT) {
        $graph_data_array['graph_end'] = get_request_var('graph_end');
    }

    /* override: graph height (in pixels) */
    if (!isempty_request_var('graph_height') && is_numeric(get_request_var('graph_height')) && get_request_var('graph_height') < 3000) {
        $graph_data_array['graph_height'] = get_request_var('graph_height');
    }

    /* override: graph width (in pixels) */
    if (!isempty_request_var('graph_width') && is_numeric(get_request_var('graph_width')) && get_request_var('graph_width') < 3000) {
        $graph_data_array['graph_width'] = get_request_var('graph_width');
    }

    /* override: skip drawing the legend? */
    if (!isempty_request_var('graph_nolegend')) {
        $graph_data_array['graph_nolegend'] = get_request_var('graph_nolegend');
    }

    /* print RRDtool graph source? */
    if (!isempty_request_var('show_source')) {
        $graph_data_array['print_source'] = get_request_var('show_source');
    }

    $graph_info = db_fetch_row_prepared(
        'SELECT *
        FROM graph_templates_graph
        WHERE local_graph_id = ?',
        array(get_request_var('local_graph_id'))
    );

    /* for bandwidth, NThPercentile */
    $xport_meta = array();

    /* tell function we are csv */
    $graph_data_array['export_csv'] = true;

    /* Get graph export */
    $xport_array = rrdtool_function_xport(get_request_var('local_graph_id'), get_request_var('rra_id'), $graph_data_array, $xport_meta, $actorId);

    return [$xport_array, $xport_meta, $graph_info];
}

function graph_export_filename($xport_array): string
{
    /* Make graph title the suggested file name */
    if (is_array($xport_array) && isset($xport_array['meta']) && is_array($xport_array['meta'])) {
        /* Strip characters that could break out of the quoted filename in the
         * Content-Disposition header (CR/LF header injection, quote escaping). */
        $safe_title = str_replace(array("\r", "\n", '"', '\\'), '', (string) $xport_array['meta']['title_cache']);
        $filename   = $safe_title . '.csv';
    } else {
        $filename = 'graph_export.csv';
    }

    return $filename;
}

function graph_export_render($xport_array, array $xport_meta, $graph_info, bool $html, \Twig\Environment $twig): void
{
    if (is_array($xport_array) && isset($xport_array['meta']['start'])) {
        if ($html) {
            graph_export_table($twig, $xport_array, $xport_meta, $graph_info);
        } else {
            $output  = '"' . __('Title') . '","' . graph_xport_csv_cell($xport_array['meta']['title_cache']) . '"' . "\n";
            $output .= '"' . __('Vertical Label') . '","' . graph_xport_csv_cell($xport_array['meta']['vertical_label']) . '"' . "\n";

            $output .= '"' . __('Start Date') . '","' . date('Y-m-d H:i:s', $xport_array['meta']['start']) . '"' . "\n";
            $output .= '"' . __('End Date') . '","' . date('Y-m-d H:i:s', ($xport_array['meta']['end'] == $xport_array['meta']['start']) ? $xport_array['meta']['start'] + $xport_array['meta']['step'] * ($xport_array['meta']['rows'] - 1) : $xport_array['meta']['end']) . '"' . "\n";
            $output .= '"' . __('Step') . '","' . $xport_array['meta']['step'] . '"' . "\n";
            $output .= '"' . __('Total Rows') . '","' . $xport_array['meta']['rows'] . '"' . "\n";
            $output .= '"' . __('Graph ID') . '","' . $xport_array['meta']['local_graph_id'] . '"' . "\n";
            $output .= '"' . __('Host ID') . '","' . $xport_array['meta']['host_id'] . '"' . "\n";

            if (isset($xport_meta['NthPercentile'])) {
                foreach ($xport_meta['NthPercentile'] as $item) {
                    $output .= '"' . __('Nth Percentile') . '","' . $item['value'] . '","' . $item['format'] . '"' . "\n";
                }
            }

            if (isset($xport_meta['Summation'])) {
                foreach ($xport_meta['Summation'] as $item) {
                    $output .= '"' . __('Summation') . '","' . $item['value'] . '","' . $item['format'] . '"' . "\n";
                }
            }

            $output .= '""' . "\n";

            $header = '"' . __('Date') . '"';
            for ($i = 1; $i <= $xport_array['meta']['columns']; $i++) {
                $legend = isset($xport_array['meta']['legend']['col' . $i]) ? (string) $xport_array['meta']['legend']['col' . $i] : '';
                /* Normalize embedded CR/LF to spaces so a column name (often from
                 * SNMP-sourced ifAlias/ifDescr) cannot break the CSV shape, then
                 * neutralize formula injection and apply RFC 4180 quoting through
                 * the shared graph_xport_csv_cell() helper. */
                $legend  = str_replace(array("\r", "\n"), ' ', $legend);
                $header .= ',"' . graph_xport_csv_cell($legend) . '"';
            }
            $output .= $header . "\n";
            if (isset($xport_array['data']) && is_array($xport_array['data'])) {
                $j = 0;

                foreach ($xport_array['data'] as $row) {
                    $data = '"' . date('Y-m-d H:i:s', (isset($row['timestamp']) ? $row['timestamp'] : $xport_array['meta']['start'] + $j * $xport_array['meta']['step'])) . '"';

                    for ($i = 1; $i <= $xport_array['meta']['columns']; $i++) {
                        $data .= ',"' . $row['col' . $i] . '"';
                    }

                    $output .= $data . "\n";
                    $j++;
                }

                // Full UTF-8 Output
                print "\xEF\xBB\xBF";
                print $output;
            }
        }
    }

    /* log the memory usage */
    cacti_log("The Peak Graph XPORT Memory Usage was '" . memory_get_peak_usage() . "'", false, 'WEBUI', POLLER_VERBOSITY_MEDIUM);
}

function graph_export_table(\Twig\Environment $twig, array $result, array $metadata, $graph): void
{
    $meta = $result['meta'];
    $end = $meta['end'] == $meta['start'] ? $meta['start'] + $meta['step'] * ($meta['rows'] - 1) : $meta['end'];
    $summary = [
        [__('Title'), $meta['title_cache']],
        [__('Vertical Label'), $meta['vertical_label']],
        [__('Start Date'), date('Y-m-d H:i:s', $meta['start'])],
        [__('End Date'), date('Y-m-d H:i:s', $end)],
        [__('Step'), $meta['step']],
        [__('Total Rows'), $meta['rows']],
        [__('Graph ID'), $meta['local_graph_id']],
        [__('Host ID'), $meta['host_id']],
    ];
    $statistics = [];
    foreach (['NthPercentile' => __('Nth Percentile'), 'Summation' => __('Summation')] as $key => $label) {
        foreach ($metadata[$key] ?? [] as $item) {
            $statistics[] = [$label . ' [ ' . $item['format'] . ' ]', $item['value']];
        }
    }
    $legends = [];
    for ($i = 1; $i <= $meta['columns']; $i++) {
        $legends[] = $meta['legend']['col' . $i] ?? '';
    }
    $twig->display('graphing/display/export.html.twig', [
        'heading' => __('Summary Details'),
        'download' => __('Download'),
        'id' => $meta['local_graph_id'],
        'summary' => $summary,
        'statistics' => $statistics,
        'date' => __('Date'),
        'legends' => $legends,
        'rows' => graph_export_rows($result['data'] ?? [], $meta, $graph),
        'nonce' => CactiSecureHeaders::getNonce(),
    ]);
}

// Stream formatted cells so a long export does not need a second data matrix.
function graph_export_rows(array $data, array $meta, $graph): \Generator
{
    $j = 0;
    foreach ($data as $row) {
        $cells = [];
        for ($i = 1; $i <= $meta['columns']; $i++) {
            $row_data = floatval($row['col' . $i]);

            if ($row_data > 1) {
                $row_data = trim(number_format_i18n(round($row_data, 3), 2, $graph['base_value']));
            } elseif ($row_data == 0) {
                $row_data = '-';

                if (!is_numeric($row['col' . $i])) {
                    $row_data .= '(unexpected: ' . $row['col' . $i] . ')';
                }
            } else {
                // floatval() always yields a number, so every remaining value is formatted.
                $row_data = trim(number_format_i18n(round($row_data, 5), 4));
            }
            $cells[] = $row_data;
        }
        yield ['date' => date('Y-m-d H:i:s', $row['timestamp'] ?? $meta['start'] + $j * $meta['step']), 'cells' => $cells];
        $j++;
    }
}
