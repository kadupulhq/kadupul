<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Helpers/PhpSource.php';
require_once __DIR__ . '/../../../Helpers/PestCodeCoverageCompatibility.php';
require_once __DIR__ . '/../../../Helpers/GraphDataRemovalCoverageRegistration.php';

abstract class GraphDataRemovalNativeFixture extends TestCase
{
    use PestCodeCoverageCompatibility;

    protected static bool $evidenceChecked = false;

    protected function runCascade(array $scenario): array
    {
        $scenario += array('operation' => 'graph-data-removal', 'config' => array('graph_auth_method' => 1));
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/graph-data-removal-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) throw new RuntimeException('Cannot create native evidence directory.');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $json = json_encode($scenario, JSON_THROW_ON_ERROR);
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/auth-policy-native.php', $json, $directory);
        if ($coverage !== null) $command[] = 'coverage';
        try {
            ['out' => $output, 'err' => $error, 'status' => $status] = test_php_run($command);
            self::assertSame(0, $status, $error . $output);
            self::assertSame('', $error);
            if ($coverage !== null) {
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                $child = NativeChildCoverageEvidence::load(
                    $reports[0],
                    $root,
                    'tests/Fixtures/auth-policy-native.php',
                    $json,
                    GraphDataRemovalCoverageRegistration::SOURCES,
                    GraphDataRemovalCoverageRegistration::MARKERS,
                    GraphDataRemovalCoverageRegistration::HITS
                );
                if (!self::$evidenceChecked) {
                    self::assertSame(49, NativeChildCoverageEvidence::verifyRejections(
                        $reports[0],
                        $root,
                        'tests/Fixtures/auth-policy-native.php',
                        $json,
                        GraphDataRemovalCoverageRegistration::SOURCES,
                        GraphDataRemovalCoverageRegistration::MARKERS,
                        GraphDataRemovalCoverageRegistration::HITS,
                        'lib/rrd.php'
                    ));
                    self::$evidenceChecked = true;
                }
                $coverage->merge($child);
            }
            return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['result'];
        } finally {
            foreach (glob($directory . '/*') as $file) unlink($file);
            rmdir($directory);
        }
    }

    public static function admitted(): iterable
    {
        yield 'graph only' => [array('resource' => 'graph','mode' => 1), [201,202,203], [300,301,302,303], [601,602], ['graphs_remove','snmp-graphs','graphs_action_bottom']];
        yield 'graph with source' => [array('resource' => 'graph','mode' => 2), [201,202,203], [301,302,303], [601,602], ['data_source_remove','graphs_remove','snmp-graphs','graphs_action_bottom']];
        yield 'source only' => [array('resource' => 'data','mode' => 1), [200,201,202,203], [301,302,303], [600,601,602], ['data_source_remove','snmp-data','data_source_action_bottom']];
        yield 'source and items' => [array('resource' => 'data','mode' => 2), [200,201,202,203], [301,302,303], [601,602], ['graph_items_remove','data_source_remove','snmp-data','data_source_action_bottom']];
        yield 'source and graphs' => [array('resource' => 'data','mode' => 3), [201,202,203], [301,302,303], [601,602], ['graphs_remove','data_source_remove','snmp-data','data_source_action_bottom']];
        yield 'host zero source' => [array('resource' => 'data','mode' => 1,'ids' => [302]), [200,201,202,203], [300,301,303], [600,601,602], ['data_source_remove','snmp-data','data_source_action_bottom']];
        yield 'duplicate source selection' => [array('resource' => 'data','mode' => 1,'ids' => [300,300]), [200,201,202,203], [301,302,303], [600,601,602], ['data_source_remove','snmp-data','data_source_action_bottom']];
    }

    public static function denied(): iterable
    {
        foreach ([false,true] as $confirm) {
            if (!$confirm) {
                yield 'graph foreign source' => [array('resource' => 'graph','mode' => 2,'denied_source' => true)];
                foreach ([2,3] as $mode) yield 'source foreign graph ' . $mode => [array('resource' => 'data','mode' => $mode,'denied_graph' => true)];
            }
            yield 'mixed source selection ' . (int) $confirm => [array('resource' => 'data','mode' => 1,'ids' => [300,301],'confirm' => $confirm)];
            yield 'aggregate parent graph only ' . (int) $confirm => [array('resource' => 'graph','mode' => 1,'aggregate' => true,'denied_aggregate' => true,'confirm' => $confirm)];
        }
        yield 'graph cascade missing source realm' => [array('resource' => 'graph','mode' => 2,'granted_realms' => [5])];
        yield 'source cascade missing graph realm' => [array('resource' => 'data','mode' => 2,'granted_realms' => [3])];
        foreach ([0,-1,'1e2','1.5',[],null,999] as $id) yield 'invalid id ' . json_encode($id) => [array('resource' => 'data','mode' => 1,'ids' => [300,$id])];
        foreach ([0,4,'1e0',[],null] as $mode) yield 'invalid mode ' . json_encode($mode) => [array('resource' => 'data','mode' => $mode)];
    }

    public static function hookChanges(): iterable
    {
        foreach ([['resource' => 'data','mode' => 2,'hook' => 'graph_items_remove'],['resource' => 'data','mode' => 3,'hook' => 'graphs_remove'],['resource' => 'graph','mode' => 2,'hook' => 'data_source_remove']] as $case) {
            $hook = $case['hook'];
            unset($case['hook']);
            foreach (['revoke_hook','link_hook','owner_hook'] as $change) yield $hook . ' ' . $change => [$case + [$change => $hook], $hook];
        }
    }

    public static function statementFailures(): iterable
    {
        yield ['graph',1,'DELETE FROM graph_local'];
        yield ['graph',2,'DELETE FROM data_local'];
        yield ['data',2,'DELETE FROM data_source_stats_yearly'];
        yield ['data',3,'DELETE FROM data_local'];
    }
}

