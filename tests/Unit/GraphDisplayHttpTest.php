<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use function Kadupul\Tests\GraphXport\exportMeta;
use function Kadupul\Tests\GraphXport\parseCsv;
use function Kadupul\Tests\GraphXport\runExportResponse;

require_once __DIR__ . '/../Helpers/GraphZoomNativeHarness.php';
require_once __DIR__ . '/../Helpers/GraphXport.php';

test('graph display checks the admitted actor before RRDtool and preserves named hook positions', function () {
    $denied = GraphZoomNativeHarness::run(['actor' => 8, 'denied' => true, 'request' => ['action' => 'properties']]);
    expect($denied['headers'][0])->toContain(' 302 ')->and($denied['headers'])->toContain('Location: permission_denied.php')
        ->and($denied['acl'])->toBe([[4, 8]])->and($denied['rrd_calls'])->toBe([])->and($denied['html'])->toBe('');
    $page = GraphZoomNativeHarness::run(['actor' => 8, 'request' => ['action' => 'view'], 'realms' => [27], 'hook_markup' => true, 'page_refresh' => 'invalid']);
    $translated = GraphZoomNativeHarness::run(['locale' => 'fr-FR', 'request' => ['action' => 'view']]);
    expect($translated['html'])->toContain('Voir le graphique');
    expect(array_column($page['hooks'], 0))->toBe(['graph', 'page_buttons', 'graph_buttons', 'graph_buttons', 'tree_view_page_end'])
        ->and($page['html'])->toContain('<span data-plugin="page_buttons"></span>', '<span data-plugin="tree_view_page_end"></span>')
        ->and($page['html'])->toMatch('/var refreshTime\s*=\s*0;/')
        ->and(substr_count($page['html'], '<span data-plugin="graph_buttons"></span>'))->toBe(2);
});

test('graph properties respect collector placement, retain native command markup and escape stderr as text', function (int $poller, int $calls, string $result) {
    $page = GraphZoomNativeHarness::run(['actor' => 8, 'poller_id' => $poller, 'request' => ['action' => 'properties', 'rra_id' => 5, 'graph_start' => 120, 'graph_end' => 360]]);
    expect($page['headers'][0])->toContain(' 200 ')->and($page['rrd_calls'])->toHaveCount($calls)
        ->and($page['rrd_calls'][0][2])->toMatchArray(['print_source' => 1, 'graph_start' => 120, 'graph_end' => 360])
        ->and(array_unique(array_column($page['rrd_calls'], 3)))->toBe([8])
        ->and($page['html'])->toContain('<pre>command &amp; arguments</pre>', $result)->not->toContain('NATIVE_PAGE_FOOTER');
})->with([[1, 2, 'output &amp; details'], [2, 1, 'Not Checked']]);

test('export retains its attachment, stdout, inline table, HEAD and session protocols', function () {
    $result = ['meta' => exportMeta(), 'data' => [['col1' => '2', 'timestamp' => 0]]];
    [$csv, $headers, $producer] = runExportResponse($result, ['rra_id' => 3, 'graph_start' => 120, 'graph_end' => 240, 'graph_height' => 100], 'GET', 8);
    expect($headers)->toContain(
        'Content-Disposition: attachment; filename="Traffic.csv"',
        'Content-Type: application/vnd.ms-excel; charset=UTF-8',
        'Content-Transfer-Encoding: binary',
        'Content-Security-Policy: script-src nonce-native-test'
    )
        ->and($csv)->toStartWith("\xEF\xBB\xBF")->and($producer[3])->toBe(8)->and($producer[2])->toMatchArray(['export_csv' => true, 'graph_start' => '120', 'graph_end' => '240', 'graph_height' => '100']);
    [$html, $headers] = runExportResponse($result, ['format' => 'table', 'stdout' => 1]);
    expect($html)->toContain("id='csvExport'", 'Traffic', "class='download linkOverDark'")->and(preg_grep('/^Content-Disposition:/i', $headers))->toBe([]);
    [$body, $headers] = runExportResponse($result, [], 'HEAD');
    expect($body)->toBe('')->and($headers)->toContain('Content-Disposition: attachment; filename="Traffic.csv"');
    [$denied, $headers, $producer] = runExportResponse($result, [], 'GET', 0);
    expect($headers[0])->toContain(' 403 ')->and($denied)->toBe('')->and($producer)->toBeNull();
});

