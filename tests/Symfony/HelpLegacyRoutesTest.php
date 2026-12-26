<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\HelpLegacyRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\HelpTopics;
use Kadupul\Platform\Application\Port\PageErrorReports;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// help.php's JSON lookup and error report through the firewall, which admits guest sessions here.

beforeEach(function (): void {
    $this->viewer = null;
    $this->located = [];
    $this->reported = [];
    $this->fails = false;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->viewer = new Actor(3, 'guest');
    $viewer = $this->createMock(ViewerAccess::class);
    $viewer->method('viewer')->willReturnCallback(fn(): ?Actor => $this->viewer);
    $container->set(ViewerAccess::class, $viewer);
    $topics = $this->createMock(HelpTopics::class);
    $topics->method('locate')->willReturnCallback(function (string $page): ?string {
        $this->located[] = $page;
        return $page === 'Graphs.html' ? '/cacti/docs/Graphs.html' : null;
    });
    $container->set(HelpTopics::class, $topics);
    $reports = $this->createMock(PageErrorReports::class);
    $reports->method('report')->willReturnCallback(function (Actor $actor, string $page, int $status): void {
        if ($this->fails) {
            throw new \RuntimeException('mail relay 10.0.0.5 refused');
        }
        $this->reported[] = [$actor->id, $page, $status];
    });
    $container->set(PageErrorReports::class, $reports);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('without a viewer nothing is located or reported', function (): void {
    $this->viewer = null;
    foreach (['/help/legacy?page=Graphs.html', '/help/legacy?page=x.php&error=500', '/help/legacy'] as $path) {
        expect(get($path)->getStatusCode())->toBe(401, $path);
    }
    expect([$this->located, $this->reported])->toBe([[], []]);
});

test('page lookup keeps the legacy envelope', function (): void {
    $found = get('/help/legacy?page=../../Graphs.html');
    expect($found->getStatusCode())->toBe(200)
        ->and($found->headers->get('Content-Type'))->toBe('application/json')
        ->and(json_decode((string) $found->getContent(), true))->toBe(['status' => 'Success', 'location' => '/cacti/docs/Graphs.html']);
    $missing = json_decode((string) get('/help/legacy?page=' . rawurlencode('<b>"Nope.html'))->getContent(), true);
    expect($missing)->toBe(['status' => 'Not Reachable', 'message' => "The document page ' b  Nope.html' could not be reached locally."])
        ->and($this->located)->toBe(['Graphs.html', ' b  Nope.html'])
        ->and(get('/help/legacy?page[]=x')->getStatusCode())->toBe(400)
        ->and(get('/help/legacy')->headers->get('Location'))->toBe('/help');
});

test('error reports carry the viewer and validated status', function (): void {
    expect(get('/help/legacy?page=' . rawurlencode('graphs.php?action=view') . '&error=500')->getStatusCode())->toBe(200)
        ->and(get('/help/legacy?page=x.php&error=')->getStatusCode())->toBe(200);
    foreach (['page=x.php&error=5x', 'page=x.php&error[]=1', 'error=500', 'page[]=x&error=1', 'page=' . str_repeat('a', 16385) . '&error=1'] as $query) {
        expect(get('/help/legacy?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->reported)->toBe([[3, 'graphs.php?action=view', 500], [3, 'x.php', 0]])
        ->and($this->kernel->handle(Request::create('/help/legacy', 'POST', ['page' => 'x.php', 'error' => '1']))->getStatusCode())->toBe(405);
    $this->fails = true;
    $failed = get('/help/legacy?page=x.php&error=1');
    expect($failed->getStatusCode())->toBe(502)
        ->and((string) $failed->getContent())->not->toContain('10.0.0.5');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}
