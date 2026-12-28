<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphMediaController;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;

/** Adapts an authenticated native page without booting a kernel for each image. */
#[Exclude]
final readonly class NativeGraphMedia
{
    /** @param \Closure(): string $pollerNotRun */
    public function __construct(private \Closure $pollerNotRun, private GraphMediaController $controller = new GraphMediaController()) {}

    public function serve(bool $json, bool $primaryCollector, string $urlPath): void
    {
        $graph = $this->admit($json, $primaryCollector, $urlPath);
        $response = ($this->controller)(Request::createFromGlobals(), $graph);
        ob_end_clean();
        if ($json && !headers_sent()) {
            header_remove('Content-Length');
        }
        $response->sendHeaders();
        // HttpFoundation adds "private" by default; keep the established wire value.
        header('Cache-Control: max-age=15');
        $response->sendContent();
    }

    private function admit(bool $json, bool $primaryCollector, string $urlPath): GraphMediaRequest
    {
        // Plugins see JSON requests before filtering and image requests after it.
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

        $graphId = self::identifier(get_request_var('local_graph_id'));
        $actor = $_SESSION['sess_user_id'] ?? null;
        $user = is_numeric($actor) ? (int) $actor : null;
        $format = $this->imageFormat($graphId);
        cacti_session_close();

        $local = $primaryCollector || (bool) read_config_option('storage_location');
        $options = $this->options($format, $json, $local, $user);
        $archive = null;
        if (isset_request_var('rra_id')) {
            $archive = get_nfilter_request_var('rra_id') === 'all' ? 'all' : self::identifier(get_filter_request_var('rra_id'));
        }

        return new GraphMediaRequest(
            $json,
            $graphId,
            $archive,
            $format,
            $local,
            static function () use ($graphId, $archive, $options, $user): mixed {
                $meta = [];

                return rrdtool_function_graph($graphId, $archive, $options, '', $meta, $user);
            },
            static fn(): bool => $user !== null && is_graph_allowed($graphId, $user),
            fn(): mixed => $this->remote($urlPath, $graphId, $archive, $options),
            fn(): array => $this->errorImage($json, $graphId, $archive, $options, $user),
        );
    }

    private static function identifier(mixed $id): int|string|null
    {
        return is_int($id) || is_string($id) ? $id : null;
    }

    private function imageFormat(int|string|null $graphId): string
    {
        if (isset_request_var('image_format')) {
            $value = get_nfilter_request_var('image_format');

            return is_string($value) && strcasecmp($value, 'svg') === 0 ? 'svg+xml' : 'png';
        }
        $formatId = db_fetch_cell_prepared('SELECT image_format_id FROM graph_templates_graph WHERE local_graph_id = ?', [$graphId]);

        return is_numeric($formatId) && (int) $formatId === 3 ? 'svg+xml' : 'png';
    }

    /** @return array<string, scalar> */
    private function options(string $format, bool $json, bool $local, ?int $user): array
    {
        $options = ['image_format' => $format];
        foreach (['graph_start' => FILTER_VALIDATE_MAX_DATE_AS_INT, 'graph_end' => FILTER_VALIDATE_MAX_DATE_AS_INT, 'graph_height' => 3000, 'graph_width' => 3000] as $key => $limit) {
            $value = get_request_var($key);
            if (!isempty_request_var($key) && is_numeric($value) && $value < $limit) {
                $options[$key] = $value;
            }
        }
        foreach (['graph_nolegend' => 'graph_nolegend', 'show_source' => 'print_source'] as $name => $option) {
            $value = get_request_var($name);
            if (!isempty_request_var($name) && is_scalar($value)) {
                $options[$option] = $value;
            }
        }
        if (isset_request_var('disable_cache')) {
            $options['disable_cache'] = true;
        }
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

        return $options;
    }

    /** @param array<string, scalar> $options */
    private function remote(string $urlPath, int|string|null $graphId, int|string|null $archive, array $options): mixed
    {
        $url = $urlPath . 'remote_agent.php?action=graph_json';
        $url .= '&local_graph_id=' . rawurlencode((string) $graphId);
        $url .= '&rra_id=' . rawurlencode((string) $archive);
        foreach ($options as $variable => $value) {
            $url .= '&' . rawurlencode($variable) . '=' . rawurlencode((string) $value);
        }

        return call_remote_data_collector(1, $url);
    }

    /**
     * @param array<string, scalar> $options
     * @return array{image: string, image_width?: float, image_height?: float}
     */
    private function errorImage(bool $json, int|string|null $id, int|string|null $archive, array $options, ?int $user): array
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
        if (in_array(read_config_option('stats_poller'), ['', null, false], true)) {
            $error = ($this->pollerNotRun)();
        }
        $image = isset($options['graph_width'], $options['graph_height'])
            ? rrdtool_create_error_image($error, $options['graph_width'], $options['graph_height'])
            : rrdtool_create_error_image($error);
        $result = ['image' => $image === false ? (string) file_get_contents(dirname(__DIR__, 4) . '/images/kadupul-error.png') : $image];
        if ($json) {
            if (isset($options['graph_width'])) {
                $noLegend = isset($options['graph_nolegend']);
                $result['image_width'] = round((float) $options['graph_width'] * ($noLegend ? 1.24 : 1.15));
                $result['image_height'] = round((float) ($options['graph_height'] ?? 0) * ($noLegend ? 1.45 : 1.8));
            } else {
                $width = db_fetch_cell_prepared('SELECT width FROM graph_templates_graph WHERE local_graph_id = ?', [$id]);
                $result['image_width'] = is_numeric($width) ? round((float) $width) : 0.0;
                $height = db_fetch_cell_prepared('SELECT height FROM graph_templates_graph WHERE local_graph_id = ?', [$id]);
                $result['image_height'] = is_numeric($height) ? round((float) $height) : 0.0;
            }
        }

        return $result;
    }
}
