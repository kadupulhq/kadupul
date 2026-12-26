<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\HtmlRendererNativeCoverage;

use DOMDocument;
use DOMXPath;
use NativeChildCoverageEvidence;

require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';
require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

test('actual filters keep ordered options selection and entities', function (array $case, string $selector, array $values, string $selected): void {
    $state = render($case);
    $xpath = document($state['html']);
    $options = $xpath->query('//select[@id="' . $selector . '"]/option');
    expect(array_map(static fn($option) => $option->getAttribute('value'), iterator_to_array($options)))->toBe($values)
        ->and($xpath->query('//select[@id="' . $selector . '"]/option[@selected]')->item(0)?->getAttribute('value') ?? '')->toBe($selected);
    if ($selector === 'host_id' && in_array('1', $values, true)) {
        expect($xpath->query('//option[@value="1"]')->item(0)->textContent)->toBe('Alpha & Beta');
    }
    if ($selector === 'site_id' && in_array('1', $values, true)) {
        expect($xpath->query('//option[@value="1"]')->item(0)->textContent)->toBe('Site & One');
    }
    expect($xpath->query('//script'))->toHaveCount(0)
        ->and($state['queries'])->not->toBeEmpty();
})->with('filter cases');

dataset('filter cases', function (): array {
    return array(
        array(array('kind' => 'host', 'selected' => 1), 'host_id', array('-1', '0', '1', '3', '2'), '1'),
        array(array('kind' => 'host', 'request' => array('host_id' => 2)), 'host_id', array('-1', '0', '1', '3', '2'), '2'),
        array(array('kind' => 'host', 'selected' => 0, 'noany' => true), 'host_id', array('0', '1', '3', '2'), '0'),
        array(array('kind' => 'host', 'nonone' => true, 'where' => 'WHERE id=99'), 'host_id', array('-1'), '-1'),
        array(array('kind' => 'site', 'selected' => 1), 'site_id', array('-1', '0', '2', '1'), '1'),
        array(array('kind' => 'site', 'request' => array('site_id' => 2)), 'site_id', array('-1', '0', '2', '1'), '2'),
        array(array('kind' => 'site', 'selected' => 0, 'noany' => true), 'site_id', array('0', '2', '1'), '0'),
        array(array('kind' => 'site', 'nonone' => true, 'where' => 'WHERE id=99'), 'site_id', array('-1'), '-1'),
        array(array('kind' => 'location', 'selected' => 'Rack & West'), 'location', array('-1', '0', 'East', 'Rack & West'), 'Rack & West'),
        array(array('kind' => 'location', 'selected' => 0, 'noany' => true), 'location', array('0', 'East', 'Rack & West'), '0'),
        array(array('kind' => 'location', 'selected' => '-1', 'nonone' => true, 'where' => 'WHERE id=99'), 'location', array('-1'), '-1'),
    );
});

test('actual autocomplete keeps database label identifier and callback', function (): void {
    $state = render(array('kind' => 'host', 'theme' => 'modern', 'selected' => 1));
    $xpath = document($state['html']);
    expect($xpath->query('//input[@id="host"]')->item(0)->getAttribute('value'))->toBe('Alpha & Beta')
        ->and($xpath->query('//input[@id="host_id"]')->item(0)->getAttribute('value'))->toBe('1')
        ->and($xpath->query('//input[@id="call_back"]')->item(0)->getAttribute('value'))->toBe('reloadDevices()')
        ->and($state['queries'][0][1])->toBe(array(1));
});

test('actual graph areas keep ordering disabled state dimensions and nonce', function (string $kind, bool $empty, int $columns): void {
    $state = render(array('kind' => $kind, 'empty' => $empty, 'columns' => $columns));
    $xpath = document($state['html']);
    expect($xpath->query('//script[@nonce]'))->toHaveCount(1);
    if ($empty) {
        expect($xpath->query('//div[contains(@class,"graphWrapper")]'))->toHaveCount(0)
            ->and($xpath->query('//em')->item(0)->textContent)->toBe('No Graphs');
    } else {
        $wrappers = $xpath->query('//div[@class="graphWrapper"]');
        expect(array_map(static fn($node) => $node->getAttribute('id'), iterator_to_array($wrappers)))->toBe(array('wrapper_11', 'wrapper_12'))
            ->and($wrappers->item(0)->getAttribute('graph_width'))->toBe($kind === 'graph' ? '300' : '120')
            ->and($wrappers->item(0)->getAttribute('graph_height'))->toBe($kind === 'graph' ? '80' : '40')
            ->and(array_map(static fn($node) => $node->getAttribute('data-disabled'), iterator_to_array($xpath->query('//td[@class="graphWrapperOuter"]'))))->toBe(array('false', 'true'))
            ->and($xpath->query('//span[@class="center"]')->item(0)->textContent)->toBe('Alpha & Beta')
            ->and($state['queries'])->toHaveCount(2)
            ->and($state['queries'][0][1])->toBe(array(11))
            ->and($state['queries'][1][1])->toBe(array(12));
    }
})->with('graph cases');

