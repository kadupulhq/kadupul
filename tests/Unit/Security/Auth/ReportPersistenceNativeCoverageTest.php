<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Security\Auth\ReportPersistenceNativeCoverage;

use DOMDocument;
use DOMXPath;
use NativeChildCoverageEvidence;

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';
require_once dirname(__DIR__, 3) . '/Helpers/NativeChildCoverageEvidence.php';

test('device expansion uses real template permissions and natural graph ordering', function (): void {
    $state = runReport(array('operation' => 'expand-device', 'regexp' => '^Traffic', 'format' => false));
    expect(renderedGraphs($state['result']))->toBe(array(201, 200))
        ->and($state['result'])->toContain('Router &lt;one&gt;')
        ->toContain('font-size: 10pt')
        ->and(array_column($state['items'], 'id'))->toBe(array(70, 71, 80));
});

test('empty and denied expansions cannot render graphs', function (array $scenario): void {
    $state = runReport($scenario);
    expect(renderedGraphs($state['result'] ?? ''))->toBe(array())
        ->and(array_column($state['items'], 'id'))->toBe(array(70, 71, 80));
})->with('empty expansion cases');

dataset('empty expansion cases', function (): array {
    return array(
        'missing device' => array(array('operation' => 'expand-device', 'device' => 999)),
        'denied template' => array(array('operation' => 'expand-device', 'template' => 7)),
        'all templates denied' => array(array('operation' => 'expand-device', 'template' => -1, 'deny_all' => true)),
        'empty tree identity' => array(array('operation' => 'expand-tree', 'tree' => 0)),
        'empty branch' => array(array('operation' => 'expand-tree', 'branch' => 6)),
        'denied host leaf' => array(array('operation' => 'expand-tree', 'branch' => 7)),
        'denied nested graph' => array(array('operation' => 'expand-tree', 'branch' => 4, 'nested' => true, 'deny_all' => true)),
        'nonquery host grouping with no matching graphs' => array(array('operation' => 'expand-tree', 'branch' => 2, 'cascade' => 'on', 'grouping' => 2, 'regexp' => '^Absent')),
    );
});

test('nested branch expansion uses its actual child graph and escaped titles', function (): void {
    $state = runReport(array('operation' => 'expand-branch', 'branch' => 4));
    expect(renderedGraphs($state['result']))->toBe(array(210))
        ->and($state['result'])->toContain('Nested &lt;branch&gt;')
        ->not->toContain('Traffic');
});

test('all device templates retain allowed graphs and exclude denied template', function (): void {
    $state = runReport(array('operation' => 'expand-device', 'template' => -1));
    expect(renderedGraphs($state['result']))->toBe(array(210, 201, 200));
});

test('tree leaves preserve configured host and graph positions', function (): void {
    $state = runReport(array('operation' => 'expand-tree', 'regexp' => '^Traffic', 'format' => false));
    // Host leaf expands its two permitted graphs; the distinct explicit
    // graph leaf then includes graph200 again at its configured position.
    expect(renderedGraphs($state['result']))->toBe(array(200, 201, 200))
        ->and($state['result'])->toContain('Root &lt;branch&gt;')
        ->not->toContain('Denied host');
});

test('host template cascade uses natural order and root graphs use escaped tree name', function (): void {
    $host = runReport(array('operation' => 'expand-tree', 'branch' => 2, 'cascade' => 'on'));
    expect(renderedGraphs($host['result']))->toBe(array(210, 201, 200));
    $root = runReport(array('operation' => 'expand-tree', 'branch' => 0));
    expect(renderedGraphs($root['result']))->toBe(array(200))
        ->and($root['result'])->toContain('Tree: Network &lt;tree&gt;');
});

function renderedGraphs(string $html): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML('<html><body><table>' . $html . '</table></body></html>'))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $ids = array();
    foreach ($document->getElementsByTagName('img') as $image) {
        parse_str((string) parse_url($image->getAttribute('src'), PHP_URL_QUERY), $query);
        $ids[] = (int) $query['local_graph_id'];
        expect($query['graph_theme'])->toBe('classic')
            ->and($query['graph_end'])->toBeGreaterThan($query['graph_start']);
    }
    return $ids;
}

test('rejected graph insert cannot claim the live action succeeded', function (): void {
    $state = runReport(array('operation' => 'add-graph', 'reject_write' => true));
    expect(array_column($state['items'], 'id'))->toBe(array(70, 71, 80))
        ->and($state['result'])->toBeFalse();
});

test('missing graph returns normal failure without reading missing fields', function (): void {
    $state = runReport(array('operation' => 'add-graph', 'graph' => 999));
    expect($state['result'])->toBeFalse()
        ->and(array_column($state['items'], 'id'))->toBe(array(70, 71, 80))
        ->and($state['messages'])->toContain('reports_graph_not_found');
});

