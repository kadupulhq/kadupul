<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Security\Auth\RealtimeButtonGate;

use DOMDocument;
use DOMXPath;
use GraphZoomNativeHarness;

require_once dirname(__DIR__, 3) . '/Helpers/GraphZoomNativeHarness.php';

test('rendered realtime buttons respect both realms and setting', function (): void {
    foreach (array('', 'on') as $enabled) {
        foreach (array(false, true) as $realtimeRealm) {
            foreach (array(false, true) as $utilityRealm) {
                $realms = array();
                if ($realtimeRealm) {
                    $realms[] = 25;
                }
                if ($utilityRealm) {
                    $realms[] = 27;
                }
                $result = GraphZoomNativeHarness::run(array(
                    'request' => array('action' => 'view'),
                    'realtime_enabled' => $enabled,
                    'realms' => $realms,
                ));
                expect($result['headers'][0])->toContain(' 200 ')
                    ->and($result['html'])->toContain("rra_id='5'")
                    ->toContain("rra_id='7'")
                    ->and($result['stderr'])->not->toMatch('/PHP (Warning|Fatal error|Notice):/');
                $document = new DOMDocument();
                $previous = libxml_use_internal_errors(true);
                try {
                    expect($document->loadHTML($result['html']))->toBeTrue();
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
                $xpath = new DOMXPath($document);
                $buttons = $xpath->query('//a[img[@title="Click to view just this Graph in Real-time"]]');
                expect($buttons)->toHaveCount($enabled === 'on' && $realtimeRealm && $utilityRealm ? 2 : 0);
                foreach ($buttons as $button) {
                    // The prefix is the installation's configured url_path, which this harness does
                    // not set; tests/Symfony/GraphDisplayRouteTest.php covers it. Here the link must
                    // be a path on this host to the realtime page of this graph.
                    expect($button->getAttribute('href'))->toMatch('~\A/(?:[^/?#\\\\]+/)*graph_realtime\.php\?top=0&left=0&local_graph_id=4\z~D')
                        ->and($button->getAttribute('target'))->toBe('popup_4')
                        ->and($result['html'])->toContain('window.open(this.href, this.target,');
                }
            }
        }
    }
});
