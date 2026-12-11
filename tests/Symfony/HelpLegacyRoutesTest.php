<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\HelpTopics;
use Kadupul\Platform\Application\Port\PageErrorReports;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** help.php's JSON lookup and error report through the firewall, which admits guest sessions here. */
final class HelpLegacyRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $viewer;
    /** @var list<string> */
    private array $located = [];
    /** @var list<array{int, string, int}> */
    private array $reported = [];
    private bool $fails = false;

    protected function setUp(): void
    {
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testWithoutAViewerNothingIsLocatedOrReported(): void
    {
        $this->viewer = null;
        foreach (['/help/legacy?page=Graphs.html', '/help/legacy?page=x.php&error=500', '/help/legacy'] as $path) {
            self::assertSame(401, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame([[], []], [$this->located, $this->reported]);
    }

    public function testPageLookupKeepsTheLegacyEnvelope(): void
    {
        $found = $this->get('/help/legacy?page=../../Graphs.html');
        self::assertSame(200, $found->getStatusCode());
        self::assertSame('application/json', $found->headers->get('Content-Type'));
        self::assertSame(['status' => 'Success', 'location' => '/cacti/docs/Graphs.html'], json_decode((string) $found->getContent(), true));
        $missing = json_decode((string) $this->get('/help/legacy?page=' . rawurlencode('<b>"Nope.html'))->getContent(), true);
        self::assertSame(['status' => 'Not Reachable', 'message' => "The document page ' b  Nope.html' could not be reached locally."], $missing);
        self::assertSame(['Graphs.html', ' b  Nope.html'], $this->located);
        self::assertSame(400, $this->get('/help/legacy?page[]=x')->getStatusCode());
        self::assertSame('/help', $this->get('/help/legacy')->headers->get('Location'));
    }

    public function testErrorReportsCarryTheViewerAndValidatedStatus(): void
    {
        self::assertSame(200, $this->get('/help/legacy?page=' . rawurlencode('graphs.php?action=view') . '&error=500')->getStatusCode());
        self::assertSame(200, $this->get('/help/legacy?page=x.php&error=')->getStatusCode());
        foreach (['page=x.php&error=5x', 'page=x.php&error[]=1', 'error=500', 'page[]=x&error=1', 'page=' . str_repeat('a', 16385) . '&error=1'] as $query) {
            self::assertSame(400, $this->get('/help/legacy?' . $query)->getStatusCode(), $query);
        }
        self::assertSame([[3, 'graphs.php?action=view', 500], [3, 'x.php', 0]], $this->reported);
        self::assertSame(405, $this->kernel->handle(Request::create('/help/legacy', 'POST', ['page' => 'x.php', 'error' => '1']))->getStatusCode());
        $this->fails = true;
        $failed = $this->get('/help/legacy?page=x.php&error=1');
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringNotContainsString('10.0.0.5', (string) $failed->getContent());
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }
}
