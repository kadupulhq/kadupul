<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\TreePresentationNative;

require_once __DIR__ . '/../Helpers/NativeTreePresentation.php';
require_once __DIR__ . '/../Helpers/NativeChildCoverageEvidence.php';

test('tree presentation retains persisted ordering selections and edit controls', function (array $case, array $expected): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/tree-presentation-native-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $input = json_encode($case, JSON_THROW_ON_ERROR);
    $environment = getenv();
    $environment['TREE_PRESENTATION_COVERAGE'] = $coverage === null ? '0' : '1';
    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
                $root . '/tests/Fixtures/tree-presentation-native.php', $root, $directory, $input],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $directory . '/stderr', 'w']],
            $pipes,
            $root,
            $environment
        );
        expect(is_resource($process))->toBeTrue();
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $errors = file_get_contents($directory . '/stderr');
        expect($status)->toBe(0, $errors)->and($errors)->toBe('');
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        expect($result['diagnostics'])->toBe([]);
        $document = new \DOMDocument();
        $prior = libxml_use_internal_errors(true);
        try {
            expect($document->loadHTML('<?xml encoding="UTF-8">' . ($result['html'] === '' ? '<html><body></body></html>' : $result['html'])))->toBeTrue();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prior);
        }
        $xpath = new \DOMXPath($document);
        expect($result['status'])->toBe($expected['status'] ?? 200);
        if (isset($expected['response'])) {
            expect($result['html'])->toBe($expected['response']);
        } elseif (isset($expected['confirm'])) {
            expect($xpath->evaluate('string(//input[@name="action"]/@value)'))->toBe('actions');
            expect($xpath->evaluate('string(//input[@name="drp_action"]/@value)'))->toBe((string) $expected['confirm']);
            expect(unserialize($xpath->evaluate('string(//input[@name="selected_items"]/@value)'), ['allowed_classes' => false]))->toBe(['7', '8']);
            expect($xpath->query('//input[@type="submit" and @value="Continue"]')->length)->toBe(1);
            expect($document->textContent)->toContain('Tree & alpha')->toContain('Beta');
        } elseif (isset($expected['ids'])) {
            $actual = [];
            foreach ($xpath->query('//input[@type="checkbox" and starts-with(@name,"chk_")]') as $checkbox) $actual[] = (int) substr($checkbox->getAttribute('name'), 4);
            expect($actual)->toBe($expected['ids']);
            expect($xpath->query('//form[@id="chk" and @action="tree.php" and @method="post"]')->length)->toBe(1);
            expect($result['row_cache'])->toHaveCount(1);
            $cache = $result['row_cache'][0];
            expect((int) $cache['user_id'])->toBe(1)->and($cache['class'])->toBe('tree');
            expect((int) $cache['total_rows'])->toBe($expected['total'] ?? count($expected['ids']));
            expect($result['count_hashes'])->toBe([$cache['hash']]);
        } else {
            // The settings form and the lock moved to Symfony; the item editor links there.
            expect($xpath->query('//form[@id="tree_edit"]')->length)->toBe(0);
            expect($xpath->query('//a[@href="app.php/graphing/trees/' . $expected['id'] . '/edit"]')->length)->toBe(1);
            expect($document->textContent)->toContain('Trees [edit: Tree & alpha]');
        }
        foreach ($expected['attributes'] ?? [] as $selector => $count) expect($xpath->query($selector)->length)->toBe($count);
        foreach ($expected['text'] ?? [] as $text) expect($document->textContent)->toContain($text);
        expect(count($result['tree_queries']))->toBeLessThanOrEqual(15);
        // The item editor page and the device search count devices through the shared row cache.
        if ((isset($expected['id']) && $expected['id'] > 0) || isset($expected['device_total'])) {
            expect($result['row_cache'])->toHaveCount(1);
            $cache = $result['row_cache'][0];
            expect((int) $cache['user_id'])->toBe(1)->and($cache['class'])->toBe('device');
            expect((int) $cache['total_rows'])->toBe($expected['device_total'] ?? 0);
            expect($result['count_hashes'])->toBe([$cache['hash']]);
        } elseif (!isset($expected['ids'])) expect($result['row_cache'])->toBe([]);
        if ($coverage !== null) {
            $sources = \NativeTreePresentation::sources();
            $markers = \NativeTreePresentation::markers();
            $report = $directory . '/tree.coverage';
            // Lookup/write endpoints render nothing. Their real controller execution
            // remains mandatory; the item editor page also draws its boxes through
            // the physical HTML helpers rather than an included-but-unused file.
            $hitSources = isset($expected['response']) ? ['tree.php'] : ['tree.php', 'lib/html.php'];
            $child = \NativeChildCoverageEvidence::load($report, $root, 'tests/Fixtures/tree-presentation-native.php', $input, $sources, $markers, $hitSources);
            if (!empty($expected['controls'])) expect(\NativeChildCoverageEvidence::verifyRejections($report, $root, 'tests/Fixtures/tree-presentation-native.php', $input, $sources, $markers, $hitSources, 'cli/refresh_csrf.php'))->toBe(count($sources) + count($markers) + 10);
            $coverage->merge($child);
        }
    } finally {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        rmdir($directory);
    }
})->with(function (): array {
    $tree = ['id' => 7, 'name' => 'Tree & alpha', 'sequence' => 1, 'sort_type' => 'TREE_ORDERING_NONE', 'enabled' => 'on'];
    $rows = ['graph_tree' => [$tree, array_replace($tree, ['id' => 8, 'name' => 'Beta', 'sequence' => 2, 'enabled' => '']),
        array_replace($tree, ['id' => 9, 'name' => 'Gamma', 'sequence' => 3])]];
    // The list, its bulk actions and order, and the settings form are Symfony routes; their tests cover them.
    $cases = ['existing unlocked editor' => [['request' => ['action' => 'edit', 'id' => 7], 'rows' => $rows], ['id' => 7, 'controls' => true,
        'attributes' => ['//span[@id="lock"]' => 1, '//span[@id="unlock"]' => 0, '//input[@id="addbranch"]' => 0, '//input[@id="lock" or @id="unlock"]' => 0],
        'text' => ['To Edit this tree, you must first lock it by pressing the Edit Tree button.']]]];
    // Opening another tree than the one last edited resets the editor's remembered selection.
    $cases['editor after another tree'] = [['request' => ['action' => 'edit', 'id' => 7], 'rows' => $rows, 'session' => ['sess_tree_id' => 8]], ['id' => 7, 'text' => ['var reset=true;']]];
    $cases['existing unlocked editor'][1]['text'][] = 'var reset=false;';
    $locked = $rows;
    $locked['graph_tree'][0]['locked'] = 1;
    $locked['graph_tree'][0]['modified_by'] = 1;
    $locked['graph_tree'][0]['locked_date'] = '2026-01-01 12:00:00';
    $cases['owned locked tree editor'] = [['request' => ['action' => 'edit', 'id' => 7], 'rows' => $locked], ['id' => 7, 'attributes' => ['//span[@id="unlock"]' => 1, '//input[@id="addbranch"]' => 1]]];
    // Another account's lock leaves the items read-only, as legacy intended but its script did not do.
    $other = $locked;
    $other['graph_tree'][0]['modified_by'] = 5;
    $cases['tree locked by another account'] = [['request' => ['action' => 'edit', 'id' => 7], 'rows' => $other], ['id' => 7,
        'attributes' => ['//span[@id="lock"]' => 1, '//input[@id="addbranch"]' => 0], 'text' => ['To edit the tree, you must first unlock it and then lock it as yourself']]];
    $branches = $rows + ['graph_tree_items' => [['id' => 21, 'graph_tree_id' => 7, 'title' => 'Branch & alpha', 'host_grouping_type' => 'HOST_GROUPING_GRAPH_TEMPLATE'],
        ['id' => 22, 'graph_tree_id' => 8, 'title' => 'Adjacent branch', 'host_grouping_type' => 'HOST_GROUPING_GRAPH_TEMPLATE']]];
    $cases['actual host grouping lookup'] = [['request' => ['action' => 'get_host_sort', 'nodeid' => 'tbranch:21'], 'rows' => $branches], ['response' => 'hsgt']];
    // A branch that does not exist names no tree, so the tree permission check refuses it before the lookup.
    $cases['missing host grouping lookup'] = [['request' => ['action' => 'get_host_sort', 'nodeid' => 'tbranch:999'], 'rows' => $branches], ['response' => 'Permission Denied']];
    $cases['persisted host grouping change'] = [['request' => ['action' => 'set_host_sort', 'nodeid' => 'tbranch:21', 'type' => 'hsdq'], 'post' => [], 'mode' => 'host-sort', 'rows' => $branches,
        'changes' => ['graph_tree_items' => [21 => ['host_grouping_type' => 'HOST_GROUPING_DATA_QUERY_INDEX']]]], ['response' => '']];
    foreach (['inherit' => 'TREE_ORDERING_INHERIT', 'manual' => 'TREE_ORDERING_NONE', 'alpha' => 'TREE_ORDERING_ALPHABETIC',
        'natural' => 'TREE_ORDERING_NATURAL', 'numeric' => 'TREE_ORDERING_NUMERIC'] as $type => $value) {
        $cases['persisted branch sort ' . $type] = [['request' => ['action' => 'set_branch_sort', 'nodeid' => 'tbranch:21', 'type' => $type], 'post' => [], 'mode' => 'branch-sort', 'rows' => $branches,
            'changes' => ['graph_tree_items' => [21 => ['sort_children_type' => $value]]]], ['response' => '']];
        $lookup = $branches;
        $lookup['graph_tree_items'][0]['sort_children_type'] = $value;
        $cases['actual branch sort lookup ' . $type] = [['request' => ['action' => 'get_branch_sort', 'nodeid' => 'tbranch:21'], 'rows' => $lookup], ['response' => $type]];
    }
    $cases['missing host grouping lookup'][1]['status'] = 403;
    // Forms and links for what moved to Symfony expire without writing; the list and a new tree redirect there.
    foreach (['actions', 'lock', 'unlock', 'sortasc', 'tree_up', 'ajax_dnd'] as $action) {
        $cases['moved ' . $action . ' request'] = [['request' => ['action' => $action, 'id' => 7], 'post' => [], 'rows' => $rows],
            ['status' => 409, 'response' => 'This Tree form has expired. Open the tree again and use its current form.']];
    }
    $cases['new tree editor'] = [['request' => ['action' => 'edit'], 'rows' => $rows], ['status' => 302, 'response' => '']];
    $cases['deleted tree editor'] = [['request' => ['action' => 'edit', 'id' => 99], 'rows' => $rows], ['status' => 302, 'response' => '']];
    $cases['tree list bookmark'] = [['request' => ['filter' => 'alpha', 'rows' => '50', 'page' => '2'], 'rows' => $rows], ['status' => 302, 'response' => '']];
    $cases['cleared tree list bookmark'] = [['request' => ['clear' => 'true', 'filter' => 'alpha'], 'rows' => $rows], ['status' => 302, 'response' => '']];
    // The item editor's own requests check the tree they name.
    $roots = $branches;
    foreach ($roots['graph_tree_items'] as &$item) $item += ['parent' => 0, 'position' => 1];
    unset($item);
    $cases['item request in a permitted tree'] = [['request' => ['action' => 'get_node', 'tree_id' => 7, 'id' => '#'], 'rows' => $roots],
        ['response' => "\t\t\t<ul>\n\t\t\t\t<li class='jstree-closed' id='tbranch:21'>Branch &amp; alpha</li>\n\t\t\t</ul>\n"]];
    $cases['item request without a tree'] = [['request' => ['action' => 'rename_node', 'tree_id' => 0, 'id' => 'tbranch:21', 'text' => 'x'], 'post' => [], 'rows' => $branches], ['status' => 403, 'response' => 'Permission Denied']];
    $cases['sort request naming no branch'] = [['request' => ['action' => 'get_branch_sort', 'nodeid' => 'thost:5'], 'rows' => $branches], ['status' => 403, 'response' => 'Permission Denied']];
    // The item editor's search boxes: a site limits both name matches, and the ID lists select only what they name.
    $inventory = $rows + ['sites' => [['id' => 1, 'name' => 'North'], ['id' => 2, 'name' => 'South']],
        'host' => [['id' => 31, 'site_id' => 1, 'hostname' => 'a.example', 'description' => 'core-a'],
            ['id' => 32, 'site_id' => 2, 'hostname' => 'core-b.example', 'description' => 'edge'],
            ['id' => 33, 'site_id' => 1, 'hostname' => 'c.example', 'description' => 'access']],
        'graph_local' => [['id' => 41, 'host_id' => 31], ['id' => 42, 'host_id' => 32], ['id' => 43, 'host_id' => 33]],
        'graph_templates_graph' => [['id' => 51, 'local_graph_id' => 41, 'title_cache' => 'Traffic core-a'],
            ['id' => 52, 'local_graph_id' => 42, 'title_cache' => 'Traffic edge'], ['id' => 53, 'local_graph_id' => 43, 'title_cache' => 'Traffic access']]];
    $settings = ['autocomplete_rows' => '30'];
    $cases['device search within a site'] = [['request' => ['action' => 'hosts', 'filter' => 'core', 'site_id' => '1'], 'rows' => $inventory, 'settings' => $settings],
        ['response' => "<ul><li id='thost:31' data-jstree='{ \"type\" : \"device\"}'>core-a (a.example)</li></ul>\n", 'device_total' => 1]];
    $cases['graph search within a site'] = [['request' => ['action' => 'graphs', 'site_id' => '1'], 'rows' => $inventory, 'settings' => $settings],
        ['response' => "<ul><li id='tgraph:43' data-jstree='{ \"type\": \"graph\" }'>Traffic access</li></ul><ul><li id='tgraph:41' data-jstree='{ \"type\": \"graph\" }'>Traffic core-a</li></ul>"]];
    $cases['graph search for devices'] = [['request' => ['action' => 'graphs', 'host_id' => '32,33'], 'rows' => $inventory, 'settings' => $settings],
        ['response' => "<ul><li id='tgraph:43' data-jstree='{ \"type\": \"graph\" }'>Traffic access</li></ul><ul><li id='tgraph:42' data-jstree='{ \"type\": \"graph\" }'>Traffic edge</li></ul>"]];
    return $cases;
});
