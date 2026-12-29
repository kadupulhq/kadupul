<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\AutomationModuleNative;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('native replacement fails closed or preserves exact results', function (array $scenario, array $expected, string $diagnostic): void {
    $state = runNative($scenario + array('mode' => 'helper'));
    expect($state['result'])->toBe($expected);
    if ($diagnostic !== '') {
        expect($state['log'])->toContain('AUTOM8 WARNING:')
            ->toContain($diagnostic)
            ->toContain(json_encode($scenario['search'], JSON_INVALID_UTF8_SUBSTITUTE));
    } else {
        expect($state['log'])->not->toContain('WARNING:');
    }
    expect($state['nodes'])->toHaveCount(2);
})->with('replacements');

dataset('replacements', function (): array {
    $cases = array(
        'case insensitive' => array(array('search' => 'host-[0-9]+', 'replace' => 'Device', 'target' => 'HOST-17'), array('Device'), ''),
        'delimiter' => array(array('search' => 'sensor~[0-9]+', 'replace' => 'disk', 'target' => 'sensor~3'), array('disk'), ''),
        'rare delimiter' => array(array('search' => '^[~#%!@;`=/_]+$', 'replace' => 'matched', 'target' => '~#%!@;`=/_'), array('matched'), ''),
        'no delimiter' => array(array('search' => '^[~#%!@;`=/_' . chr(127) . ']+$', 'replace' => 'x', 'target' => 'y'), array(), 'no available delimiter'),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), array(), 'Internal error'),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'matched', 'target' => str_repeat('a', 255) . '!'), array(), 'Backtrack limit exhausted'),
        'split empty segments' => array(array('search' => '^host$', 'replace' => 'A\\n\\nB\\n', 'target' => 'host'), array('A', 'B'), ''),
        'nonmatching' => array(array('search' => '^other$', 'replace' => 'x', 'target' => 'host'), array('host'), ''),
        'slash' => array(array('search' => 'eth(\\d+)/(\\d+)', 'replace' => 'Port$1-$2', 'target' => 'eth12/5'), array('Port12-5'), ''),
    );
    return array_intersect_key($cases, array_flip(array('case insensitive','split empty segments','nonmatching')));
});

test('native tree handoff creates only complete nested headers', function (array $scenario, array $titles): void {
    $state = runNative($scenario + array('mode' => 'handoff', 'repeat' => true));
    expect($state['nodes'][0]['title'])->toBe('Parent')
        ->and($state['nodes'][1]['title'])->toBe('Unrelated')
        ->and((int) $state['nodes'][1]['graph_tree_id'])->toBe(9)
        ->and(array_column(array_slice($state['nodes'], 2), 'title'))->toBe($titles);
    $parent = 77;
    foreach (array_slice($state['nodes'], 2) as $node) {
        expect((int) $node['parent'])->toBe($parent)
            ->and((int) $node['graph_tree_id'])->toBe(8);
        $parent = (int) $node['id'];
    }
    expect((int) $state['result'])->toBe($parent);
    if (!$titles) {
        expect($state['log'])->toContain('AUTOM8 WARNING:');
    }
})->with('handoffs');

dataset('handoffs', function (): array {
    $cases = array(
        'nested' => array(array('search' => '^host$', 'replace' => 'A\\nB', 'target' => 'host'), array('A', 'B')),
        'slash' => array(array('search' => 'eth(\\d+)/(\\d+)', 'replace' => 'Port$1-$2', 'target' => 'eth12/5'), array('Port12-5')),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), array()),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'x', 'target' => str_repeat('a', 255) . '!'), array()),
    );
    return array_intersect_key($cases, array_flip(array('nested')));
});

