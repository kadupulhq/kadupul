<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\GraphViewListNative;

use DOMDocument;
use DOMNode;
use DOMXPath;
use FilesystemIterator;
use Kadupul\Tests\GraphViewerCoverageRegistration;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once dirname(__DIR__, 1) . '/Symfony/GraphViewerCoverageRegistration.php';

test('native list flow keeps request session and rendered values consistent', function (array $scenario, string $expected): void {
    $result = runController($scenario);
    expect($result['request']['graph_list'])->toBe($expected)
        ->and($result['session']['sess_gl_graph_list'])->toBe($expected)
        ->and($result['html'])->not->toContain('Warning:')
        ->not->toContain('Fatal error:');
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($document);
    $inputs = $xpath->query('//input[@id="graph_list"]');
    expect($inputs)->toHaveCount(1)
        ->and($inputs->item(0)->getAttribute('value'))->toBe($expected)
        ->and($xpath->query('//x'))->toHaveCount(0)
        ->and($result['html'])->not->toContain('<script>alert')
        ->toMatch('/var graphList = ("[^"\r\n]*");/');
    preg_match('/var graph_list_array = (\[[0-9,]*\]);/', $result['html'], $array);
    expect(json_decode($array[1], true, 512, JSON_THROW_ON_ERROR))->toBe($expected === '' ? [] : array_map('intval', explode(',', $expected)));
    preg_match('/var graphList = ("[^"\r\n]*");/', $result['html'], $match);
    expect(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and($result['html'])->toContain('encodeURIComponent(graphList)');
    if (!empty($scenario['request']['site_id'])) {
        expect($result['request']['location'])->toBe($scenario['request']['location'] === 'Absent' ? '-1' : 'Lab');
    }
})->with('lists');

dataset('lists', function (): array {
    return array(
        'ordered unique addition' => array(array('request' => array('page' => 1, 'graph_list' => '3,1,3', 'graph_add' => '2')), '3,1,2'),
        'empty list' => array(array('request' => array('page' => 1, 'graph_list' => '')), ''),
        'zero alongside another ID' => array(array('request' => array('page' => 1, 'graph_list' => '0,2')), '0,2'),
        'leading zero' => array(array('request' => array('page' => 1, 'graph_list' => '05,5')), '5'),
        'remove last' => array(array('request' => array('page' => 1, 'graph_list' => '5', 'graph_remove' => '5'), 'session' => array('sess_gl_graph_list' => '5')), ''),
        'paging preserves session' => array(array('request' => array('page' => 2), 'session' => array('sess_gl_graph_list' => '1,2')), '1,2'),
        'mixed stale session' => array(array('request' => array('page' => 1), 'session' => array('sess_gl_graph_list' => '1,<script>,2')), '1,2'),
        'noninteger numeric values' => array(array('request' => array('page' => 1, 'graph_list' => '1e3,-4,1.5')), ''),
        'hostile session attribute' => array(array('request' => array('page' => 1), 'session' => array('sess_gl_graph_list' => "1'><script>alert(1)</script>")), ''),
        'new view resets selection' => array(array('request' => array(), 'session' => array('sess_gl_graph_list' => '1,2')), ''),
        'matching site and location' => array(array('request' => array('page' => 1, 'graph_list' => '1,2', 'site_id' => 2, 'location' => 'Lab', 'rows' => 10)), '1,2'),
        'mismatched site and location' => array(array('request' => array('page' => 1, 'graph_list' => '1,2', 'site_id' => 2, 'location' => 'Absent', 'rows' => 20)), '1,2'),
    );
});

test('list renders the users report with the installed timespan and alignment choices', function (): void {
    $result = runController(array('request' => array('page' => 1), 'settings' => array('default_timespan' => '7'), 'with_reports' => true));
    $document = new DOMDocument();
    expect($document->loadHTML($result['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $xpath = new DOMXPath($document);
    expect($xpath->query('//select[@id="report_id"]/option'))->toHaveCount(1)
        ->and($xpath->evaluate('string(//select[@id="report_id"]/option)'))->toBe('My report')
        ->and($xpath->evaluate('string(//select[@id="timespan"]/option[@value="7" and @selected])'))->toBe('Last <week>')
        ->and($xpath->evaluate('string(//select[@id="align"]/option[@value="2" and @selected])'))->toBe('Middle & centered');
});

test('native ajax search returns the parent tree path', function (): void {
    $result = runController(array('request' => array('action' => 'ajax_search', 'str' => 'Child')));
    expect(json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR))->toBe(array('tree_anchor-4', 'tbranch-1'));
});

test('device lookup and unknown actions keep their native output', function (): void {
    $hosts = runController(array('request' => array('action' => 'ajax_hosts', 'term' => 'Dev')));
    $unknown = runController(array('request' => array('action' => 'unknown')));
    expect(json_decode($hosts['html'], true, 512, JSON_THROW_ON_ERROR))->toBe(array(array('label' => 'Device', 'id' => 1)))
        ->and($unknown['html'])->toBe('')
        ->and($unknown['trace'])->toBe(array());
});

test('native node lookup uses the stored branch tree', function (): void {
    $result = runController(array('request' => array('action' => 'get_node', 'tree_id' => 0, 'id' => 'tbranch-2')));
    expect(json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR))->toBe(array('tree_id' => 4, 'parent' => 2));
});

// A tree the viewer may not open, including a disabled or missing one, takes the same denial as before.
test('native tree content asks for an enabled tree and stops when denied', function (): void {
    $request = array('action' => 'tree_content', 'node' => 'tree_anchor-5');
    $denied = runController(array('request' => $request, 'tree_allowed' => false));
    $allowed = runController(array('request' => $request, 'tree_allowed' => true));
    expect($denied['tree_checks'])->toBe(array(array(5, 0, true)))
        ->and($allowed['tree_checks'])->toBe(array(array(5, 0, true)))
        ->and($denied['html'])->not->toContain('<x-tree-pane>')
        ->and($allowed['html'])->toContain('<x-tree-pane>5</x-tree-pane>')
        ->toContain('data-refresh-ms="300000"');
});

test('tree layout treats stored preferences and the return url as data', function (): void {
    $widths = runController(['request' => ['action' => 'tree'], 'settings' => [
        'min_tree_width' => '300extra', 'max_tree_width' => 'invalid',
    ]]);
    expect($widths['html'])->toContain('data-minimum="300" data-maximum="0"');
    $tree = runController(['request' => ['action' => 'tree_content'], 'settings' => ['page_refresh' => 'invalid'],
        'uri' => '/graph_view.php?action=tree_content&node=tree_anchor-5']);
    expect($tree['html'])->toContain('data-refresh-ms="0"')
        ->toContain('action=tree&amp;node=tree_anchor-5');
    $offsite = runController(['request' => ['action' => 'tree_content'], 'uri' => '//example.invalid/graph_view.php']);
    expect($offsite['html'])->toContain('data-refresh-url="index.php"');
});

// Only the numeric part of a tree anchor reaches the tree lookup and pane.
test('native tree content uses the numeric tree id', function (): void {
    $result = runController(array('request' => array('action' => 'tree_content', 'node' => 'tree_anchor-5 & 6'), 'tree_allowed' => true));
    expect($result['tree_checks'])->toBe(array(array(5, 0, true)))
        ->and($result['html'])->toContain('<x-tree-pane>5</x-tree-pane>');
});

test('report action adds each selected graph and stops at the first failure', function (): void {
    $request = array('action' => 'ajax_reports', 'graph_list' => '7,8,9', 'report_id' => 3, 'timespan' => 5, 'align' => 2);
    $added = runController(array('request' => $request));
    $failed = runController(array('request' => $request, 'report_failures' => array(8)));
    $empty = runController(array('request' => array('action' => 'ajax_reports', 'report_id' => 3)));
    expect($added['trace']['reports'])->toBe(array(array(3, '7', 5, 2), array(3, '8', 5, 2), array(3, '9', 5, 2)))
        ->and($failed['trace']['reports'])->toBe(array(array(3, '7', 5, 2), array(3, '8', 5, 2)))
        ->and(array_keys($added['session']['sess_messages']))->toBe(array('reports_graphs_added'))
        ->and(array_keys($failed['session']['sess_messages']))->toBe(array('reports_add_error'))
        ->and(array_keys($empty['session']['sess_messages']))->toBe(array('reports_no_graph'));
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('reports', $empty['trace']);
    expect($added['html'])->toBe('');
});

test('timespan update keeps both requested dates', function (): void {
    $result = runController(array('request' => array('action' => 'update_timespan', 'date1' => '2026-01-01 00:00', 'date2' => '2026-01-02 00:00')));
    expect($result['session']['sess_current_date1'])->toBe('2026-01-01 00:00')
        ->and($result['session']['sess_current_date2'])->toBe('2026-01-02 00:00');
});

test('save stores the settings of the view that sent them', function (array $request, array $denied, array $expected): void {
    $result = runController(array('request' => array('action' => 'save') + $request, 'denied_views' => $denied));
    $writes = array();
    foreach ($result['trace']['writes'] ?? array() as [$sql, $parameters]) {
        expect($sql)->toStartWith('INSERT INTO settings_user')
            ->and($parameters[0])->toBe(1);
        $writes[$parameters[1]] = (string) $parameters[2];
    }
    expect($writes)->toBe($expected);
})->with('graph settings');

dataset('graph settings', function (): array {
    $values = array('predefined_timespan' => 7, 'predefined_timeshift' => 5, 'columns' => 3, 'graphs' => 20);
    return array(
        // A non-empty thumbnails value reaches the delimiter-less legacy regular expression; an empty one is stored as off.
        'preview' => array($values + array('section' => 'preview', 'thumbnails' => ''), array(), array('default_timespan' => '7', 'default_timeshift' => '5',
            'num_columns' => '3', 'preview_graphs_per_page' => '20', 'thumbnail_section_preview' => '')),
        'tree' => array($values + array('thumbnails' => ''), array(), array('default_timespan' => '7', 'default_timeshift' => '5',
            'num_columns_tree' => '3', 'treeview_graphs_per_page' => '20', 'thumbnail_section_tree_2' => '')),
        'without graph settings' => array($values, array('graph_settings'), array()),
    );
});

test('tree layout remembers the selected tree', function (): void {
    $result = runController(array('request' => array('action' => 'tree', 'tree_id' => 6)));
    expect($result['session']['sess_tree_id'])->toBe(6);
});

test('node lookup resolves the tree and parent', function (array $request, array $expected): void {
    $result = runController(array('request' => array('action' => 'get_node') + $request, 'settings' => array('default_tree_id' => '9')));
    expect(json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
})->with('nodes');

dataset('nodes', function (): array {
    return array(
        'default tree' => array(array('tree_id' => 'default', 'id' => '#'), array('tree_id' => 9, 'parent' => -1)),
        'undefined tree' => array(array('tree_id' => 'undefined'), array('tree_id' => 9, 'parent' => -1)),
        'tree anchor' => array(array('tree_id' => 0, 'id' => 'tree_anchor-4'), array('tree_id' => 4, 'parent' => -1)),
        'no tree' => array(array('id' => '#'), array('tree_id' => 9, 'parent' => -1)),
    );
});

test('tree content follows the requested or remembered node', function (): void {
    $denied = runController(array('request' => array('action' => 'tree_content', 'node' => 'tbranch-2'), 'denied_views' => array('show_tree')));
    expect($denied['html'])->toContain('YOU DO NOT HAVE RIGHTS FOR TREE VIEW')
        ->and($denied['tree_checks'])->toBe(array());

    $branch = runController(array('request' => array('action' => 'tree_content', 'node' => 'tbranch-2', 'hgd' => 'gt_3'), 'tree_allowed' => true));
    expect($branch['tree_checks'])->toBe(array(array(4, 0, true)))
        ->and($branch['trace']['panes'])->toBe(array(array(4, 2, 'gt_3')))
        ->and(array($branch['session']['sess_graph_node'], $branch['session']['sess_graph_hgd']))->toBe(array('tbranch-2', 'gt_3'));

    $remembered = runController(array('request' => array('action' => 'tree_content'), 'tree_allowed' => true,
        'session' => array('sess_graph_node' => 'tree_anchor-4', 'sess_graph_hgd' => '')));
    expect($remembered['trace']['panes'])->toBe(array(array(4, 0, '')));
});

test('preview requires its view right', function (): void {
    $result = runController(array('request' => array('action' => 'preview'), 'denied_views' => array('show_preview')));
    expect($result['html'])->toContain('YOU DO NOT HAVE RIGHTS FOR PREVIEW VIEW');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('graphs', $result['trace']);
});

test('preview builds its graph query from the filters', function (array $request, string $where, string $area): void {
    $graphs = array(array('local_graph_id' => 8, 'host_id' => 1, 'disabled' => '', 'width' => 400, 'height' => 100, 'title_cache' => 'Traffic <in>'));
    $result = runController(array('request' => array('action' => 'preview', 'graphs' => 5, 'page' => 2) + $request, 'graphs' => $graphs));
    expect($result['trace']['graphs'])->toBe(array(array($where, 'gtg.title_cache', '5,5')))
        ->and($result['html'])->toContain('<x-preview-filter page="graph_view.php" action="preview">')
        ->toContain($area)
        ->not->toContain('Warning:');
})->with('previews');

dataset('previews', function (): array {
    return array(
        'selected graphs' => array(array('style' => 'selective', 'graph_list' => '7,x', 'graph_add' => '8', 'graph_remove' => '7', 'rfilter' => 'Traffic',
            'host_id' => 1, 'graph_template_id' => '3,4', 'thumbnails' => 'true'),
            " gtg.title_cache RLIKE 'Traffic' AND (gtg.local_graph_id IN (8)) AND gl.host_id=1 AND  (gl.graph_template_id IN (3,4))", "id='wrapper_8'"),
        'device and template not set' => array(array('external_id' => 'unknown', 'host_id' => 0, 'graph_template_id' => '0'),
            ' gl.host_id=0 AND  (gl.graph_template_id IN (0))', "id='wrapper_8'"),
        'external device' => array(array('external_id' => 'asset-1'), ' gl.host_id=1', "id='wrapper_8'"),
    );
});

test('list requires its view right', function (): void {
    $result = runController(array('request' => array('action' => 'list'), 'denied_views' => array('show_list')));
    expect($result['html'])->toContain('YOU DO NOT HAVE RIGHTS FOR LIST VIEW');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('graphs', $result['trace']);
});

test('list builds its graph query and rows from the filters', function (array $request, array $realms, string $where, int $cells): void {
    $graphs = array(
        array('local_graph_id' => 7, 'title_cache' => 'Traffic <in>', 'description' => 'Device', 'height' => 100, 'width' => 400, 'graph_source' => '1'),
        array('local_graph_id' => 8, 'title_cache' => 'Custom', 'description' => 'Device', 'height' => 120, 'width' => 500, 'graph_source' => '0'),
    );
    $details = array(
        7 => array('source' => 1, 'name' => 'Interface <b>', 'url' => 'graph_templates.php?action=template_edit&id=3'),
        8 => array('source' => 2, 'name' => 'Query', 'url' => 'data_queries.php', 'graph_name' => 'Renamed', 'graph_description' => 'Described'),
    );
    $result = runController(array('request' => array('page' => 1) + $request, 'realms' => $realms, 'graphs' => $graphs, 'template_details' => $details));
    expect($result['trace']['graphs'][0][0])->toBe($where);
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($document);
    expect($xpath->query('//tr[@id="line7" or @id="line8"]'))->toHaveCount(2)
        ->and($xpath->query('//tr[@id="line8"]/td')->length)->toBe($cells)
        ->and(trim($xpath->query('//tr[@id="line7"]/td')->item($cells - 2)->textContent))->toBe('100x400')
        ->and($result['html'])->not->toContain('Warning:');
    if ($realms !== array()) {
        expect(array_map(static fn(DOMNode $cell): string => trim($cell->textContent), array_slice(iterator_to_array($xpath->query('//tr[@id="line7"]/td')), 0, 4)))->toBe(array('Traffic <in>', 'Device', 'Graph Template', 'Interface <b>'))
            ->and(trim($xpath->query('//tr[@id="line8"]/td')->item(1)->textContent))->toBe('Described');
    }
})->with('list queries');

dataset('list queries', function (): array {
    return array(
        'editor filters' => array(array('rfilter' => 'Traffic', 'site_id' => 0, 'host_id' => 1, 'location' => '0', 'graph_template_id' => '3'), array(10),
            " gtg.title_cache RLIKE 'Traffic' AND h.site_id=0 AND gl.host_id=1 AND h.location = \"\" AND  (gl.graph_template_id IN (3))", 6),
        'viewer filters' => array(array('site_id' => 2, 'host_id' => 0, 'graph_template_id' => '0'), array(),
            ' h.site_id=2 AND gl.host_id=0 AND  (gl.graph_template_id IN (0))', 3),
    );
});

function runController(array $scenario): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/graph-view-native-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = GraphViewerCoverageRegistration::active();
    $encoded = json_encode($scenario, JSON_THROW_ON_ERROR);
    try {
        expect(copy($root . '/graph_view.php', $directory . '/graph_view.php'))->toBeTrue();
        $measure = array('-d', 'auto_prepend_file=');
        $environment = null;
        if ($coverage !== null) {
            mkdir($directory . '/coverage', 0700);
            [$measure, $variables] = GraphViewerCoverageRegistration::child($directory . '/coverage', $encoded, array($directory . '/graph_view.php' => 'graph_view.php'));
            $environment = array_merge(getenv(), $variables);
        }
        $command = array_merge(array(PHP_BINARY, '-d', 'error_reporting=24575'), $measure, array($root . '/tests/Fixtures/graph-view-list-native.php', $encoded, $directory));
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stdout . $stderr)
            ->and($stderr)->toBe('');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        if ($coverage !== null) {
            GraphViewerCoverageRegistration::admit($coverage, $directory . '/coverage', $encoded, array('graph_view.php', 'src/Graphing/Infrastructure/Legacy/NativeGraphDisplay.php'), 1);
        }
        return $result;
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