test('export passes the display overrides to RRDtool and renders summaries and every cell form', function () {
    $result = ['meta' => exportMeta(['columns' => 2, 'rows' => 2, 'legend' => ['col1' => 'In', 'col2' => 'Out']]),
        'data' => [['col1' => '0', 'col2' => 'bad<x>', 'timestamp' => 0], ['col1' => '0.123456', 'col2' => '12.3456']],
        'xport_meta' => ['NthPercentile' => [['value' => '95 <b>', 'format' => '95th <i>'], ['value' => '99', 'format' => '99th']],
            'Summation' => [['value' => '1 GB', 'format' => 'Total'], ['value' => '2 GB', 'format' => 'Peak']]]];
    [$csv, $headers, $producer] = runExportResponse($result, ['graph_width' => 640, 'graph_nolegend' => 1, 'show_source' => 1], 'GET', 8, ['HTTPS' => 'on']);
    $rows = parseCsv(ltrim($csv, "\xEF\xBB\xBF"));
    expect($producer[2])->toMatchArray(['graph_width' => '640', 'graph_nolegend' => '1', 'print_source' => '1', 'export_csv' => true])
        ->and($headers)->toContain('Pragma: cache', 'Content-Disposition: attachment; filename="Traffic.csv"')
        ->and($rows)->toContain(['Nth Percentile', '95 <b>', '95th <i>'], ['Nth Percentile', '99', '99th'], ['Summation', '1 GB', 'Total'], ['Summation', '2 GB', 'Peak'], ['Date', 'In', 'Out'])
        ->and($rows[count($rows) - 1])->toBe(['1970-01-01 00:01:00', '0.123456', '12.3456']);

    $result['meta']['legend']['col1'] = 'In <img src=x>';
    $result['meta']['title_cache'] = 'Traffic <script>wrong()</script>';
    [$html] = runExportResponse($result, ['format' => 'table', 'stdout' => 1]);
    expect($html)->toContain('nonce="fixture"', 'In &lt;img src=x&gt;', 'Traffic &lt;script&gt;wrong()&lt;/script&gt;')
        ->not->toContain('<img src=x>', '<script>wrong()');
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $cells = static fn(string $query): array => array_map(static fn(DOMNode $node): string => trim($node->textContent), iterator_to_array((new DOMXPath($document))->query($query)));
    // The summary rows continue the alternation that the fixed rows above them started.
    expect(array_slice($cells("//tr[@class='odd' or @class='even']/td[@class='left']"), -4))
        ->toBe(['Nth Percentile [ 95th <i> ]', 'Nth Percentile [ 99th ]', 'Summation [ Total ]', 'Summation [ Peak ]'])
        ->and(array_slice($cells("//tr[@class='odd' or @class='even']/@class"), -4))->toBe(['odd', 'even', 'odd', 'even'])
        ->and($cells("//table[@id='csvExport']//tr[td]/td[@class='right']"))->toBe(['-', '-(unexpected: bad<x>)', '0.1235', '12.35'])
        ->and(preg_grep('/^Pragma:/i', runExportResponse($result, ['stdout' => 1])[1]))->toBe([]);

    [$body, $headers] = runExportResponse(false, [], 'GET');
    expect($body)->toBe('')->and($headers)->toContain('Content-Disposition: attachment; filename="graph_export.csv"');
});

test('zoom keeps the requested window inside the stored archives', function (array $window, ?int $start, int $end) {
    $page = GraphZoomNativeHarness::run(['request' => ['action' => 'zoom', 'rra_id' => 5] + $window]);
    expect($page['headers'][0])->toContain(' 200 ')
        ->and(preg_match('/id="graph_start" value="(-?\d+)"/', $page['html'], $first))->toBe(1)
        ->and(preg_match('/id="graph_end" value="(\d+)"/', $page['html'], $last))->toBe(1)
        ->and((int) $last[1])->toBe($end);
    // A zoom considers only the selected archive: 1 step x 10 rows x 300 seconds.
    expect((int) $first[1])->toBeGreaterThanOrEqual($start ?? $page['before'] - 3000)->toBeLessThanOrEqual($start ?? $page['after'] - 3000);
})->with([
    'requested window' => [['graph_start' => 999, 'graph_end' => 1000], 999, 1000],
    'empty window gains a second' => [['graph_start' => 1000, 'graph_end' => 1000], 999, 1000],
    'start before the longest archive' => [['graph_start' => 0, 'graph_end' => 1000000], null, 1000000],
]);

test('an unknown display action keeps the native page frame around an empty table', function () {
    $page = GraphZoomNativeHarness::run(['request' => ['action' => 'unknown']]);
    expect($page['headers'][0])->toContain(' 200 ')->and($page['rrd_calls'])->toBe([])
        ->and($page['html'])->toStartWith('NATIVE_PAGE_HEADER')->toEndWith("<table width='100%' class='cactiTable'></table>NATIVE_PAGE_FOOTER");
});