test('native preview renders complete replacement or empty cell', function (array $scenario, string $expected): void {
    $state = runNative($scenario + array('mode' => 'preview'));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//select[@id="rows"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('10')
        ->and($xpath->query('//select[@id="rows"]/option[@value="-1"]')->item(0)->textContent)->toBe('Default')
        ->and($xpath->query('//label[@for="rows"]')->length)->toBe(1)
        ->and($xpath->query('//select[@id="host_template_id"]/option[@value="-1"]')->item(0)->textContent)->toBe('Any')
        ->and($xpath->query('//select[@id="host_template_id"]/option[@value="0"]')->item(0)->textContent)->toBe('None')
        ->and($xpath->query('//select[@id="host_template_id"]/option[@value="9"]')->item(0)->textContent)->toBe('Fixture template')
        ->and($xpath->query('//select[@id="host_template_id"]/option[@value="10"]')->item(0)->textContent)->toBe('|host_description| <b>routers</b>')
        ->and($state['html'])->toContain('|host_description| &lt;b&gt;routers&lt;/b&gt;');
    $statuses = array('-1' => 'Any', '-3' => 'Enabled', '-2' => 'Disabled', '-4' => 'Not Up', '3' => 'Up', '1' => 'Down', '2' => 'Recovering', '0' => 'Unknown');
    foreach ($statuses as $value => $label) {
        expect($xpath->query('//select[@id="host_status"]/option[@value="' . $value . '"]')->item(0)->textContent)->toBe($label);
    }

    $cells = $xpath->query('//tr[@id="line7"]/td');
    expect($cells)->toHaveCount(6)
        ->and($cells->item(5)->textContent)->toBe($expected);
    if ($expected !== '') {
        expect($state['html'])->toContain('A<br>---&nbsp;B');
    }
    expect($state['html'])->not->toContain('Warning:')
        ->not->toContain('Fatal error:')
        ->and($state['nodes'])->toHaveCount(2);
})->with('previews');

dataset('previews', function (): array {
    $cases = array(
        'nested' => array(array('search' => '^host$', 'replace' => 'A\\nB', 'target' => 'host'), "A---\xc2\xa0B"),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), ''),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'x', 'target' => str_repeat('a', 255) . '!'), ''),
    );
    return array_intersect_key($cases, array_flip(array('nested')));
});

test('native eligibility requires all mandatory template inputs', function (string $case, bool $expected): void {
    $state = runNative(array('mode' => 'eligible', 'case' => $case));
    expect($state['result'])->toBe($expected)
        ->and(array_filter($state['calls'], static fn($call) => str_contains($call[0], 'FROM graph_templates_graph') && $call[1] === array(9)))->not->toBeEmpty();
})->with('eligibility');

dataset('eligibility', function (): array {
    return array('complete' => array('complete', true), 'graph required' => array('graph', false), 'data required' => array('data', false), 'input required' => array('input', false), 'optional input' => array('optional', true));
});

test('native leaf change prunes only incompatible fields for selected rule', function (int $leaf, array $expected): void {
    $state = runNative(array('mode' => 'leaf', 'leaf' => $leaf));
    expect(array_map('intval', $state['contracts']['items']))->toBe($expected);
    // Graph rule 8's criteria (items 5 and 6) share the id and must survive.
    expect(array_map('intval', $state['contracts']['matches']))->toBe(array_merge($expected, array(5, 6)))
        ->and((int) $state['contracts']['rules'][0]['leaf_type'])->toBe($leaf)
        ->and((int) $state['contracts']['rules'][1]['leaf_type'])->toBe(2);
})->with('leaves');

dataset('leaves', function (): array {
    return array('device' => array(3, array(3, 4)), 'unchanged' => array(2, array(1, 2, 3, 4)), 'graph' => array(1, array(1, 2, 3, 4)));
});

test('native scheduler honours manual and future times', function (array $scenario, bool $expected): void {
    $state = runNative($scenario + array('mode' => 'schedule'));
    expect($state['result'])->toBe($expected);
    if ($expected && $scenario['type'] === 2) {
        // Production persists UTC timestamps to minute precision. Anchor the
        // window to execution, before subprocess coverage/report cleanup.
        $next = new DateTimeImmutable($state['contracts']['next_start'], new DateTimeZone('UTC'));
        $earliest = intdiv($state['contracts']['observed_before'], 60) * 60;
        $latest = intdiv($state['contracts']['observed_after'] + 86400, 60) * 60;
        expect($next->getTimestamp())->toBeGreaterThanOrEqual($earliest)
            ->and($next->getTimestamp())->toBeLessThanOrEqual($latest);
    }
    expect((int) $state['contracts']['id'])->toBe(8);
})->with('schedules');