pest()->extend(GraphDataRemovalNativeFixture::class);

dataset('admitted', GraphDataRemovalNativeFixture::admitted(...));

dataset('denied', GraphDataRemovalNativeFixture::denied(...));

dataset('hook changes', GraphDataRemovalNativeFixture::hookChanges(...));

dataset('statement failures', GraphDataRemovalNativeFixture::statementFailures(...));

test('admitted controller modes retain their mutation and hook contracts', function (array $scenario, array $graphs, array $sources, array $items, array $hooks): void {
    $state = $this->runCascade($scenario);
    expect($state['messages'])->toBe(array());
    expect($state['graphs'])->toBe($graphs);
    expect($state['sources'])->toBe($sources);
    expect($state['items'])->toBe($items);
    expect(array_column($state['hooks'], 0))->toBe($hooks);
    expect($state['protected_queries'])->toBe(array());
    expect($state['transaction'])->toBeFalse();
})->with('admitted');

test('denied whole selection stops before protected reads hooks and writes', function (array $scenario): void {
    $state = $this->runCascade($scenario);
    expect($state['graphs'])->toBe([200,201,202,203]);
    expect($state['sources'])->toBe([300,301,302,303]);
    expect($state['items'])->toBe([600,601,602]);
    expect($state['hooks'])->toBe(array());
    expect($state['writes'])->toBe(array());
    expect($state['reads'])->toBe(array());
    expect($state['protected_queries'])->toBe(array());
    expect($state['remote_calls'])->toBe(array());
    expect($state['messages'])->toHaveCount(1);
    self::assertStringNotContainsString('secret', $state['html']);
})->with('denied');

test('hook scope changes roll back local work before further mutations', function (array $scenario, string $hook): void {
    $state = $this->runCascade($scenario);
    expect($state['graphs'])->toBe([200,201,202,203]);
    expect($state['sources'])->toBe([300,301,302,303]);
    expect($state['items'])->toBe([600,601,602]);
    self::assertContains($hook, array_column($state['hooks'], 0));
    self::assertNotContains('data_source_action_bottom', array_column($state['hooks'], 0));
    self::assertNotContains('graphs_action_bottom', array_column($state['hooks'], 0));
    expect($state['messages'])->toHaveCount(1);
})->with('hook changes');

