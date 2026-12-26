<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\GraphInvalidLocalGraphId;

use GraphZoomNativeHarness;

require_once __DIR__ . '/../Helpers/GraphZoomNativeHarness.php';

test('missing joined graph row redirects before rendering', function (): void {
    $result = GraphZoomNativeHarness::run(array('request' => array('action' => 'view'), 'missing_graph_row' => true));
    expect($result['headers'][0])->toContain(' 302 ')
        ->and($result['headers'])->toContain('Location: graph_view.php')
        ->and($result['html'])->toBe('')
        ->and($result['session']['sess_messages']['graph_not_found'])->toBe(array('message' => 'The Graph you requested does not exist.', 'level' => 3))
        ->and($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
});

test('unknown graph keeps the existing inline error and footer', function (): void {
    $result = GraphZoomNativeHarness::run(array('request' => array('action' => 'view', 'local_graph_id' => 999)));
    expect($result['headers'][0])->toContain(' 200 ')
        ->and($result['html'])->toContain('GRAPH DOES NOT EXIST')
        ->toContain('NATIVE_PAGE_HEADER')
        ->toContain('NATIVE_PAGE_FOOTER')
        ->not->toContain('graphWrapper')
        ->and($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
});

test('valid graph view renders both stored rras', function (): void {
    $result = GraphZoomNativeHarness::run(array('request' => array('action' => 'view')));
    expect($result['headers'][0])->toContain(' 200 ')
        ->and($result['html'])->toContain("rra_id='5'")
        ->toContain("rra_id='7'");
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_messages', $result['session']);
    expect($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
});