dataset('graph cases', function (): array {
    return array(array('graph', false, 2), array('graph', false, 3), array('graph', true, 0), array('thumbnail', false, 2), array('thumbnail', false, 3), array('thumbnail', true, 0));
});

test('actual drilldown keeps links and plugin tree context', function (): void {
    $state = render(array('kind' => 'drilldown', 'realms' => array(3, 10, 25, 1043)));
    $xpath = document($state['html']);
    expect($xpath->query('//a[@id="graph_11_de"]')->item(0)->getAttribute('href'))->toBe('/native/host.php?action=edit&id=1')
        ->and($xpath->query('//a[@title="Edit Graph Template"]')->item(0)->getAttribute('href'))->toBe('/native/graph_templates.php?action=template_edit&id=21')
        ->and($xpath->query('//a[@id="graph_11_realtime"]'))->toHaveCount(1);
    $spikeButtons = $xpath->query('//button[@id="graph_11_sk"]');
    expect($spikeButtons)->toHaveCount(1);
    $spikeButton = $spikeButtons->item(0);
    expect($spikeButton->getAttribute('type'))->toBe('button')
        ->and($spikeButton->getAttribute('aria-label'))->toBe('Kill Spikes in Graphs')
        ->and($spikeButton->getAttribute('aria-haspopup'))->toBe('menu')
        ->and($spikeButton->getAttribute('aria-expanded'))->toBe('false')
        ->and($spikeButton->getAttribute('data-graph'))->toBe('11')
        ->and($state['hooks'])->toBe(array(array('native_graph_buttons', array('hook' => 'native_graph_buttons', 'local_graph_id' => 11, 'rra' => 0, 'view_type' => 'tree', 'tree_id' => 7, 'branch_id' => 8))))
        ->and($state['queries'][0][1])->toBe(array(11))
        ->and($state['queries'][1][1])->toBe(array(11));
});

test('actual box keeps request identifier and callback class', function (): void {
    $xpath = document(render(array('kind' => 'box', 'request' => array('action' => 'edit')))['html']);
    expect($xpath->query('//div[@id="native_edit1"]'))->toHaveCount(1)
        ->and($xpath->query('//a[@id="add-item"]')->item(0)->getAttribute('href'))->toBe('native.php?action=add')
        ->and($xpath->query('//a[@id="add-item"]')->item(0)->getAttribute('class'))->toContain('linkOverDark');
});

test('actual blank add labels keep translated names and link behavior', function (array $addText, string $label, string $expected): void {
    $text = $addText['single'] ?? $addText;
    $xpath = document(render(array('kind' => 'box', 'add_text' => $text, 'add_label' => $label, 'translations' => array('Add' => 'Ajouter')))['html']);
    $link = $xpath->query('//span[@class="cactiFilterAdd"]/a')->item(0);
    expect($link->getAttribute('aria-label'))->toBe($expected)
        ->and($link->parentNode->getAttribute('title'))->toBe($expected)
        ->and($link->getAttribute('href'))->toBe('native.php?action=add')
        ->and($link->getAttribute('class'))->toContain('linkOverDark')
        ->and($link->getElementsByTagName('i')->item(0)->getAttribute('aria-hidden'))->toBe('true')
        ->and($xpath->query('//script'))->toHaveCount(0);
})->with('add label cases');