test('local failure preserves caller owned transaction and child state', function (string $resource, int $mode, string $statement): void {
    $state = $this->runCascade(['resource' => $resource,'mode' => $mode,'write_failure' => $statement,'caller_transaction' => true]);
    expect($state['graphs'])->toBe([200,201,202,203]);
    expect($state['sources'])->toBe([300,301,302,303]);
    expect($state['items'])->toBe([600,601,602]);
    expect($state['caller'])->toBe(1);
    expect($state['transaction'])->toBeTrue();
    expect($state['messages'])->toHaveCount(1);
    expect($state['inputs'])->toBe([['data_template_data_id' => 400,'value' => 'owned'],['data_template_data_id' => 401,'value' => 'foreign']]);
})->with('statement failures');

test('collector handoff uses actual poller id and one connection', function (): void {
    $state = $this->runCascade(['resource' => 'data','mode' => 2,'remote' => true]);
    expect($state['remote_calls'])->toBe([[3,true]]);
    expect($state['sources'])->toBe([301,302,303]);
    expect($state['remote_sources'])->toBe([301,302,303]);
    expect($state['remote_items'])->toBe([601,602]);
    expect($state['messages'])->toBe([]);
});

test('collector failure reports partial state and does not publish success', function (): void {
    $state = $this->runCascade(['resource' => 'data','mode' => 2,'remote' => true,'remote_write_failure_at' => 2]);
    expect($state['sources'])->toBe([300,301,302,303]);
    expect($state['items'])->toBe([600,601,602]);
    expect($state['remote_items'])->toBe([601,602]);
    expect($state['messages'])->toHaveCount(1);
    expect($state['messages'][0][1])->toContain('collector changes may be partial');
    self::assertNotContains('data_source_action_bottom', array_column($state['hooks'], 0));
});

test('confirmation reads names only after full scope admission', function (): void {
    foreach (['graph','data'] as $resource) {
        $state = $this->runCascade(['resource' => $resource,'confirm' => true]);
        expect($state['messages'])->toBe([]);
        expect($state['writes'])->toBe([]);
        expect($state['html'])->toContain('selected_items');
        self::assertNotEmpty($state['protected_queries']);
    }
});

test('exclusive foreign source is denied before graph or source mutation', function (): void {
    $state = $this->runCascade(['resource' => 'graph','mode' => 2,'denied_source' => true,'remove_foreign_item' => true]);
    expect($state['graphs'])->toBe([200,201,202,203]);
    expect($state['sources'])->toBe([300,301,302,303]);
    expect($state['items'])->toBe([600,602]);
    expect($state['writes'])->toBe([]);
    expect($state['hooks'])->toBe([]);
    expect($state['messages'])->toHaveCount(1);
});

test('safe default confirmation remains reachable without adjacent permission', function (): void {
    foreach (['graph' => 'denied_source', 'data' => 'denied_graph'] as $resource => $denial) {
        $state = $this->runCascade(['resource' => $resource,'confirm' => true,$denial => true]);
        expect($state['messages'])->toBe([]);
        self::assertStringNotContainsString('foreign', $state['html']);
        $document = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($state['html']);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
        $xpath = new DOMXPath($document);
        $selected = $xpath->query('//input[@name="selected_items"]')->item(0);
        self::assertNotNull($selected);
        $ids = unserialize($selected->getAttribute('value'), ['allowed_classes' => false]);
        expect($ids)->toBe([$resource === 'graph' ? '200' : '300']);
        expect($xpath->query('//input[@name="delete_type" and (@value="2" or @value="3")]')->length)->toBe(0);
        $executed = $this->runCascade(['resource' => $resource,'ids' => $ids,'omit_mode' => true,$denial => true]);
        expect($executed['messages'])->toBe([]);
        expect($executed['graphs'])->toBe($resource === 'graph' ? [201,202,203] : [200,201,202,203]);
        expect($executed['sources'])->toBe($resource === 'data' ? [301,302,303] : [300,301,302,303]);
    }
});

