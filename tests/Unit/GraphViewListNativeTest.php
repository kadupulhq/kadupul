<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 1) . '/Symfony/GraphViewerCoverageRegistration.php';

use Kadupul\Tests\GraphViewerCoverageRegistration;
use PHPUnit\Framework\TestCase;

final class GraphViewListNativeTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testNativeListFlowKeepsRequestSessionAndRenderedValuesConsistent(array $scenario, string $expected): void
    {
        $result = $this->runController($scenario);
        self::assertSame($expected, $result['request']['graph_list']);
        self::assertSame($expected, $result['session']['sess_gl_graph_list']);
        self::assertStringNotContainsString('Warning:', $result['html']);
        self::assertStringNotContainsString('Fatal error:', $result['html']);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertTrue($document->loadHTML($result['html'], LIBXML_NONET));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $inputs = $xpath->query('//input[@id="graph_list"]');
        self::assertCount(1, $inputs);
        self::assertSame($expected, $inputs->item(0)->getAttribute('value'));
        self::assertCount(0, $xpath->query('//x'));
        self::assertStringNotContainsString('<script>alert', $result['html']);
        self::assertMatchesRegularExpression('/var graphList = ("[^"\r\n]*");/', $result['html']);
        preg_match('/var graphList = ("[^"\r\n]*");/', $result['html'], $match);
        self::assertSame($expected, json_decode($match[1], true, 512, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('encodeURIComponent(graphList)', $result['html']);
        if (!empty($scenario['request']['site_id'])) {
            self::assertSame($scenario['request']['location'] === 'Absent' ? '-1' : 'Lab', $result['request']['location']);
        }
    }

    public static function lists(): array
    {
        return array(
            'ordered unique addition' => array(array('request' => array('page' => 1, 'graph_list' => '3,1,3', 'graph_add' => '2')), '3,1,2'),
            'empty list' => array(array('request' => array('page' => 1, 'graph_list' => '')), ''),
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
    }

    public function testListRendersTheUsersReportWithTheInstalledTimespanAndAlignmentChoices(): void
    {
        $result = $this->runController(array('request' => array('page' => 1), 'settings' => array('default_timespan' => '7'), 'with_reports' => true));
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($result['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//select[@id="report_id"]/option'));
        self::assertSame('My report', $xpath->evaluate('string(//select[@id="report_id"]/option)'));
        self::assertSame('Last <week>', $xpath->evaluate('string(//select[@id="timespan"]/option[@value="7" and @selected])'));
        self::assertSame('Middle & centered', $xpath->evaluate('string(//select[@id="align"]/option[@value="2" and @selected])'));
    }

    public function testNativeAjaxSearchReturnsTheParentTreePath(): void
    {
        $result = $this->runController(array('request' => array('action' => 'ajax_search', 'str' => 'Child')));
        self::assertSame(array('tree_anchor-4', 'tbranch-1'), json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testDeviceLookupAndUnknownActionsKeepTheirNativeOutput(): void
    {
        $hosts = $this->runController(array('request' => array('action' => 'ajax_hosts', 'term' => 'Dev')));
        $unknown = $this->runController(array('request' => array('action' => 'unknown')));
        self::assertSame(array(array('label' => 'Device', 'id' => 1)), json_decode($hosts['html'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('', $unknown['html']);
        self::assertSame(array(), $unknown['trace']);
    }

    public function testNativeNodeLookupUsesTheStoredBranchTree(): void
    {
        $result = $this->runController(array('request' => array('action' => 'get_node', 'tree_id' => 0, 'id' => 'tbranch-2')));
        self::assertSame(array('tree_id' => 4, 'parent' => 2), json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR));
    }

    /** A tree the viewer may not open, including a disabled or missing one, takes the same denial as before. */
    public function testNativeTreeContentAsksForAnEnabledTreeAndStopsWhenDenied(): void
    {
        $request = array('action' => 'tree_content', 'node' => 'tree_anchor-5');
        $denied = $this->runController(array('request' => $request, 'tree_allowed' => false));
        $allowed = $this->runController(array('request' => $request, 'tree_allowed' => true));
        self::assertSame(array(array(5, 0, true)), $denied['tree_checks']);
        self::assertSame(array(array(5, 0, true)), $allowed['tree_checks']);
        self::assertStringNotContainsString('<x-tree-pane>', $denied['html']);
        self::assertStringContainsString('<x-tree-pane>5</x-tree-pane>', $allowed['html']);
        self::assertStringContainsString('data-refresh-ms="300000"', $allowed['html']);
    }

    public function testTreeLayoutTreatsStoredPreferencesAndTheReturnUrlAsData(): void
    {
        $widths = $this->runController(['request' => ['action' => 'tree'], 'settings' => [
            'min_tree_width' => '300extra', 'max_tree_width' => 'invalid',
        ]]);
        self::assertStringContainsString('data-minimum="300" data-maximum="0"', $widths['html']);
        $tree = $this->runController(['request' => ['action' => 'tree_content'], 'settings' => ['page_refresh' => 'invalid'],
            'uri' => '/graph_view.php?action=tree_content&node=tree_anchor-5']);
        self::assertStringContainsString('data-refresh-ms="0"', $tree['html']);
        self::assertStringContainsString('action=tree&amp;node=tree_anchor-5', $tree['html']);
        $offsite = $this->runController(['request' => ['action' => 'tree_content'], 'uri' => '//example.invalid/graph_view.php']);
        self::assertStringContainsString('data-refresh-url="index.php"', $offsite['html']);
    }

    /** Only the numeric part of a tree anchor reaches the tree lookup and pane. */
    public function testNativeTreeContentUsesTheNumericTreeId(): void
    {
        $result = $this->runController(array('request' => array('action' => 'tree_content', 'node' => 'tree_anchor-5 & 6'), 'tree_allowed' => true));
        self::assertSame(array(array(5, 0, true)), $result['tree_checks']);
        self::assertStringContainsString('<x-tree-pane>5</x-tree-pane>', $result['html']);
    }

    public function testReportActionAddsEachSelectedGraphAndStopsAtTheFirstFailure(): void
    {
        $request = array('action' => 'ajax_reports', 'graph_list' => '7,8,9', 'report_id' => 3, 'timespan' => 5, 'align' => 2);
        $added = $this->runController(array('request' => $request));
        $failed = $this->runController(array('request' => $request, 'report_failures' => array(8)));
        $empty = $this->runController(array('request' => array('action' => 'ajax_reports', 'report_id' => 3)));
        self::assertSame(array(array(3, '7', 5, 2), array(3, '8', 5, 2), array(3, '9', 5, 2)), $added['trace']['reports']);
        self::assertSame(array(array(3, '7', 5, 2), array(3, '8', 5, 2)), $failed['trace']['reports']);
        self::assertSame(array('reports_graphs_added'), array_keys($added['session']['sess_messages']));
        self::assertSame(array('reports_add_error'), array_keys($failed['session']['sess_messages']));
        self::assertSame(array('reports_no_graph'), array_keys($empty['session']['sess_messages']));
        self::assertArrayNotHasKey('reports', $empty['trace']);
        self::assertSame('', $added['html']);
    }

    public function testTimespanUpdateKeepsBothRequestedDates(): void
    {
        $result = $this->runController(array('request' => array('action' => 'update_timespan', 'date1' => '2026-01-01 00:00', 'date2' => '2026-01-02 00:00')));
        self::assertSame('2026-01-01 00:00', $result['session']['sess_current_date1']);
        self::assertSame('2026-01-02 00:00', $result['session']['sess_current_date2']);
    }

    /** @param array<string, string> $expected */
    #[\PHPUnit\Framework\Attributes\DataProvider('graphSettings')]
    public function testSaveStoresTheSettingsOfTheViewThatSentThem(array $request, array $denied, array $expected): void
    {
        $result = $this->runController(array('request' => array('action' => 'save') + $request, 'denied_views' => $denied));
        $writes = array();
        foreach ($result['trace']['writes'] ?? array() as [$sql, $parameters]) {
            self::assertStringStartsWith('INSERT INTO settings_user', $sql);
            self::assertSame(1, $parameters[0]);
            $writes[$parameters[1]] = (string) $parameters[2];
        }
        self::assertSame($expected, $writes);
    }

    public static function graphSettings(): array
    {
        $values = array('predefined_timespan' => 7, 'predefined_timeshift' => 5, 'columns' => 3, 'graphs' => 20);
        return array(
            // A non-empty thumbnails value reaches the delimiter-less legacy regular expression; an empty one is stored as off.
            'preview' => array($values + array('section' => 'preview', 'thumbnails' => ''), array(), array('default_timespan' => '7', 'default_timeshift' => '5',
                'num_columns' => '3', 'preview_graphs_per_page' => '20', 'thumbnail_section_preview' => '')),
            'tree' => array($values + array('thumbnails' => ''), array(), array('default_timespan' => '7', 'default_timeshift' => '5',
                'num_columns_tree' => '3', 'treeview_graphs_per_page' => '20', 'thumbnail_section_tree_2' => '')),
            'without graph settings' => array($values, array('graph_settings'), array()),
        );
    }

    public function testTreeLayoutRemembersTheSelectedTree(): void
    {
        $result = $this->runController(array('request' => array('action' => 'tree', 'tree_id' => 6)));
        self::assertSame(6, $result['session']['sess_tree_id']);
    }

    /** @param array<string, int|string> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('nodes')]
    public function testNodeLookupResolvesTheTreeAndParent(array $request, array $expected): void
    {
        $result = $this->runController(array('request' => array('action' => 'get_node') + $request, 'settings' => array('default_tree_id' => '9')));
        self::assertSame($expected, json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR));
    }

    public static function nodes(): array
    {
        return array(
            'default tree' => array(array('tree_id' => 'default', 'id' => '#'), array('tree_id' => 9, 'parent' => -1)),
            'undefined tree' => array(array('tree_id' => 'undefined'), array('tree_id' => 9, 'parent' => -1)),
            'tree anchor' => array(array('tree_id' => 0, 'id' => 'tree_anchor-4'), array('tree_id' => 4, 'parent' => -1)),
            'no tree' => array(array('id' => '#'), array('tree_id' => 9, 'parent' => -1)),
        );
    }

    public function testTreeContentFollowsTheRequestedOrRememberedNode(): void
    {
        $denied = $this->runController(array('request' => array('action' => 'tree_content', 'node' => 'tbranch-2'), 'denied_views' => array('show_tree')));
        self::assertStringContainsString('YOU DO NOT HAVE RIGHTS FOR TREE VIEW', $denied['html']);
        self::assertSame(array(), $denied['tree_checks']);

        $branch = $this->runController(array('request' => array('action' => 'tree_content', 'node' => 'tbranch-2', 'hgd' => 'gt_3'), 'tree_allowed' => true));
        self::assertSame(array(array(4, 0, true)), $branch['tree_checks']);
        self::assertSame(array(array(4, 2, 'gt_3')), $branch['trace']['panes']);
        self::assertSame(array('tbranch-2', 'gt_3'), array($branch['session']['sess_graph_node'], $branch['session']['sess_graph_hgd']));

        $remembered = $this->runController(array('request' => array('action' => 'tree_content'), 'tree_allowed' => true,
            'session' => array('sess_graph_node' => 'tree_anchor-4', 'sess_graph_hgd' => '')));
        self::assertSame(array(array(4, 0, '')), $remembered['trace']['panes']);
    }

    public function testPreviewRequiresItsViewRight(): void
    {
        $result = $this->runController(array('request' => array('action' => 'preview'), 'denied_views' => array('show_preview')));
        self::assertStringContainsString('YOU DO NOT HAVE RIGHTS FOR PREVIEW VIEW', $result['html']);
        self::assertArrayNotHasKey('graphs', $result['trace']);
    }

    /** @param array<string, int|string> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('previews')]
    public function testPreviewBuildsItsGraphQueryFromTheFilters(array $request, string $where, string $area): void
    {
        $graphs = array(array('local_graph_id' => 8, 'host_id' => 1, 'disabled' => '', 'width' => 400, 'height' => 100, 'title_cache' => 'Traffic <in>'));
        $result = $this->runController(array('request' => array('action' => 'preview', 'graphs' => 5, 'page' => 2) + $request, 'graphs' => $graphs));
        self::assertSame(array(array($where, 'gtg.title_cache', '5,5')), $result['trace']['graphs']);
        self::assertStringContainsString('<x-preview-filter page="graph_view.php" action="preview">', $result['html']);
        self::assertStringContainsString($area, $result['html']);
        self::assertStringNotContainsString('Warning:', $result['html']);
    }

    public static function previews(): array
    {
        return array(
            'selected graphs' => array(array('style' => 'selective', 'graph_list' => '7,x', 'graph_add' => '8', 'graph_remove' => '7', 'rfilter' => 'Traffic',
                'host_id' => 1, 'graph_template_id' => '3,4', 'thumbnails' => 'true'),
                " gtg.title_cache RLIKE 'Traffic' AND (gtg.local_graph_id IN (8)) AND gl.host_id=1 AND  (gl.graph_template_id IN (3,4))", "id='wrapper_8'"),
            'device and template not set' => array(array('external_id' => 'unknown', 'host_id' => 0, 'graph_template_id' => '0'),
                ' gl.host_id=0 AND  (gl.graph_template_id IN (0))', "id='wrapper_8'"),
            'external device' => array(array('external_id' => 'asset-1'), ' gl.host_id=1', "id='wrapper_8'"),
        );
    }

    public function testListRequiresItsViewRight(): void
    {
        $result = $this->runController(array('request' => array('action' => 'list'), 'denied_views' => array('show_list')));
        self::assertStringContainsString('YOU DO NOT HAVE RIGHTS FOR LIST VIEW', $result['html']);
        self::assertArrayNotHasKey('graphs', $result['trace']);
    }

    /** @param array<string, int|string> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('listQueries')]
    public function testListBuildsItsGraphQueryAndRowsFromTheFilters(array $request, array $realms, string $where, int $cells): void
    {
        $graphs = array(
            array('local_graph_id' => 7, 'title_cache' => 'Traffic <in>', 'description' => 'Device', 'height' => 100, 'width' => 400, 'graph_source' => '1'),
            array('local_graph_id' => 8, 'title_cache' => 'Custom', 'description' => 'Device', 'height' => 120, 'width' => 500, 'graph_source' => '0'),
        );
        $details = array(
            7 => array('source' => 1, 'name' => 'Interface <b>', 'url' => 'graph_templates.php?action=template_edit&id=3'),
            8 => array('source' => 2, 'name' => 'Query', 'url' => 'data_queries.php', 'graph_name' => 'Renamed', 'graph_description' => 'Described'),
        );
        $result = $this->runController(array('request' => array('page' => 1) + $request, 'realms' => $realms, 'graphs' => $graphs, 'template_details' => $details));
        self::assertSame($where, $result['trace']['graphs'][0][0]);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertTrue($document->loadHTML($result['html'], LIBXML_NONET));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        self::assertCount(2, $xpath->query('//tr[@id="line7" or @id="line8"]'));
        self::assertSame($cells, $xpath->query('//tr[@id="line8"]/td')->length);
        self::assertSame('100x400', trim($xpath->query('//tr[@id="line7"]/td')->item($cells - 2)->textContent));
        self::assertStringNotContainsString('Warning:', $result['html']);
        if ($realms !== array()) {
            self::assertSame(array('Traffic <in>', 'Device', 'Graph Template', 'Interface <b>'), array_map(static fn(DOMNode $cell): string => trim($cell->textContent), array_slice(iterator_to_array($xpath->query('//tr[@id="line7"]/td')), 0, 4)));
            self::assertSame('Described', trim($xpath->query('//tr[@id="line8"]/td')->item(1)->textContent));
        }
    }

    public static function listQueries(): array
    {
        return array(
            'editor filters' => array(array('rfilter' => 'Traffic', 'site_id' => 0, 'host_id' => 1, 'location' => '0', 'graph_template_id' => '3'), array(10),
                " gtg.title_cache RLIKE 'Traffic' AND h.site_id=0 AND gl.host_id=1 AND h.location = \"\" AND  (gl.graph_template_id IN (3))", 6),
            'viewer filters' => array(array('site_id' => 2, 'host_id' => 0, 'graph_template_id' => '0'), array(),
                ' h.site_id=2 AND gl.host_id=0 AND  (gl.graph_template_id IN (0))', 3),
        );
    }

    private function runController(array $scenario): array
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/graph-view-native-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $coverage = GraphViewerCoverageRegistration::active();
        $encoded = json_encode($scenario, JSON_THROW_ON_ERROR);
        try {
            self::assertTrue(copy($root . '/graph_view.php', $directory . '/graph_view.php'));
            $measure = array('-d', 'auto_prepend_file=');
            $environment = null;
            if ($coverage !== null) {
                mkdir($directory . '/coverage', 0700);
                [$measure, $variables] = GraphViewerCoverageRegistration::child($directory . '/coverage', $encoded, array($directory . '/graph_view.php' => 'graph_view.php'));
                $environment = array_merge(getenv(), $variables);
            }
            $command = array_merge(array(PHP_BINARY, '-d', 'error_reporting=24575'), $measure, array($root . '/tests/Fixtures/graph-view-list-native.php', $encoded, $directory));
            $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stdout . $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            if ($coverage !== null) {
                GraphViewerCoverageRegistration::admit($coverage, $directory . '/coverage', $encoded, array('graph_view.php', 'lib/graph_display.php'), 1);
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
}
