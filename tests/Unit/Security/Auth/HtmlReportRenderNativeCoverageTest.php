<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Helpers/PestCodeCoverageCompatibility.php';

abstract class HtmlReportRenderNativeCoverageFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static bool $coverageEvidenceChecked = false;

    public static function filterCases(): array
    {
        return ['classic sentinels' => ['classic', false], 'classic restricted' => ['classic', true], 'autocomplete' => ['modern', false]];
    }

    public static function reportCases(): array
    {
        return ['preview' => [false], 'email' => [true]];
    }

    public static function iconCases(): array
    {
        return ['no editing realms' => [[]], 'editing realms' => [[3, 10]]];
    }

    protected function parse(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertTrue($document->loadHTML('<html><body><table>' . $html . '</table></body></html>'));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new DOMXPath($document);
    }

    protected function runRender(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/html-report-render-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/html-report-render-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory];
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr . $stdout);
            self::assertSame('', $stderr);
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/html-report-render-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/html.php', 'lib/reports.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('native-render-operation-returned', 'buffered-html-observed'), array($scenario['operation'] === 'report' ? 'lib/reports.php' : 'lib/html.php'));
                if (!self::$coverageEvidenceChecked) {
                    self::assertSame(26, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/html-report-render-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/html.php', 'lib/reports.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('native-render-operation-returned', 'buffered-html-observed'), array($scenario['operation'] === 'report' ? 'lib/reports.php' : 'lib/html.php'), 'lib/rrd.php'));
                    self::$coverageEvidenceChecked = true;
                }
                $coverage->merge($childCoverage);
            }
            return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            rmdir($directory);
        }
    }
}

pest()->extend(HtmlReportRenderNativeCoverageFixture::class);

dataset('filter cases', HtmlReportRenderNativeCoverageFixture::filterCases(...));

dataset('report cases', HtmlReportRenderNativeCoverageFixture::reportCases(...));

dataset('icon cases', HtmlReportRenderNativeCoverageFixture::iconCases(...));

test('filter options preserve selection and literal labels', function (string $theme, bool $restricted): void {
    $state = $this->runRender(['operation' => 'filters', 'theme' => $theme, 'noany' => $restricted, 'nonone' => $restricted]);
    $xpath = $this->parse($state['html']);
    expect($xpath->evaluate('string(//select[@id="site_id"]/option[@selected])'))->toBe('Site <west> & "A"');
    expect($xpath->evaluate('string(//select[@id="site_id"]/option[@selected]/@value)'))->toBe('4');
    expect($xpath->query('//select[@id="site_id"]/option')->length)->toBe($restricted ? 1 : 3);
    expect($xpath->evaluate('string(//select[@id="location"]/option[@selected])'))->toBe('Rack <west> & "A"');
    expect($xpath->query('//select[@id="location"]/option')->length)->toBe(3);
    expect($xpath->query('//script|//west|//one')->length)->toBe(0);
    if ($theme === 'classic') {
        expect($xpath->evaluate('string(//select[@id="host_id"]/option[@selected])'))->toBe('Router <one> & "two"');
        expect($xpath->evaluate('string(//select[@id="host_id"]/option[@selected]/@value)'))->toBe('100');
    } else {
        expect($xpath->evaluate('string(//input[@id="host"]/@value)'))->toBe('Router <one> & "two"');
        expect($xpath->evaluate('string(//input[@id="host_id"]/@value)'))->toBe('100');
        expect($xpath->evaluate('string(//input[@id="call_back"]/@value)'))->toBe('refresh()');
    }
})->with('filter cases');

test('checkbox header uses current route and escapes its label and tip', function (): void {
    $state = $this->runRender(['operation' => 'header']);
    $xpath = $this->parse($state['html']);
    expect($xpath->evaluate('string(//th[@title])'))->toBe('Name <literal>');
    expect($xpath->evaluate('string(//th/@title)'))->toBe('Tip "quoted"');
    expect($xpath->evaluate('string(//form/@action)'))->toBe('reports_admin.php');
    expect($xpath->evaluate('string(//form/@method)'))->toBe('post');
    expect($xpath->evaluate('string(//input[@id="selectall"]/@data-prefix)'))->toBe('chk');
    expect($xpath->query('//literal')->length)->toBe(0);
});

test('report reads only its own items in order and renders literal text', function (bool $email): void {
    $state = $this->runRender(['operation' => 'report', 'email' => $email]);
    $xpath = $this->parse($state['html']);
    expect(trim($xpath->evaluate('string(//td[@class="title"])')))->toBe('Weekly <network> & "status"');
    $texts = $xpath->query('//td[@class="text"]');
    expect($texts)->toHaveCount(2);
    expect(trim($texts[0]->textContent))->toBe('First <strong>literal</strong>');
    expect(trim($texts[1]->textContent))->toBe('Second <script>alert(1)</script> & "text"');
    expect($texts[0]->getAttribute('style'))->toContain('text-align:right');
    expect($xpath->query('//script|//strong|//network')->length)->toBe(0);
    self::assertStringNotContainsString('Foreign text', $state['html']);
    expect($state['custom'])->toBe('true');
    if ($email) {
        self::assertStringStartsWith('<body>', $state['html']);
        self::assertStringEndsWith('</body>', $state['html']);
        expect($xpath->query('//table[@class="report_table"]')[0]->hasAttribute('style'))->toBeFalse();
    } else {
        self::assertStringNotContainsString('<body>', $state['html']);
        expect($xpath->query('//table[@class="report_table"]')[0]->getAttribute('style'))->toContain('background-color:#F9F9F9');
    }
})->with('report cases');

test('graph drilldown uses actual graph association and passes tree context to hook', function (array $realms): void {
    $state = $this->runRender(['operation' => 'icons', 'realms' => $realms]);
    $xpath = $this->parse($state['html']);
    expect($xpath->query('//a[@id="graph_200_util"]')->length)->toBe(1);
    expect($xpath->query('//a[@id="graph_200_csv"]')->length)->toBe(1);
    expect($xpath->query('//a[@id="graph_200_de"]')->length)->toBe(count($realms) ? 1 : 0);
    expect($xpath->query('//a[@title="Edit Graph Template"]')->length)->toBe(count($realms) ? 1 : 0);
    if ($realms) {
        expect($xpath->evaluate('string(//a[@id="graph_200_de"]/@href)'))->toBe('/kadupul/host.php?action=edit&id=100');
        expect($xpath->evaluate('string(//a[@title="Edit Graph Template"]/@href)'))->toBe('/kadupul/graph_templates.php?action=template_edit&id=6');
    }
    expect($state['hook'])->toBe(['graph_buttons', ['hook' => 'graph_buttons', 'local_graph_id' => 200, 'rra' => 0, 'view_type' => 'tree', 'tree_id' => 3, 'branch_id' => 9]]);
})->with('icon cases');
