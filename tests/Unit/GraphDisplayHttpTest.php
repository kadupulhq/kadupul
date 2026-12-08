<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use function Kadupul\Tests\GraphXport\exportMeta;
use function Kadupul\Tests\GraphXport\runExportResponse;

require_once __DIR__ . '/../Helpers/GraphZoomNativeHarness.php';
require_once __DIR__ . '/../Helpers/GraphXport.php';

test('graph display checks the admitted actor before RRDtool and preserves named hook positions', function () {
    $denied = GraphZoomNativeHarness::run(['actor' => 8, 'denied' => true, 'request' => ['action' => 'properties']]);
    expect($denied['headers'][0])->toContain(' 302 ')->and($denied['headers'])->toContain('Location: permission_denied.php')
        ->and($denied['acl'])->toBe([[4, 8]])->and($denied['rrd_calls'])->toBe([])->and($denied['html'])->toBe('');
    $page = GraphZoomNativeHarness::run(['actor' => 8, 'request' => ['action' => 'view'], 'realms' => [27], 'hook_markup' => true, 'page_refresh' => 'invalid']);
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
