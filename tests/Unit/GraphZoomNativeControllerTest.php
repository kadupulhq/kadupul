<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\GraphZoomNativeController;

use DOMDocument;
use DOMXPath;
use GraphZoomNativeHarness;

require_once __DIR__ . '/../Helpers/GraphZoomNativeHarness.php';

test('missing stored data redirects before any output', function (array $scenario): void {
    $result = GraphZoomNativeHarness::run($scenario);
    expect($result['headers'][0])->toContain(' 302 ')
        ->and($result['headers'])->toContain('Location: graph_view.php')
        ->and($result['html'])->toBe('')
        ->and($result['session']['sess_messages']['graph_no_data'])->toBe(array('message' => 'This Graph has no stored data to zoom into.', 'level' => 3))
        ->and($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
})->with('missing data');

dataset('missing data', function (): array {
    return array('no profile' => array(array('no_profile' => true)), 'unassociated selected RRA' => array(array('request' => array('rra_id' => '12'))), 'removed default row' => array(array('deleted_rra' => true)));
});

test('native zoom uses the ordered stored rra and its causal time window', function (string $requested, int $expected, int $timespan): void {
    $result = GraphZoomNativeHarness::run(array('request' => array('rra_id' => $requested)));
    expect($result['headers'][0])->toContain(' 200 ')
        ->and($result['html'])->toContain('NATIVE_PAGE_HEADER')
        ->toContain('NATIVE_PAGE_FOOTER');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_messages', $result['session']);
    expect($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($document);
    $wrapper = $xpath->query('//div[@id="wrapper_4"]')->item(0);
    expect($wrapper->getAttribute('rra_id'))->toBe((string) $expected)
        ->and($wrapper->getAttribute('graph_id'))->toBe('4');
    $start = (int) $xpath->query('//input[@id="graph_start"]')->item(0)->getAttribute('value');
    expect($start + $timespan)->toBeGreaterThanOrEqual($result['before'])
        ->and($start + $timespan)->toBeLessThanOrEqual($result['after']);
    $fetches = array_values(array_filter($result['queries'], fn($query) => str_starts_with($query[0], 'SELECT dspr.id')));
    expect($fetches)->toHaveCount(1)
        ->and($fetches[0][1])->toBe(array($expected));
    $associations = array_values(array_filter($result['queries'], fn($query) => str_starts_with($query[0], 'SELECT DISTINCT')));
    expect($associations)->toHaveCount(1)
        ->and($associations[0][0])->toContain('ORDER BY dspr.steps');
})->with('selections');

dataset('selections', function (): array {
    return array(array('all', 5, 3000), array('0', 5, 3000), array('', 5, 3000), array('5', 5, 3000), array('7', 7, 360000));
});
