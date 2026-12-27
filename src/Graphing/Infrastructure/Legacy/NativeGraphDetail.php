<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\Clock;
use Kadupul\Graphing\Domain\GraphZoom;
use Twig\Environment;

/**
 * Reads graph data through the database connection owned by the admitted native page.
 *
 * @phpstan-type Archive array{id: int|string, step: numeric-string|int, steps: numeric-string|int, rows: numeric-string|int, rrd_step?: numeric-string|int|null, timespan?: numeric-string|int|null, name: string}
 * @phpstan-type Model array{zoom: bool, utilities: bool, graph_id: int, requested_rra: mixed, view_type: mixed, rows: list<array{id: int, start: int, end: int, name: string, csv_query: string}>, ...}
 */
final readonly class NativeGraphDetail
{
    public function __construct(private Clock $clock, private Environment $twig) {}

    public function exists(): bool
    {
        $exists = db_fetch_cell_prepared(
            'SELECT local_graph_id
            FROM graph_templates_graph
            WHERE local_graph_id = ?',
            [get_request_var('local_graph_id')]
        );

        return (bool) $exists;
    }

    public function missing(): void
    {
        top_graph_header();
        print $this->twig->load('graphing/display/detail.html.twig')->renderBlock('missing', ['message' => __('GRAPH DOES NOT EXIST')]);
        bottom_footer();
    }

    /** @return list<Archive> */
    public function archives(): array
    {
        if (get_request_var('rra_id') === 'all' || isempty_request_var('rra_id')) {
            $sql_where  = ' AND dspr.id IS NOT NULL';
            $rra_filter = null;
        } else {
            $sql_where  = '';
            $rra_filter = get_request_var('rra_id');
        }

        return get_associated_rras(get_request_var('local_graph_id'), $sql_where, $rra_filter);
    }

    /**
     * @param list<Archive> $rras
     * @return array<array-key, mixed>
     */
    public function zoomArchive(array $rras): array
    {
        $graph_no_data_message = __('This Graph has no stored data to zoom into.');

        /* fetch information for the current RRA */
        return GraphZoom::resolve(
            $rras,
            self::archiveId(),
            static function (int|string $selected_rra_id): mixed {
                return db_fetch_row_prepared('SELECT dspr.id, step, steps, dspr.name, `rows`
                FROM data_source_profiles_rra AS dspr
                INNER JOIN data_source_profiles AS dsp
                ON dsp.id=dspr.data_source_profile_id
                WHERE dspr.id = ?', [$selected_rra_id]);
            },
            static function () use ($graph_no_data_message): never {
                raise_message('graph_no_data', $graph_no_data_message, MESSAGE_LEVEL_ERROR);
                throw new \UnderflowException('Selected graph archive is unavailable.');
            }
        );
    }

    private static function archiveId(): int|string|null
    {
        $id = get_request_var('rra_id');

        return is_string($id) || is_int($id) ? $id : null;
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return array<array-key, mixed> */
    public function row(): array
    {
        $graph = db_fetch_row_prepared(
            'SELECT gtg.local_graph_id, width, height, title_cache, gtg.graph_template_id, h.id AS host_id, h.disabled
            FROM graph_templates_graph AS gtg
            INNER JOIN graph_local AS gl
            ON gtg.local_graph_id = gl.id
            LEFT JOIN host AS h
            ON gl.host_id = h.id
            WHERE gtg.local_graph_id = ?',
            [get_request_var('local_graph_id')]
        );

        if (!is_array($graph) || $graph === []) {
            raise_message('graph_not_found', __('The Graph you requested does not exist.'), MESSAGE_LEVEL_ERROR);
            return [];
        }

        return $graph;
    }

    /**
     * @param list<Archive> $rras
     * @param array<array-key, mixed> $rra
     * @return array{int, int}
     */
    private function zoomWindow(array $rras, array $rra): array
    {
        $maximum = 1;
        foreach ($rras as $associated) {
            $maximum = max($maximum, (int) $associated['steps'] * (int) $associated['rows'] * (int) ($associated['rrd_step'] ?? 0));
        }

        $ds_step = db_fetch_cell_prepared('SELECT
            data_template_data.rrd_step
            FROM (data_template_data, data_template_rrd, graph_templates_item)
            WHERE graph_templates_item.task_item_id = data_template_rrd.id
            AND data_template_rrd.local_data_id = data_template_data.local_data_id
            AND graph_templates_item.local_graph_id = ?
            LIMIT 0,1', [get_request_var('local_graph_id')]);
        $step = self::number($ds_step);

        return GraphZoom::window(
            $this->clock->now()->getTimestamp(),
            ($step === 0 ? 300 : $step) * self::number($rra['steps']),
            self::number($rra['timespan']),
            $maximum,
            isset_request_var('graph_start') ? self::number(get_request_var('graph_start')) : null,
            isset_request_var('graph_end') ? self::number(get_request_var('graph_end')) : null,
        );
    }

    /**
     * @param array<array-key, mixed> $graph
     * @param list<Archive> $archives
     * @param array<array-key, mixed> $archive
     * @return Model
     */
    public function model(array $graph, array $archives, array $archive, string $title, string $baseUrl): array
    {
        $zoom = $archive !== [];
        $graphId = self::number($graph['local_graph_id']);
        $requestedRra = self::archiveId();
        $viewType = get_request_var('view_type');
        $utilities = is_realm_allowed(27);
        $rows = [];
        $end = $this->clock->now()->getTimestamp() - 30;
        foreach ($zoom ? [$archive] : $archives as $rra) {
            if ($zoom) {
                [$start, $end] = $this->zoomWindow($archives, $rra);
            } else {
                $span = self::number($rra['timespan'] ?? 0);
                $start = $end - ($span !== 0 ? $span : self::number($rra['step']) * self::number($rra['rows']) * self::number($rra['steps']));
            }
            $id = self::number($rra['id']);
            $rows[] = [
                'id' => $id, 'name' => is_string($rra['name']) ? $rra['name'] : '', 'start' => $start, 'end' => $end,
                'csv_query' => http_build_query(['local_graph_id' => $graphId, 'rra_id' => $id,
                    'view_type' => $viewType, 'graph_start' => $start, 'graph_end' => $end]),
            ];
        }
        return [
            'zoom' => $zoom, 'graph' => $graph, 'graph_id' => $graphId, 'title' => $title, 'rows' => $rows,
            'base' => $baseUrl, 'utilities' => $utilities, 'edit' => $utilities && is_realm_allowed(10) && $graph['graph_template_id'] > 0,
            'realtime' => !$zoom && $utilities && read_config_option('realtime_enabled') === 'on' && is_realm_allowed(25),
            'font_size' => read_user_setting('custom_fonts') === 'on' ? read_user_setting('title_size') : read_config_option('title_size'),
            'show_title' => $zoom && read_user_setting('show_graph_title') === 'on', 'thumbnails' => get_request_var('thumbnails'),
            'requested_rra' => $requestedRra, 'numeric_rra' => (int) $requestedRra, 'view_type' => $viewType,
            'refresh_ms' => self::number(read_user_setting('page_refresh')) * 1000, 'timezone_offset' => $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->getOffset(), 'nonce' => \CactiSecureHeaders::getNonce(),
            'labels' => ['heading' => $zoom ? __('Graph Utility View') : __('Viewing Graph'), 'utility' => __('Utility View'),
                'utils' => __('Graph Details, Zooming and Debugging Utilities'), 'csv' => __('CSV Export'), 'edit' => __('Edit Graph Template'),
                'realtime' => __('Click to view just this Graph in Real-time'), 'properties' => __('Graph Source/Properties'), 'data' => __('Graph Data')],
        ];
    }

    /** @return array{heading: string, command_label: string, result_label: string, command: string, result: string} */
    public function properties(int $actorId, bool $primaryCollector): array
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
                $output = @rrdtool_function_graph(get_request_var('local_graph_id'), get_request_var('rra_id'), $options, '', $metadata, $actorId);
                if (is_string($output)) {
                    print $output;
                }

                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        // RRDtool's print_source mode emits its own escaped <pre> command. Stderr is plain text.
        return ['heading' => __('RRDtool Graph Syntax'), 'command_label' => __('RRDtool Command:'), 'result_label' => __('RRDtool Says:'),
            'command' => $run($options + ['print_source' => 1]), 'result' => $primaryCollector ? $run($options) : __('Not Checked')];
    }

    /** Render native graph hooks in their existing PHP boundary; Twig receives only graph data.
     * @param Model $model
     */
    public function render(array $model): void
    {
        $template = $this->twig->load('graphing/display/detail.html.twig');
        print $template->renderBlock('open', $model);
        if (!$model['zoom']) {
            api_plugin_hook_function('page_buttons', ['lgid' => get_request_var('local_graph_id'), 'leafid' => '', 'mode' => 'mrtg', 'rraid' => $model['requested_rra']]);
        }
        print $template->renderBlock('heading', $model);
        foreach ($model['rows'] as $row) {
            $context = $model + ['row' => $row];
            print $template->renderBlock('row_open', $context);
            if ($model['utilities']) {
                if (!$model['zoom']) {
                    print aggregate_build_children_url($model['graph_id'], $row['start'], $row['end'], $row['id']);
                }
                api_plugin_hook('graph_buttons', ['hook' => $model['zoom'] ? 'zoom' : 'view', 'local_graph_id' => get_request_var('local_graph_id'),
                    'rra' => $model['zoom'] ? $model['requested_rra'] : $row['id'], 'view_type' => $model['view_type']]);
            }
            print $template->renderBlock('row_close', $context);
        }
        if (!$model['zoom'] && $model['rows'] !== []) {
            api_plugin_hook_function('tree_view_page_end');
        }
        print $template->renderBlock('close', $model);
    }

    /** @param array{heading: string, command_label: string, result_label: string, command: string, result: string} $model */
    public function renderProperties(array $model): void
    {
        $template = $this->twig->load('graphing/display/properties.html.twig');
        print $template->renderBlock('open', $model);
        // print_source is RRDtool's native escaped command presentation, not template input.
        print $model['command'];
        print $template->renderBlock('close', $model);
    }
}
