<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The shared library helpers bind or encode the values they place into SQL,
 * HTML and script output. Each scenario runs the shipped library files in a
 * child process (tests/Fixtures/shared-helper-binding-native.php) against a
 * recording database stand-in, so the queries and markup the helpers produce
 * are the evidence, and the child's line coverage is merged into this run.
 */

/**
 * @return array{queries: list<string>, out: array<string, mixed>}
 */
function shared_helper_binding_run(object $test, string $scenario): array
{
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/shared-helper-binding-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);

    $coverage = method_exists($test, 'getTestResultObject') ? $test->getTestResultObject()->getCodeCoverage() : null;
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("SHARED_HELPER_BINDING_TEST_COVERAGE",true);'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }

    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'display_errors=stderr', '-r', $prelude . 'require ' . var_export($root . '/tests/Fixtures/shared-helper-binding-native.php', true) . ';', $root, $scenario),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $root
        );
        expect(is_resource($process))->toBeTrue();
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout);

        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize((string) file_get_contents($reports[0])));
        }

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        expect($decoded)->toBeArray()->toHaveKeys(array('queries', 'out'));

        return $decoded;
    } finally {
        foreach (glob($dir . '/*') ?: array() as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}

test('the allowed-object helpers group the caller filter before the permission terms', function () {
    $result = shared_helper_binding_run($this, 'allowed');
    $raw = 'a.x = 1 OR b.y = 2';
    $filtered = array_values(array_filter($result['queries'], static fn(string $sql): bool => str_contains($sql, $raw)));

    // Graphs, aggregates, templates, devices, sites, site devices, trees and branches.
    expect(count($filtered))->toBeGreaterThanOrEqual(10);
    foreach ($filtered as $sql) {
        // Every appearance of the filter sits inside its own parentheses.
        expect(substr_count($sql, '(' . $raw . ')'))->toBe(substr_count($sql, $raw), $sql);
    }

    $items = array_values(array_filter($result['queries'], static fn(string $sql): bool => str_contains($sql, 'data_local AS dl')));
    expect($items)->toHaveCount(1)
        ->and($items[0])->toContain("WHERE dl.id > 0 AND (name_cache LIKE '%cpu%' OR data_source_name LIKE '%cpu%')");
});

test('identifiers and field names reach the SNMP cache and data source queries as bound or cast values', function () {
    $result = shared_helper_binding_run($this, 'identifiers');
    [$withQuery, $withoutQuery] = $result['out']['prepared'];

    expect($withQuery[0])->toContain('host_id = ?')->toContain('field_name = ?')->toContain('snmp_query_id = ?')
        ->and($withQuery[0])->not->toContain('1=1')
        ->and($withQuery[1])->toBe(array(5, "x' OR '1'='1", '9 OR 1=1'))
        ->and($withoutQuery[0])->not->toContain('snmp_query_id')
        ->and($withoutQuery[1])->toBe(array(5, 'ifIndex'))
        // Non-numeric entries become 0 and no text from them reaches the list.
        ->and($result['queries'])->toContain('DELETE FROM poller_item WHERE local_data_id IN (5, 7, 0)');
});

test('SNMP error and system text from a device is encoded in the device status output', function () {
    $out = shared_helper_binding_run($this, 'device-ping')['out'];

    expect($out['session'])->toContain('Session SNMP error - &lt;b&gt;session&lt;/b&gt;')
        ->and($out['system'])->toContain('System SNMP error - &lt;b&gt;system&lt;/b&gt;')
        ->and($out['host'])->toContain('Host SNMP error - &lt;b&gt;host&lt;/b&gt;')
        ->and($out['complete'])->toContain('<strong>Hostname:</strong> &lt;i&gt;.1.3.6.1.2.1.1.5.0&lt;/i&gt;')
        ->and($out['complete'])->toContain('<strong>Contact:</strong> &lt;i&gt;.1.3.6.1.2.1.1.4.0&lt;/i&gt;');
    foreach ($out as $html) {
        expect($html)->not->toContain('<b>')->not->toContain('<i>');
    }
});

test('split text is encoded segment by segment', function () {
    $out = shared_helper_binding_run($this, 'html')['out'];

    expect($out['short'])->toBe('&lt;b&gt;short&lt;/b&gt;')
        ->and($out['long'])->toContain('<br>')->toContain('&lt;i&gt;x&lt;/i&gt;')->not->toContain('<i>');
});

test('a JSON validation failure logs the value and request through the redaction helpers', function () {
    $out = shared_helper_binding_run($this, 'validate-json')['out'];
    $result = $out;

    expect($result['logged'])->toContain('Variable:login_password')
        ->and($result['logged'])->toContain('Value:[REDACTED]')
        ->and($result['logged'])->toContain('admin')
        ->and(substr_count($result['logged'], 'do-not-log'))->toBe(0)
        ->and(json_decode($result['response'], true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('500');
});

test('the report branch list casts the tree id before it joins the filter', function () {
    $result = shared_helper_binding_run($this, 'report-branches');

    $branchQueries = array_values(array_filter($result['queries'], static fn(string $sql): bool => str_contains($sql, 'gt.id=5')));
    expect($branchQueries)->not->toBeEmpty();
    foreach ($branchQueries as $sql) {
        expect($sql)->toContain('(gt.id=5)')->not->toContain('OR 1=1');
    }
    expect($result['out']['select'])->toContain('<select id="branch_id">');
});

test('the new graph form keeps only a validated return target', function () {
    $saved = shared_helper_binding_run($this, 'new-graphs-return')['out']['saved'];

    // No target, a local page, and an external address that falls back to the form's own page.
    expect($saved)->toBe(array('', 'graphs.php', 'graphs_new.php'));
});

test('tree pages encode stored and session values for their markup and script contexts', function () {
    $out = shared_helper_binding_run($this, 'tree')['out'];
    // Script-context JSON keeps tag, ampersand and quote characters as hex escapes.
    $hex = static fn(string $text): string => strtr($text, array('<' => '\\u003C', '>' => '\\u003E', "'" => '\\u0027', '/' => '\\/'));

    expect($out['branch'])->toContain('-dq-4-a+b%26c-uid-')->toContain('hgd=dqi:4:a%20b%26c')
        ->and($out['trees'])->toContain('var nodes = ["tree_anchor-1' . $hex('<b>') . '_anchor","tbranch-3"];')
        ->and($out['pane'])->toContain("id='date1' size='18' value='&quot;&gt;&lt;b&gt;d1&lt;/b&gt;'")
        ->toContain("id='date2' size='18' value='&apos;&gt;&lt;i&gt;d2&lt;/i&gt;'")
        ->toContain('var navBar = "' . $hex("<div id='navBar' class='navBar'><b>nav</b></div>") . '";')
        ->toContain('-> &lt;b&gt;eth0&lt;/b&gt;')
        ->not->toContain('<b>eth0</b>');
});

test('graph creation passes on only the values the creation form offers', function () {
    $out = shared_helper_binding_run($this, 'create-save')['out'];
    $expected = array(
        'graph_template' => array('title' => 'Kept'),
        'graph_template_item' => array('3' => array('color_id' => '5')),
        'data_template' => array('4' => array('name' => 'Kept')),
        'data_template_item' => array('5' => array('data_source_name' => 'ds')),
        'custom_data' => array('4' => array('8' => 'value')),
    );

    expect($out['direct'])->toBe($expected)
        ->and($out['not_array'])->toBe(array())
        ->and($out['offered'])->toBe(array($expected))
        // One call for the template form and one for the data query form.
        ->and($out['sg_calls'])->toBe(2);
});