dataset('add label cases', function (): array {
    $icon = array('id' => 'add-item', 'href' => 'native.php?action=add', 'callback' => true, 'class' => 'fa fa-plus');
    return array(
        array(array('single' => 'native.php?action=add'), '', 'Ajouter'),
        array(array('single' => 'native.php?action=add'), " \t\n", 'Ajouter'),
        array(array($icon + array('title' => '')), 'Create', 'Create'),
        array(array($icon + array('title' => " \t\n")), 'Create', 'Create'),
        array(array($icon), " \t\n", 'Ajouter'),
        array(array($icon + array('title' => '  Create & View  ')), '', '  Create & View  '),
    );
});

test('actual help control keeps translated name and document target', function (): void {
    $xpath = document(render(array('kind' => 'box', 'page' => 'graphs.php', 'realms' => array(28), 'translations' => array('Get Page Help' => 'Aide des graphiques')))['html']);
    $link = $xpath->query('//a[contains(@class,"helpPage")]')->item(0);
    expect($link->getAttribute('aria-label'))->toBe('Aide des graphiques')
        ->and($link->getAttribute('data-page'))->toBe('Graphs.html')
        ->and($link->getAttribute('href'))->toBe('#')
        ->and($link->getElementsByTagName('i')->item(0)->getAttribute('aria-hidden'))->toBe('true');
    $denied = document(render(array('kind' => 'box', 'page' => 'graphs.php'))['html']);
    expect($denied->query('//a[contains(@class,"helpPage")]'))->toHaveCount(0);
});

