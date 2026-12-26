<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\VdefRouteLink;

use Kadupul\Kernel;

test('fixed route encodes malicious filter and escapes label', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $twig = $kernel->getContainer()->get('test.service_container')->get('twig');
        $payload = 'javascript:alert(1)" onclick="alert(2)<script>x</script>';
        $html = $twig->createTemplate('<a href="{{ path("graph_vdefs", {filter: value}) }}">{{ value }}</a>')->render(['value' => $payload]);
        $document = new \DOMDocument();
        expect(@$document->loadHTML($html))->toBeTrue();
        $link = $document->getElementsByTagName('a')->item(0);
        expect($link)->not->toBeNull()
            ->and($link->getAttribute('href'))->toStartWith('/graph-definitions/vdefs')
            ->and($link->hasAttribute('onclick'))->toBeFalse()
            ->and($document->getElementsByTagName('script')->length)->toBe(0);
        parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
        expect($query['filter'])->toBe($payload);
    } finally {
        $kernel->shutdown();
    }
});
