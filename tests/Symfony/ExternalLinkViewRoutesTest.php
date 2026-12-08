<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Domain\ExternalLink;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** link.php's pages through the firewall and the per-link realm voter (10000 plus the link ID). */
final class ExternalLinkViewRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $viewer;
    /** @var list<int> */
    private array $realms = [10007];
    /** @var array<int, ExternalLink> */
    private array $links;
    /** @var list<int> */
    private array $found = [];
    /** @var list<int> */
    private array $blocked = [];
    private ?string $content = '<h1>Installed</h1>';
    private bool $contentFails = false;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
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
        $pages->method('content')->willReturnCallback(fn(Actor $actor, int $id): ?string => $this->contentFails
            ? throw new \RuntimeException('worker said /var/www/include/content/status.php')
            : ($actor->id === 3 ? $this->content : null));
        $pages->method('reportBlockedUrl')->willReturnCallback(function (ExternalLink $link): void {
            $this->blocked[] = $link->id;
        });
        $container->set(ExternalLinkPages::class, $pages);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testTheLinkRealmIsCheckedBeforeTheLinkIsRead(): void
    {
        $this->viewer = null;
        self::assertSame(401, $this->get('/links/7/view')->getStatusCode());
        self::assertSame(401, $this->get('/links/view/legacy?id=7')->getStatusCode());
        $this->viewer = new Actor(3, 'guest');
        self::assertSame(403, $this->get('/links/8/view')->getStatusCode());
        self::assertSame(403, $this->get('/links/404/view')->getStatusCode());
        self::assertSame([], $this->found);
        self::assertSame(200, $this->get('/links/7/view')->getStatusCode());
        self::assertSame([7], $this->found);
    }

    public function testContentFilesRenderAsInstalledAndTitlesAreEscaped(): void
    {
        $html = (string) $this->get('/links/7/view')->getContent();
        self::assertStringContainsString('<div id="content"><h1>Installed</h1></div>', $html);
        self::assertStringContainsString('<h1>Status &lt;b&gt;</h1>', $html);
        self::assertStringContainsString('<meta http-equiv="refresh" content="30">', $html);
        $this->content = null;
        self::assertStringContainsString('The file &#039;status.php&#039; does not exist!!', (string) $this->get('/links/7/view')->getContent());

        // A worker failure is a retryable error that names no path.
        $this->contentFails = true;
        $failed = $this->get('/links/7/view');
        self::assertSame(502, $failed->getStatusCode());
        self::assertSame('The page could not be loaded. Reload before retrying.', $failed->getContent());
        self::assertSame('no-store, private', $failed->headers->get('Cache-Control'));
    }

    public function testUrlsOpenInASandboxedFrameOrAreBlocked(): void
    {
        $this->realms = [10008, 10009];
        $frame = (string) $this->get('/links/8/view')->getContent();
        self::assertStringContainsString('<iframe id="content" src="https://wiki.example.org/a?b=1&amp;c=&quot;2&quot;" title="Wiki" sandbox="allow-scripts allow-popups allow-forms"></iframe>', $frame);
        self::assertStringNotContainsString('http-equiv="refresh"', $frame);
        $blocked = $this->get('/links/9/view');
        self::assertSame(422, $blocked->getStatusCode());
        self::assertStringNotContainsString('<iframe', (string) $blocked->getContent());
        self::assertStringContainsString("External Link ID &#039;9&#039; with Title &#039;Broken&#039; attempted to inject an invalid URL and was blocked!", (string) $blocked->getContent());
        self::assertSame([9], $this->blocked);
        $this->realms = [10010];
        self::assertSame(404, $this->get('/links/10/view')->getStatusCode());
    }

    public function testLegacyLinksNavigateToTheLinkPage(): void
    {
        self::assertSame('/links/7/view', $this->get('/links/view/legacy?id=7&header=false')->headers->get('Location'));
        foreach (['', '?id=0', '?id=x', '?id[]=7', '?id=7&header[]=x', '?id=123456789'] as $query) {
            self::assertSame(404, $this->get('/links/view/legacy' . $query)->getStatusCode(), $query);
        }
        self::assertSame(405, $this->kernel->handle(Request::create('/links/view/legacy?id=7', 'POST'))->getStatusCode());
        self::assertSame([], $this->found);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }
}