test('legacy tab and item links post the page token', function (): void {
    $rendered = runReport(array('operation' => 'legacy-item-links'))['rendered'];
    expect($rendered)->not->toContain('csrfMagic')
        ->not->toContain('__csrf_magic')
        ->toContain('{action:"send", id:7, tab:"items", _csrf_token:csrfToken}');
    // First, middle and last rows: down only, both arrows, up only; each row has its remove link.
    foreach (array(70 => array('item_movedown'), 71 => array('item_movedown', 'item_moveup'), 72 => array('item_moveup')) as $item => $moves) {
        foreach (array_merge($moves, array('item_remove')) as $action) {
            expect(substr_count($rendered, "{action:'" . $action . "', item_id:" . $item . ', id:7, _csrf_token:csrfToken}'))->toBe(1, $action . ' ' . $item);
        }
    }
    expect(substr_count($rendered, "action:'item_movedown'"))->toBe(2)
        ->and(substr_count($rendered, "action:'item_moveup'"))->toBe(2)
        ->and($rendered)->toContain('Third &lt;note&gt;');
});

test('legacy prepare lists only the actual current users reports', function (): void {
    $state = runReport(array('operation' => 'legacy-prepare'));
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML('<table>' . $state['rendered'] . '</table>'))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $options = (new DOMXPath($document))->query('//select[@name="reports_id"]/option');
    expect($options->length)->toBe(1)
        ->and($options[0]->getAttribute('value'))->toBe('7')
        ->and($options[0]->textContent)->toBe('Weekly network');
    $other = runReport(array('operation' => 'legacy-prepare', 'user' => 55));
    expect($other['rendered'])->not->toContain('Weekly network')
        ->not->toContain('Other owner');
});

test('legacy graph execution persists selected order and skips duplicate', function (): void {
    $state = runReport(array('operation' => 'legacy-execute', 'graphs' => array(201, 200, 200)));
    expect(array_column(array_slice($state['items'], 3), 'local_graph_id'))->toBe(array(201, 200))
        ->and(array_column(array_slice($state['items'], 3), 'sequence'))->toBe(array(3, 4))
        ->and(array_column(array_slice($state['items'], 3), 'host_id'))->toBe(array(0, 100))
        ->and(array_column(array_slice($state['items'], 3), 'host_template_id'))->toBe(array(0, 3))
        ->and(array_column(array_slice($state['items'], 3), 'report_id'))->toBe(array(7, 7))
        ->and($state['message_details'][0][0])->toContain('Skipped Report Graph Item');
});

test('legacy graph execution reports actual failed writes without success', function (): void {
    $state = runReport(array('operation' => 'legacy-execute', 'reject_write' => true));
    expect(array_column($state['items'], 'id'))->toBe(array(70, 71, 80))
        ->and($state['message_details'][0][0])->toContain('Failed Adding Report Graph Item')
        ->not->toContain('Created Report Graph Item');
});

test('legacy empty selections and unrelated actions preserve rows and return contracts', function (): void {
    foreach (array(array('operation' => 'legacy-execute', 'graphs' => array()), array('operation' => 'legacy-execute', 'action' => 'cancel')) as $scenario) {
        $state = runReport($scenario);
        expect(array_column($state['items'], 'id'))->toBe(array(70, 71, 80))
            ->and($state['messages'])->toBe(array())
            ->and($state['result'])->toBe($scenario['action'] ?? null);
    }
    $state = runReport(array('operation' => 'legacy-prepare', 'action' => 'cancel'));
    expect($state['result']['drp_action'])->toBe('cancel')
        ->and($state['rendered'])->toBe('');
});

test('adding report items respects actual sql ownership', function (array $scenario, bool $accepted, int $itemType): void {
    $state = runReport($scenario);
    expect($state['result'])->toBe($accepted)
        ->and($state['items'])->toHaveCount($accepted ? 4 : 3)
        ->and($state['reports'][1])->toBe(array('id' => 8, 'user_id' => 99, 'name' => 'Other owner', 'enabled' => 'on'));
    if ($accepted) {
        $item = $state['items'][3];
        expect($item['report_id'])->toBe(7)
            ->and($item['item_type'])->toBe($itemType)
            ->and($item['host_id'])->toBe(100)
            ->and($item['host_template_id'])->toBe(3)
            ->and($item['timespan'])->toBe(4)
            ->and($item['align'])->toBe(2)
            ->and($item['sequence'])->toBe(3);
    } else {
        expect($state['messages'])->toContain('reports_not_owner');
    }
})->with('add cases');

dataset('add cases', function (): array {
    return array(
        'owner device' => array(array('operation' => 'add-device'), true, 5),
        'owner graph' => array(array('operation' => 'add-graph'), true, 1),
        'other user device rejected' => array(array('operation' => 'add-device', 'user' => 55), false, 5),
        'other user graph rejected' => array(array('operation' => 'add-graph', 'user' => 55), false, 1),
        'report realm grants device management' => array(array('operation' => 'add-device', 'user' => 55, 'realm' => 21), true, 5),
        'admin realm grants graph management' => array(array('operation' => 'add-graph', 'user' => 55, 'realm' => 1), true, 1),
        'enabled report group grants management' => array(array('operation' => 'add-device', 'user' => 55, 'group' => 'on'), true, 5),
        'disabled report group rejected' => array(array('operation' => 'add-device', 'user' => 55, 'group' => ''), false, 5),
    );
});

