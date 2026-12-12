<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Runs the shipped lib/rrd.php in the characterization child, so its coverage
 * counts for the HTML maintenance report and for the graph item values that
 * imported templates store unchecked: a text alignment and a numeric rule.
 */

require_once dirname(__DIR__, 3) . '/Helpers/RrdCharacterization.php';

test('the HTML maintenance report encodes the file path and each difference', function (): void {
    $file = 'rra/<b>router</b>_11.rrd';
    $diff = array(
        'step' => 'Step <i>300</i> expected',
        'ds' => array('<b>in</b>' => array('type' => 'Type <script>x</script> differs')),
        'rra' => array('1' => array('rows' => 'Rows "700"')),
        'tune' => array($file . ' --heartbeat <b>in</b>:600'),
        'resize' => array($file . ' 1 GROW 100'),
    );
    $output = rrd_characterization_run($this, array(
        'coverage_contract' => 'rrd-observed-window',
        'options' => rrd_characterization_options(),
        'calls' => array(
            array('fn' => 'define', 'args' => array('CACTI_CLI', false)),
            array('fn' => 'rrdtool_tune', 'args' => array($file, $diff, true)),
        ),
    ));
    $printed = $output['results'][1]['printed'];

    expect($printed)->toContain('<tr><td>Type &lt;script&gt;x&lt;/script&gt; differs</td></tr>')
        ->and($printed)->toContain('&lt;b&gt;router&lt;/b&gt;_11.rrd --heartbeat &lt;b&gt;in&lt;/b&gt;:600')
        ->and($printed)->toContain('resize rra/&lt;b&gt;router&lt;/b&gt;_11.rrd 1 GROW 100')
        ->and($printed)->not->toContain('<script>')
        ->and($printed)->not->toContain('<b>');
});

test('a graph passes on only the text alignments RRDtool knows and numeric rule values', function (): void {
    $in = rrd_characterization_ds('traffic_in');
    $items = array(
        rrd_characterization_item(1, 'AREA', $in + array('hex' => '00CF00', 'text_format' => 'In')),
        rrd_characterization_item(2, 'TEXTALIGN', array('textalign' => 'center')),
        rrd_characterization_item(3, 'TEXTALIGN', array('textalign' => 'center --bogus')),
        rrd_characterization_item(4, 'VRULE', array('hex' => '000000', 'value' => ' 1700001800 ', 'text_format' => 'Change')),
        rrd_characterization_item(5, 'VRULE', array('hex' => '000000', 'value' => '1700001800 --bogus', 'text_format' => 'Forged')),
    );
    $graph = rrd_characterization_graph();
    $output = rrd_characterization_run($this, array(
        'coverage_contract' => 'rrd-observed-window',
        'files' => array('router_traffic_11.rrd'),
        'rrd_cfs' => array('AVERAGE', 'MIN', 'MAX', 'LAST'),
        'options' => rrd_characterization_options(),
        'db' => rrd_characterization_graph_db($graph, $items),
        'calls' => array(array('fn' => 'rrdtool_function_graph', 'args' => array(7, 0, array('graph_start' => 1700000000, 'graph_end' => 1700003600, 'print_source' => true), false, array(), 0))),
    ));
    $command = json_encode($output['results'][0], JSON_THROW_ON_ERROR);

    expect($command)->toContain('TEXTALIGN:center')
        ->and($command)->not->toContain('--bogus')
        ->and($command)->toContain('VRULE:1700001800');
});