dataset('schedules', function (): array {
    $cases = array();
    foreach (array(1, 2, 3, 4, 5) as $type) {
        foreach (array(false, true) as $future) {
            foreach (array(false, true) as $next) {
                $cases[$type . '-' . (int) $future . '-' . (int) $next] = array(array('type' => $type, 'future' => $future, 'next' => $next), $type !== 1 && !$future);
            }
        }
    }
    return $cases;
});

test('native node caller preserves ownership and reuses existing node', function (string $kind, bool $reject): void {
    $state = runNative(array('mode' => 'node', 'kind' => $kind, 'reject' => $reject));
    expect($state['contracts']['save'])->toHaveCount(1);
    $args = $state['contracts']['save'][0];
    expect($args[1])->toBe(8)
        ->and($args[3])->toBe(77)
        ->and($args[array('host' => 6, 'site' => 7, 'graph' => 5)[$kind]])->toBe(7)
        ->and($args[10])->toBeFalse();
    if ($reject) {
        expect($state['result'])->toBe(0)
            ->and($state['nodes'])->toHaveCount(2)
            ->and($state['log'])->toContain('Not Added');
    } else {
        expect($state['contracts']['repeat'])->toBe($state['result'])
            ->and($state['nodes'])->toHaveCount(3)
            ->and($state['log'])->toContain('Added');
    }
})->with('node kinds');

dataset('node kinds', function (): array {
    return array(array('host', false), array('site', false), array('graph', false), array('host', true), array('site', true), array('graph', true));
});

test('native device caller passes defaults and removes only acknowledged queue entry', function (array $scenario, string $description): void {
    $state = runNative($scenario + array('mode' => 'device'));
    $args = $state['contracts']['device_save'];
    expect($args)->toHaveCount(29)
        ->and($args[2])->toBe($description)
        ->and($args[3])->toBe('192.0.2.7')
        ->and($args[1])->toBe(9)
        ->and($args[22])->toBe($scenario['overrides'] ? 20 : 10)
        ->and($args[24])->toBe($scenario['overrides'] ? 3 : 1)
        ->and($args[25])->toBe($scenario['overrides'] ? 4 : 2)
        ->and($state['result'])->toBe($scenario['reject'] ? 0 : 17);
    expect($state['contracts']['queued'])->toBe($scenario['reject'] ? array('192.0.2.7', '192.0.2.8') : array('192.0.2.8'));
})->with('devices');

dataset('devices', function (): array {
    return array(array(array('name' => 'System', 'hostname' => 'dns', 'overrides' => false, 'reject' => false), 'System'), array(array('name' => '', 'hostname' => 'dns', 'overrides' => true, 'reject' => false), 'dns'), array(array('name' => '', 'hostname' => '', 'overrides' => false, 'reject' => true), '192.0.2.7'));
});

test('native snmp credential fallback preserves status and closes successful session', function (string $case, bool $expected): void {
    $state = runNative(array('mode' => 'snmp', 'case' => $case));
    expect($state['result'])->toBe($expected)
        ->and($state['contracts']['device']['snmp_status'])->toBe($expected ? 3 : 1);
    if ($expected) {
        expect($state['contracts']['closed'])->toBeTrue()
            ->and($state['contracts']['device']['snmp_sysObjectID'])->toBe('.1.3.6.1.4.1.9')
            ->and($state['contracts']['device']['snmp_sysName'])->toBe('Fixture system')
            ->and($state['contracts']['device']['snmp_sysUptime'])->toBe('42')
            ->and((int) $state['contracts']['device']['snmp_version'])->toBe($case === 'fallback' ? 3 : 2);
    }
})->with('snmp cases');

dataset('snmp cases', function (): array {
    return array(array('valid', true), array('fallback', true), array('unknown', false), array('session-failed', false), array('empty', false));
});

