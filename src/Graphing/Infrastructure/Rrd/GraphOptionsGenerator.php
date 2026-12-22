<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Rrd;

/** Build legacy RRDtool graph options without changing their wire representation. */
final class GraphOptionsGenerator
{
    /** Matches $image_types in include/global_arrays.php. */
    private const array IMAGE_TYPES = [
        1 => 'PNG',
        3 => 'SVG',
    ];

    /** Generate the options portion of a graph command.
     *
     * @param int|string $graph_start Start bound passed to RRDtool.
     * @param int|string $graph_end End bound passed to RRDtool.
     * @param array<string, mixed> $graph Graph variables, updated during processing.
     * @param array<string, mixed> $graph_data_array Graph options and metadata.
     * @param \DateTimeImmutable|null $now Shared time snapshot.
     *
     * @return string RRDtool graph options.
     */
    public function build($graph_start, $graph_end, &$graph, &$graph_data_array, ?\DateTimeImmutable $now = null): string
    {
        /* define some variables */
        $scale               = '';
        $rigid               = '';
        $unit_value          = '';
        $version             = get_rrdtool_version();
        $unit_exponent_value = '';

        if (self::isChecked($graph['auto_scale'] ?? null)) {
            switch ($graph['auto_scale_opts']) {
                case '1': /* autoscale ignores lower, upper limit */
                    $scale = '--alt-autoscale' . RRD_NL;
                    break;
                case '2': /* autoscale-max, accepts a given lower limit */
                    $scale = '--alt-autoscale-max' . RRD_NL;
                    if (is_numeric($graph['lower_limit'])) {
                        $scale .= '--lower-limit=' . rrdtool_pipe_quote($graph['lower_limit']) . RRD_NL;
                    }
                    break;
                case '3': /* autoscale-min, accepts a given upper limit */
                    $scale = '--alt-autoscale-min' . RRD_NL;
                    if (is_numeric($graph['upper_limit'])) {
                        $scale .= '--upper-limit=' . rrdtool_pipe_quote($graph['upper_limit']) . RRD_NL;
                    }
                    break;
                case '4': /* auto_scale with limits */
                    $scale = '--alt-autoscale' . RRD_NL;
                    if (is_numeric($graph['upper_limit'])) {
                        $scale .= '--upper-limit=' . rrdtool_pipe_quote($graph['upper_limit']) . RRD_NL;
                    }
                    if (is_numeric($graph['lower_limit'])) {
                        $scale .= '--lower-limit=' . rrdtool_pipe_quote($graph['lower_limit']) . RRD_NL;
                    }
                    break;
            }
        } else {
            if (self::str($graph['upper_limit'] ?? '') !== '') {
                $scale =  '--upper-limit=' . rrdtool_pipe_quote_substituted($graph['upper_limit'], $graph) . RRD_NL;
            }
            if (self::str($graph['lower_limit'] ?? '') !== '') {
                $scale .= '--lower-limit=' . rrdtool_pipe_quote_substituted($graph['lower_limit'], $graph) . RRD_NL;
            }
        }

        if (self::isChecked($graph['auto_scale_log'] ?? null)) {
            $scale .= '--logarithmic' . RRD_NL;
        }

        /* --units=si only defined for logarithmic y-axis scaling, even if it doesn't hurt on linear graphs */
        if (self::isChecked($graph['scale_log_units'] ?? null) && self::isChecked($graph['auto_scale_log'] ?? null)) {
            $scale .= '--units=si' . RRD_NL;
        }

        if (self::isChecked($graph['auto_scale_rigid'] ?? null)) {
            $rigid = '--rigid' . RRD_NL;
        }

        if (self::str($graph['unit_value'] ?? '') !== '') {
            $unit_value = '--y-grid=' . rrdtool_pipe_quote_substituted($graph['unit_value'], $graph) . RRD_NL;
        }

        if (preg_match('/^-?[0-9]+$/D', self::str($graph['unit_exponent_value'] ?? '')) === 1) {
            $unit_exponent_value = '--units-exponent=' . rrdtool_pipe_quote($graph['unit_exponent_value']) . RRD_NL;
        }

        /*
         * optionally you can specify and array that overrides some of the db's values, lets set
         * that all up here
         */

        /* override: graph height (in pixels) */
        if (isset($graph_data_array['graph_height'])) {
            $graph_height = $graph_data_array['graph_height'];
        } else {
            $graph_height = $graph['height'];
        }

        /* override: graph width (in pixels) */
        if (isset($graph_data_array['graph_width'])) {
            $graph_width = $graph_data_array['graph_width'];
        } else {
            $graph_width = $graph['width'];
        }

        /* override: skip drawing the legend? */
        if (isset($graph_data_array['graph_nolegend'])) {
            $graph_legend = '--no-legend' . RRD_NL;
        } else {
            $graph_legend = '';
        }

        /* export options */
        if (isset($graph_data_array['export'])) {
            $graph_opts = self::str($graph_data_array['export_filename'] ?? '') . RRD_NL;
        } else {
            if (self::isEmptyValue($graph_data_array['output_filename'] ?? null)) {
                $graph_opts = '-' . RRD_NL;
            } else {
                $graph_opts = self::str($graph_data_array['output_filename']) . RRD_NL;
            }
        }

        if (isset($graph_data_array['image_format']) && self::str($graph_data_array['image_format']) === 'png') {
            $graph['image_format_id'] = 1;
        }

        /* basic graph options */
        $imageFormatId = is_numeric($graph['image_format_id'] ?? null) ? (int) $graph['image_format_id'] : 0;
        $imageFormat = self::IMAGE_TYPES[$imageFormatId] ?? '';
        $graph_opts .=
            '--imgformat=' . $imageFormat . RRD_NL .
            '--start=' . rrdtool_pipe_quote($graph_start) . RRD_NL .
            '--end=' . rrdtool_pipe_quote($graph_end) . RRD_NL;

        $graph_opts .= '--pango-markup ' . RRD_NL;

        if (self::isChecked(read_config_option('rrdtool_watermark'))) {
            $graph_opts .= '--disable-rrdtool-tag ' . RRD_NL;
        }

        $quoted_text = array();
        foreach ($graph as $key => $value) {
            switch ($key) {
                case 'title_cache':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--title=' . rrd_substituted_text_placeholder($quoted_text, '--title', $value, $graph) . RRD_NL;
                    }
                    break;
                case 'alt_y_grid':
                    if (self::isChecked($value)) {
                        $graph_opts .= '--alt-y-grid' . RRD_NL;
                    }
                    break;
                case 'height':
                    $overrideHeight = isset($graph_data_array['graph_height']) ? self::str($graph_data_array['graph_height']) : '';
                    if ($overrideHeight !== '' && preg_match('/^[0-9]+$/', $overrideHeight) === 1) {
                        $graph_opts .= '--height=' . $overrideHeight . RRD_NL;
                    } else {
                        $graph_opts .= '--height=' . self::str($value) . RRD_NL;
                    }
                    break;
                case 'width':
                    $overrideWidth = isset($graph_data_array['graph_width']) ? self::str($graph_data_array['graph_width']) : '';
                    if ($overrideWidth !== '' && preg_match('/^[0-9]+$/', $overrideWidth) === 1) {
                        $graph_opts .= '--width=' . $overrideWidth . RRD_NL;
                    } else {
                        $graph_opts .= '--width=' . self::str($value) . RRD_NL;
                    }
                    break;
                case 'graph_nolegend':
                    if (isset($graph_data_array['graph_nolegend'])) {
                        $graph_opts .= '--no-legend' . RRD_NL;
                    } else {
                        $graph_opts .= '';
                    }
                    break;
                case 'base_value':
                    $baseValue = self::str($value);
                    if ($baseValue === '1000' || $baseValue === '1024') {
                        $graph_opts .= '--base=' . $baseValue . RRD_NL;
                    }
                    break;
                case 'vertical_label':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--vertical-label=' . rrd_substituted_text_placeholder($quoted_text, '--vertical-label', $value, $graph) . RRD_NL;
                    }
                    break;
                case 'slope_mode':
                    if (self::isChecked($value)) {
                        $graph_opts .= '--slope-mode' . RRD_NL;
                    }
                    break;
                case 'right_axis':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--right-axis ' . rrdtool_pipe_quote_substituted($value, $graph) . RRD_NL;
                    }
                    break;
                case 'right_axis_label':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--right-axis-label ' . rrdtool_pipe_quote_substituted($value, $graph) . RRD_NL;
                    }
                    break;
                case 'right_axis_format':
                    if (!self::isEmptyValue($value)) {
                        $format = self::str(db_fetch_cell_prepared('SELECT gprint_text from graph_templates_gprint WHERE id = ?', array($value)));
                        $graph_opts .= '--right-axis-format ' . rrdtool_pipe_quote_substituted(trim(str_replace('%s', '', $format)), $graph) . RRD_NL;
                    }
                    break;
                case 'no_gridfit':
                    if (self::isChecked($value)) {
                        $graph_opts .= '--no-gridfit' . RRD_NL;
                    }
                    break;
                case 'unit_length':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--units-length ' . rrdtool_pipe_quote_substituted($value, $graph) . RRD_NL;
                    }
                    break;
                case 'tab_width':
                    if (!self::isEmptyValue($value)) {
                        $graph_opts .= '--tabwidth ' . rrdtool_pipe_quote_substituted($value, $graph) . RRD_NL;
                    }
                    break;
                case 'dynamic_labels':
                    if (self::isChecked($value)) {
                        $graph_opts .= '--dynamic-labels' . RRD_NL;
                    }
                    break;
                case 'force_rules_legend':
                    if (self::isChecked($value)) {
                        $graph_opts .= '--force-rules-legend' . RRD_NL;
                    }
                    break;
                case 'legend_position':
                case 'legend_direction':
                case 'left_axis_formatter':
                case 'right_axis_formatter':
                    // Each option's RRDtool flag is its column name with dashes.
                    if (cacti_version_compare($version, '1.4', '>=')) {
                        if (!self::isEmptyValue($value)) {
                            $graph_opts .= '--' . str_replace('_', '-', $key) . ' ' . rrdtool_pipe_quote_substituted($value, $graph) . RRD_NL;
                        }
                    }
                    break;
            }
        }

        $graph_opts .= "$rigid" . trim("$scale$unit_value$unit_exponent_value$graph_legend", "\n\r " . RRD_NL) . RRD_NL;

        $graphOptsData = $graph_data_array;

        /* add a date to the graph legend */
        $graph_opts .= rrdtool_function_format_graph_date($graphOptsData, $now);

        /* process theme and font styling options */
        $graph_opts .= rrdtool_function_theme_font_options($graphOptsData);

        if (is_array($graphOptsData)) {
            /** @var array<string, mixed> $graphOptsData */
            $graph_data_array = $graphOptsData;
        }

        if (is_array($quoted_text)) {
            $graph_opts = strtr($graph_opts, $quoted_text);
        }

        /* if the user desires a watermark set it */
        $watermark = str_replace("'", '"', self::str(read_config_option('graph_watermark')));
        if ($watermark !== '') {
            $graph_opts .= '--watermark ' . rrdtool_pipe_quote($watermark) . RRD_NL;
        }

        return $graph_opts;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? (string) $value : '';
    }

    private static function isChecked(mixed $value): bool
    {
        return $value === CHECKED || $value === true;
    }

    private static function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === false || $value === '' || $value === '0' || $value === 0 || $value === 0.0 || $value === array();
    }
}
