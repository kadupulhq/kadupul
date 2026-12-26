<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ExternalLinkViewRoutes;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// link.php's pages through the firewall and the per-link realm voter (10000 plus the link ID).

beforeEach(function (): void {
    $this->viewer = null;
    $this->realms = [10007];
    $this->found = [];
    $this->blocked = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $preferences = new \PDO('sqlite::memory:');
    $preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($preferences);
    $container->set(DatabaseConnection::class, $database);
    $this->viewer = new Actor(3, 'guest');
    $this->links = [
        7 => new ExternalLink(7, 1, 'Status <b>', 'status.php', 'TAB', '', true, 30),
        8 => new ExternalLink(8, 2, 'Wiki', 'https://wiki.example.org/a?b=1&c="2"', 'CONSOLE', 'Docs', false, 0),
        9 => new ExternalLink(9, 3, 'Broken', 'http://exa mple', 'FRONT', '', true, 0),
    ];
    $viewer = $this->createMock(ViewerAccess::class);
    $viewer->method('viewer')->willReturnCallback(fn(): ?Actor => $this->viewer);
    $container->set(ViewerAccess::class, $viewer);
    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === 3 && in_array($realm, $this->realms, true));
    $container->set(RealmAccessChecker::class, $realms);
    $pages = $this->createMock(ExternalLinkPages::class);
    $pages->method('find')->willReturnCallback(function (int $id): ?ExternalLink {
        $this->found[] = $id;
        return $this->links[$id] ?? null;
    });
    $pages->method('reportBlockedUrl')->willReturnCallback(function (ExternalLink $link): void {
        $this->blocked[] = $link->id;
    });
    $container->set(ExternalLinkPages::class, $pages);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => '/kadupul/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('the link realm is checked before the link is read', function (): void {
    $this->viewer = null;
    expect(get('/links/7/view')->getStatusCode())->toBe(401)
        ->and(get('/links/view/legacy?id=7')->getStatusCode())->toBe(401);
    $this->viewer = new Actor(3, 'guest');
    expect(get('/links/8/view')->getStatusCode())->toBe(403)
        ->and(get('/links/404/view')->getStatusCode())->toBe(403)
        ->and($this->found)->toBe([])
        ->and(get('/links/7/view')->getStatusCode())->toBe(302)
        ->and($this->found)->toBe([7]);
});

test('content files stay on the native renderer', function (): void {
    $response = get('/links/7/view');
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/kadupul/link.php?id=7')
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
});

test('urls open in a sandboxed frame or are blocked', function (): void {
    $this->realms = [10008, 10009];
    $frame = (string) get('/links/8/view')->getContent();
    expect($frame)->toContain('<iframe id="content" src="https://wiki.example.org/a?b=1&amp;c=&quot;2&quot;" title="Wiki" sandbox="allow-scripts allow-popups allow-forms"></iframe>')
        ->not->toContain('http-equiv="refresh"');
    $blocked = get('/links/9/view');
    expect($blocked->getStatusCode())->toBe(422)
        ->and((string) $blocked->getContent())->not->toContain('<iframe')
        ->and((string) $blocked->getContent())->toContain("External Link ID &#039;9&#039; with Title &#039;Broken&#039; attempted to inject an invalid URL and was blocked!")
        ->and($this->blocked)->toBe([9]);
    $this->realms = [10010];
    expect(get('/links/10/view')->getStatusCode())->toBe(404);
});

test('legacy links navigate to the link page', function (): void {
    expect(get('/links/view/legacy?id=7&header=false')->headers->get('Location'))->toBe('/links/7/view');
    foreach (['', '?id=0', '?id=x', '?id[]=7', '?id=7&header[]=x', '?id=123456789'] as $query) {
        expect(get('/links/view/legacy' . $query)->getStatusCode())->toBe(404, $query);
    }
    expect($this->kernel->handle(Request::create('/links/view/legacy?id=7', 'POST'))->getStatusCode())->toBe(405)
        ->and($this->found)->toBe([]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}