test('native data query creates only missing graphs for selected device', function (string $case): void {
    $state = runNative(array('mode' => 'dq', 'case' => $case));
    if ($case === 'missing') {
        expect($state['result'])->toBeFalse()
            ->and($state['log'])->toContain('not found for the Device');
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('created', $state['contracts']);
    } else {
        expect($state['contracts']['created'])->toHaveCount(1)
            ->and(array_slice($state['contracts']['created'][0], 0, 2))->toBe(array(9, 7))
            ->and($state['contracts']['created'][0][2]['snmp_index'])->toBe('2');
        if ($case === 'created') {
            expect($state['contracts']['pushed'])->toBe(array(array(7, 201)))
                ->and($state['log'])->toContain('Graph Added');
        } else {
            \PHPUnit\Framework\Assert::assertArrayNotHasKey('pushed', $state['contracts']);
            expect($state['result'])->toBeFalse()
                ->and($state['log'])->not->toContain('Graph Added');
        }
    }
})->with('graph queries');

dataset('graph queries', function (): array {
    return array(array('created'), array('rejected'), array('empty'), array('missing'));
});

test('native object preview retains row filter and reports unavailable query', function (): void {
    $state = runNative(array('mode' => 'objects'));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//select[@id="orows"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('10')
        ->and($xpath->query('//select[@id="orows"]/option[@value="-1"]')->item(0)->textContent)->toBe('Default')
        ->and($xpath->query('//label[@for="orows"]')->length)->toBe(1)
        ->and($xpath->query('//label[@for="filter"]')->item(0)->textContent)->toBe('Search')
        ->and($state['html'])->toContain('Error in data query')
        ->not->toContain('Warning:');
});

test('native rule editor offers fields for each rule type', function (int $type, int $leaf, string $title): void {
    $state = runNative(array('mode' => 'edit', 'type' => $type, 'leaf' => $leaf));
    expect($state['html'])->toContain($title)
        ->toContain('form_automation_global_item_edit')
        ->not->toContain('Warning:');
    if ($type === 2) {
        expect($state['html'])->toContain('ifName');
    }
})->with('editors');

dataset('editors', function (): array {
    return array(array(1, 3, 'Device Match Rule'), array(2, 3, 'Create Graph Rule'), array(3, 3, 'Device Match Rule'), array(3, 2, 'Graph Match Rule'), array(4, 3, 'Create Tree Rule (Device)'), array(4, 2, 'Create Tree Rule (Graph)'));
});

test('native matching list preserves selected rows and object identity', function (string $kind): void {
    $state = runNative(array('mode' => 'matches', 'kind' => $kind));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $xpath = new DOMXPath($document);
    $select = $kind === 'graph' ? 'rows' : 'rowsd';
    expect($xpath->query('//label[@for="' . $select . '"]')->length)->toBe(1);
    $refresh = $kind === 'graph' ? 'refresh' : 'refreshd';
    $form = $kind === 'graph' ? 'form_graphs' : 'form_automation_host';
    $clear = $kind === 'graph' ? 'clear' : 'cleard';
    expect($xpath->query('//form[@id="' . $form . '"]//input[@id="' . $refresh . '" and @type="submit"]')->length)->toBe(1)
        ->and($xpath->query('//input[@id="' . $clear . '"]')->length)->toBe(1)
        ->and($state['html'])->toContain("$('#" . $form . "').on('submit'")
        ->toContain("$('#" . $clear . "').on('click'");

    expect($xpath->query('//select[@id="' . $select . '"]/option[@selected]')->item(0)->getAttribute('value'))->toBe($kind === 'graph' ? '10' : '20')
        ->and($xpath->query('//select[@id="' . $select . '"]/option[@value="-1"]')->item(0)->textContent)->toBe('Default');
    if ($kind === 'host') {
        expect($xpath->query('//select[@id="host_template_id"]/option[@value="-1"]')->item(0)->textContent)->toBe('Any')
            ->and($xpath->query('//select[@id="host_template_id"]/option[@value="0"]')->item(0)->textContent)->toBe('None')
            ->and($xpath->query('//select[@id="host_template_id"]/option[@value="9"]')->item(0)->textContent)->toBe('Fixture template')
            ->and($xpath->query('//select[@id="host_template_id"]/option[@value="10"]')->item(0)->textContent)->toBe('|host_description| <b>routers</b>')
            ->and($state['html'])->toContain('|host_description| &lt;b&gt;routers&lt;/b&gt;');
        $statuses = array('-1' => 'Any', '-3' => 'Enabled', '-2' => 'Disabled', '-4' => 'Not Up', '3' => 'Up', '1' => 'Down', '2' => 'Recovering', '0' => 'Unknown');
        foreach ($statuses as $value => $label) {
            expect($xpath->query('//select[@id="host_status"]/option[@value="' . $value . '"]')->item(0)->textContent)->toBe($label);
        }

    }
    expect($xpath->query('//tr[@id="line' . ($kind === 'graph' ? '100' : '7') . '"]')->length)->toBe(1)
        ->and($state['html'])->toContain($kind === 'graph' ? 'Fixture title' : 'Fixture template')
        ->not->toContain('Warning:');
})->with('matching lists');

