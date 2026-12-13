<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\InstallationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class GraphDisplayRouteTest extends TestCase
{
    #[DataProvider('graphLinkPaths')]
    public function testGraphUtilityLinksStayUnderTheInstallation(string $configuredPath, string $expectedPrefix): void
    {
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => $configuredPath]);
        $installation = new InstallationContext($configuration, new RequestStack());
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'));
        $twig->addFunction(new TwigFunction('installation_path', $installation->path(...)));

        $html = $twig->load('graphing/display/detail.html.twig')->renderBlock('row_open', [
            'base' => $configuredPath,
            'graph' => ['graph_template_id' => 9],
            'graph_id' => 4,
            'row' => ['id' => 2, 'csv_query' => 'local_graph_id=4&rra_id=2'],
            'utilities' => true,
            'edit' => true,
            'realtime' => true,
        ]);

        self::assertStringContainsString('href="' . $expectedPrefix . 'graph_xport.php?local_graph_id=4&amp;rra_id=2"', $html);
        self::assertStringContainsString('href="' . $expectedPrefix . 'graph_templates.php?action=template_edit&amp;id=9"', $html);
        self::assertStringContainsString('href="' . $expectedPrefix . 'graph_realtime.php?top=0&amp;left=0&amp;local_graph_id=4"', $html);
    }

    public static function graphLinkPaths(): iterable
    {
        yield 'default relative links' => ['', './'];
        yield 'root installation' => ['/', '/'];
        yield 'nested installation' => ['/monitoring/kadupul/', '/monitoring/kadupul/'];
        yield 'invalid external installation path' => ['//example.invalid/', '/'];
    }

    public function testOnlyTheMatchingAdmittedPhysicalPageCanEnterTheController(): void
    {
        $kernel = new Kernel('test', true);
        try {
            foreach (GraphDisplayPage::cases() as $page) {
                $url = '/graphing/display/' . $page->value;
                $spoofed = [GraphDisplayPage::class => $page->value, 'graph_display_actor' => 1, 'local_graph_id' => 4];
                foreach (['GET', 'POST', 'HEAD'] as $method) {
                    $reply = $kernel->handle(Request::create($url, $method, $spoofed));
                    self::assertSame(403, $reply->getStatusCode());
                    self::assertSame('', $reply->getContent());
                }
                $request = Request::create($url);
                $request->attributes->set(GraphDisplayPage::class, $page === GraphDisplayPage::Detail ? GraphDisplayPage::Export : GraphDisplayPage::Detail);
                $request->attributes->set('graph_display_actor', 1);
                self::assertSame(403, $kernel->handle($request)->getStatusCode());
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