test('item only choice remains reachable when aggregate parent is denied', function (): void {
    $state = $this->runCascade(['resource' => 'data','confirm' => true,'aggregate' => true,'denied_aggregate' => true]);
    expect($state['messages'])->toBe([]);
    self::assertStringNotContainsString('aggregate parent secret', $state['html']);
    $document = new DOMDocument();
    $previousErrors = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($state['html']);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
    $xpath = new DOMXPath($document);
    expect($xpath->query('//input[@name="delete_type" and @value="1" and @checked]')->length)->toBe(1);
    expect($xpath->query('//input[@name="delete_type" and @value="2"]')->length)->toBe(1);
    expect($xpath->query('//input[@name="delete_type" and @value="3"]')->length)->toBe(0);
    $executed = $this->runCascade(['resource' => 'data','mode' => 2,'aggregate' => true,'denied_aggregate' => true]);
    expect($executed['messages'])->toBe([]);
    expect($executed['graphs'])->toBe([200,201,202,203]);
    expect($executed['items'])->toBe([601,602]);
});

test('maximum supported selection uses bounded queries and one removal hook', function (): void {
    $small = $this->runCascade(['resource' => 'data','mode' => 1,'batch_size' => 1000]);
    $large = $this->runCascade(['resource' => 'data','mode' => 1,'batch_size' => 10000]);
    expect($large['messages'])->toBe([]);
    expect($large['sources'])->toBe([300,301,302,303]);
    expect(count(array_filter($large['hooks'], static fn($hook) => $hook[0] === 'data_source_remove')))->toBe(1);
    self::assertLessThanOrEqual($small['native_queries'] + 500, $large['native_queries']);
    self::assertLessThan(750, $large['native_queries']);
});

test('dependency ceiling refuses oversized materialization before titles hooks or writes', function (): void {
    $admitted = $this->runCascade(['resource' => 'data','mode' => 2,'dependent_items' => 9999]);
    $small = $this->runCascade(['resource' => 'data','mode' => 2,'dependent_items' => 999]);
    expect($admitted['messages'])->toBe([]);
    expect($admitted['items'])->toBe([601,602]);
    expect($admitted['native_queries'])->toBe($small['native_queries']);
    $denied = $this->runCascade(['resource' => 'data','mode' => 2,'dependent_items' => 10000]);
    expect($denied['messages'])->toHaveCount(1);
    expect($denied['messages'][0][1])->toContain('Select fewer records');
    expect($denied['hooks'])->toBe([]);
    expect($denied['writes'])->toBe([]);
    expect($denied['protected_queries'])->toBe([]);
    expect($denied['sources'])->toBe([300,301,302,303]);
    expect($denied['items'])->toHaveCount(10003);
    self::assertLessThan(30, $denied['native_queries']);
    $preview = $this->runCascade(['resource' => 'data','confirm' => true,'dependent_items' => 10000]);
    expect($preview['messages'])->toBe([]);
    self::assertStringNotContainsString('name=\'delete_type\'', $preview['html']);
    expect($preview['html'])->toContain('selected_items');
    expect($preview['writes'])->toBe([]);
});

test('configured schema case equivalence follows actual engine mode', function (): void {
    foreach ([1,2] as $mode) {
        $state = $this->runCascade(['resource' => 'graph','configured_schema' => 'AUTH','schema_case_mode' => $mode]);
        expect($state['messages'])->toBe([]);
        expect($state['graphs'])->toBe([201,202,203]);
    }
    foreach ([['configured_schema' => 'AUTH','schema_case_mode' => 0],
        ['configured_schema' => 'other','schema_case_mode' => 2],
        ['configured_schema' => 'AUTH','schema_case_mode' => 'invalid'],
        ['configured_schema' => 'AUTH','schema_case_mode' => 2,'schema_metadata_failure' => true]] as $case) {
        $state = $this->runCascade(['resource' => 'graph'] + $case);
        expect($state['graphs'])->toBe([200,201,202,203]);
        expect($state['hooks'])->toBe([]);
        expect($state['writes'])->toBe([]);
        expect($state['messages'])->toHaveCount(1);
    }
});