dataset('matching lists', function (): array {
    return array(array('host'), array('graph'));
});

test('database template remains selected', function (string $mode): void {
    $state = runNative(array('mode' => $mode, 'kind' => 'host', 'host_template_id' => 9, 'search' => '^host$', 'replace' => 'A\\nB', 'target' => 'host'));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $xpath = new DOMXPath($document);
    foreach (array('host_template_id', 'host_status', $mode === 'matches' ? 'filterd' : 'filter') as $control) {
        expect($xpath->query('//label[@for="' . $control . '"]')->length)->toBe(1)
            ->and($xpath->query('//*[@id="' . $control . '"]')->length)->toBe(1)
            ->and($xpath->query('//*[@id="' . $control . '"]')->item(0)->getAttribute('aria-label'))->toBe(array('host_template_id' => 'Type', 'host_status' => 'Status', 'filterd' => 'Search', 'filter' => 'Search')[$control]);
    }
    expect($xpath->query('//select[@id="host_template_id"]/option[@selected]')->length)->toBe(1)
        ->and($xpath->query('//select[@id="host_template_id"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('9')
        ->and($xpath->query('//select[@id="host_template_id"]/option[@selected]')->item(0)->textContent)->toBe('Fixture template');
})->with('template render paths');

test('search value remains text and has an accessible name', function (string $mode): void {
    $payload = "'\"/><script>alert(1)</script>` &lt;tag&gt;";
    $state = runNative(array('mode' => $mode, 'kind' => 'host', 'filter_value' => $payload, 'search' => '^host$', 'replace' => 'A', 'target' => 'host'));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $xpath = new DOMXPath($document);
    $id = $mode === 'matches' ? 'filterd' : 'filter';
    $input = $xpath->query('//input[@id="' . $id . '"]')->item(0);
    expect($input)->not->toBeNull()
        ->and($input->getAttribute('aria-label'))->toBe('Search')
        ->and($input->getAttribute('value'))->toBe("'\"/><script>alert(1)</script>` <tag>")
        ->and($xpath->query('//script[contains(text(),"alert(1)")]')->length)->toBe(0)
        ->and($xpath->query('//label[@for="' . $id . '"]')->length)->toBe(1);
})->with('template render paths');

dataset('template render paths', function (): array {
    return array(array('matches'), array('preview'));
});

function runNative(array $scenario): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/native-profile-deletion-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    try {
        $fixture = 'automation-module-native.php';
        $command = array(PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'pcov.directory=/', '-d', 'error_reporting=24575', '-d', 'display_errors=stderr', $root . '/tests/Fixtures/' . $fixture, json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = $directory;
        }
        $environment = getenv();
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory, $environment);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)
            ->and($stderr)->toBe('')
            ->and($stdout)->toBe('');
        $state = json_decode(file_get_contents($directory . '/result.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
        return $state;
    } finally {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