test('duplicate device and graph requests do not create extra rows', function (): void {
    $device = runReport(array('operation' => 'duplicate-device'));
    expect($device['result'])->toBeFalse()
        ->and($device['items'])->toHaveCount(4)
        ->and($device['messages'])->toContain('reports_no_add_device_100')
        ->and(array_column($device['message_details'], 0))->toContain('Device &#039;Router &lt;one&gt;&#039; successfully added to Report.')
        ->and(array_column($device['message_details'], 0))->toContain('Device &#039;Router &lt;one&gt;&#039; not added to Report as it already exists on report.');
    $graph = runReport(array('operation' => 'duplicate-graph'));
    expect($graph['result'])->toBeTrue()
        ->and($graph['items'])->toHaveCount(4);
});

test('unknown device is rejected without writing', function (): void {
    $state = runReport(array('operation' => 'add-device', 'devices' => array(999)));
    expect($state['result'])->toBeFalse()
        ->and($state['items'])->toHaveCount(3)
        ->and($state['messages'])->toContain('reports_device_not_found');
});

test('report copy retains items and belongs to current user disabled', function (): void {
    $state = runReport(array('operation' => 'copy-report', 'user' => 55));
    expect($state['reports'][2])->toBe(array('id' => 9, 'user_id' => 55, 'name' => 'Copy of Weekly network', 'enabled' => ''))
        ->and($state['items'])->toHaveCount(5);
    foreach (array(0 => 3, 1 => 4) as $source => $copy) {
        $original = $state['items'][$source];
        $duplicated = $state['items'][$copy];
        unset($original['id'], $original['report_id'], $duplicated['id'], $duplicated['report_id']);
        expect($duplicated)->toBe($original)
            ->and($state['items'][$copy]['report_id'])->toBe(9);
    }
});

test('reordering cannot write outside the authorized report', function (int $user, bool $accepted): void {
    $state = runReport(array('operation' => 'reorder', 'user' => $user));
    expect(array_column($state['items'], 'sequence'))->toBe($accepted ? array(2, 1, 1) : array(1, 2, 1))
        ->and(array_column($state['items'], 'report_id'))->toBe(array(7, 7, 8));
})->with('reorder cases');

dataset('reorder cases', function (): array {
    return array('owner' => array(42, true), 'other user' => array(55, false));
});

test('removal uses the persisted parent owner', function (array $scenario, array $remaining): void {
    $state = runReport(array_merge(array('operation' => 'remove'), $scenario));
    expect(array_column($state['items'], 'id'))->toBe($remaining);
})->with('remove cases');

dataset('remove cases', function (): array {
    return array(
        'owned item' => array(array(), array(71, 80)),
        'foreign parent' => array(array('item' => 80), array(70, 71, 80)),
        'missing item' => array(array('item' => 999), array(70, 71, 80)),
        'other user' => array(array('user' => 55), array(70, 71, 80)),
        'report admin' => array(array('user' => 55, 'realm' => 21, 'item' => 80), array(70, 71)),
    );
});

function runReport(array $scenario): array
{
    $root = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir() . '/report-persistence-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/report-persistence-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
    if ($coverage !== null) {
        $command[] = 'coverage';
    }
    try {
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)
            ->and($stderr)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $sources = array('tests/Unit/Security/Auth/ReportPersistenceNativeCoverageTest.php', 'composer.lock', 'tests/composer.lock', 'tests/Fixtures/report-persistence-native.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
                'lib/auth.php', 'lib/reports.php', 'lib/html_reports.php', 'include/global_constants.php', 'include/global_arrays.php', 'include/global_languages.php', 'lib/time.php', 'lib/html.php', 'lib/html_form.php', 'lib/data_query.php', 'lib/sort.php', 'lib/html_tree.php', 'lib/html_utility.php',
                'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
            $arguments = array($reports[0], $root, 'tests/Fixtures/report-persistence-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $sources, array('report-persisted-state-readback'), array('lib/reports.php'));
            $measured = NativeChildCoverageEvidence::load(...$arguments);
            static $verifiedOmissions = false;
            if (!$verifiedOmissions) {
                expect(NativeChildCoverageEvidence::verifyRejections(...array_merge($arguments, array('lib/boost.php'))))->toBe(count($sources) + 11);
                $verifiedOmissions = true;
            }
            $coverage->merge($measured);
        }
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        foreach (glob($directory . '/*') as $report) {
            unlink($report);
        }
        rmdir($directory);
    }
}