test('actual box refuses unsupported link scheme', function (): void {
    $state = render(array('kind' => 'box', 'add_text' => 'ftp://example.test/native'));
    $document = new DOMDocument();
    expect($document->loadHTML($state['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $links = (new DOMXPath($document))->query('//a[@aria-label="Add"]');
    expect($links)->toHaveCount(1)
        ->and($links->item(0)->getAttribute('href'))->toBe('#')
        ->and($state['html'])->not->toContain('ftp:');
});

test('actual tabs keep names selection and external link visibility', function (): void {
    $state = render(array('kind' => 'tabs', 'theme' => 'midwinter', 'realms' => array(8, 10001)));
    $xpath = document($state['html']);
    $tab = $xpath->query('//a[@id="tab-console"]')->item(0);
    expect($tab->getAttribute('aria-label'))->toBe('Console')
        ->and($tab->getAttribute('aria-selected'))->toBe('true')
        ->and($tab->getAttribute('href'))->toBe('/native/index.php')
        ->and($tab->getElementsByTagName('span')->item(0)->getAttribute('aria-hidden'))->toBe('true')
        ->and($xpath->query('//a[@id="menu-tab-console"]')->item(0)->getAttribute('aria-label'))->toBe('Console')
        ->and($xpath->query('//a[@id="menu-ellipsis"]')->item(0)->getAttribute('aria-label'))->toBe('Show All')
        ->and($xpath->query('//a[@id="tab-link1"]')->item(0)->getAttribute('aria-label'))->toBe('Operator & Tools')
        ->and($xpath->query('//a[@id="tab-link2"]'))->toHaveCount(0);
    expect($state['queries'])->not->toBeEmpty();
    $denied = document(render(array('kind' => 'tabs', 'theme' => 'midwinter'))['html']);
    expect($denied->query('//a[@id="tab-console" or @id="tab-link1"]'))->toHaveCount(0);
});

test('actual menu keeps named header and realm scoped children', function (): void {
    $xpath = document(render(array('kind' => 'menu', 'realms' => array(8)))['html']);
    expect($xpath->query('//li[@id="menu_console"]/a/span')->item(0)->textContent)->toBe('Console')
        ->and($xpath->query('//a[@href="/native/native.php"]')->item(0)->textContent)->toBe('Native Device');
    $denied = document(render(array('kind' => 'menu'))['html']);
    expect($denied->query('//li[@id="menu_console"]'))->toHaveCount(0);
});

test('actual page head publishes the token and loads the csrf script before jquery', function (): void {
    $html = render(array('kind' => 'head', 'theme' => 'modern'))['html'];
    $xpath = document('<html><head>' . $html . '</head></html>');
    expect($xpath->query('//meta[@name="csrf-token"]')->item(0)?->getAttribute('content'))->toBe('native-page-token&1')
        ->and($html)->toContain("content='native-page-token&amp;1'");
    // With built assets the head links each script's compiled copy, which the
    // build manifest names; compare by the source path either way.
    $manifest = dirname(__DIR__, 2) . '/public/assets/manifest.json';
    $compiled = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true, 2, JSON_THROW_ON_ERROR) : array();
    $sources = array();
    foreach ($compiled as $source => $copy) {
        $sources['/native/public' . $copy] = '/native/' . $source;
    }
    $scripts = array_map(static function ($node) use ($sources): string {
        $path = (string) parse_url($node->getAttribute('src'), PHP_URL_PATH);

        return $sources[$path] ?? $path;
    }, iterator_to_array($xpath->query('//script[@src]')));
    $csrf = array_search('/native/include/csrf.js', $scripts, true);
    $jquery = array_search('/native/include/js/jquery.js', $scripts, true);
    expect($csrf)->toBeInt(implode(', ', $scripts))
        ->and($jquery)->toBeInt();
    // csrf.js wraps XMLHttpRequest and form submission before the scripts that use them load.
    expect($csrf)->toBeLessThan($jquery);
});

test('actual headers default to current page and keep controls', function (string $kind): void {
    $xpath = document(render(array('kind' => $kind))['html']);
    expect($xpath->query('//form[@id="chk"]')->item(0)->getAttribute('action'))->toBe('native.php')
        ->and($xpath->query('//form[@id="chk"]')->item(0)->getAttribute('method'))->toBe('post')
        ->and($xpath->query('//input[@id="selectall"]')->item(0)->getAttribute('data-prefix'))->toBe('chk');
    if ($kind === 'sort') {
        expect($xpath->query('//div[@sort-column="name"]')->item(0)->getAttribute('sort-direction'))->toBe('DESC')
            ->and($xpath->query('//div[@sort-column="name"]')->item(0)->getAttribute('sort-page'))->toBe('native.php');
    } else {
        expect($xpath->query('//th')->item(0)->textContent)->toBe('Name & Value');
    }
})->with('header cases');

test('actual common head prints one encoded title unless the caller writes it', function (): void {
    $title = '</title><img src=x onerror=alert(1)> & "q"';
    $state = render(array('kind' => 'head', 'title' => $title));
    expect(substr_count($state['html'], '<title>'))->toBe(1)
        ->and($state['html'])->toContain('<title>&lt;/title&gt;&lt;img src=x onerror=alert(1)&gt; &amp; &quot;q&quot;</title>');
    $xpath = document('<html><head>' . $state['html'] . '</head></html>');
    expect($xpath->query('//title')->item(0)->textContent)->toBe($title)
        ->and($xpath->query('//img'))->toHaveCount(0)
        ->and($state['hooks'])->toBe(array(array('page_head', array())));

    $omitted = render(array('kind' => 'head', 'title' => $title, 'print_title' => false));
    expect($omitted['html'])->not->toContain('<title')
        ->toContain("<meta name='robots' content='noindex,nofollow'>")
        ->and($omitted['hooks'])->toBe(array(array('page_head', array())));
});

dataset('header cases', function (): array {
    return array(array('sort'), array('checkbox'));
});

function document(string $html): DOMXPath
{
    $document = new DOMDocument();
    expect($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET))->toBeTrue();
    return new DOMXPath($document);
}

function render(array $case): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/native-html-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/html-renderer-native.php', json_encode($case, JSON_THROW_ON_ERROR));
    if ($coverage !== null) {
        $command[] = $directory;
    }
    try {
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $root);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $errors)
            ->and($errors)->toBe('', 'Native rendering must not emit warnings');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $sources = array('config/icons.json', 'src/Platform/Contract/IconRegistry.php', 'composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'tests/Unit/HtmlRendererNativeCoverageTest.php', 'include/global_constants.php', 'lib/functions.php', 'lib/html_utility.php', 'lib/headers_secure.php', 'lib/html.php');
            $markers = array('html-rendered:' . $case['kind']);
            $child = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/html-renderer-native.php', json_encode($case, JSON_THROW_ON_ERROR), $sources, $markers, array('lib/html.php'));
            if ($case === array('kind' => 'host', 'selected' => 1)) {
                expect(NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/html-renderer-native.php', json_encode($case, JSON_THROW_ON_ERROR), $sources, $markers, array('lib/html.php'), 'lib/boost.php'))->toBe(32);
            }
            $coverage->merge($child);
        }
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
}
