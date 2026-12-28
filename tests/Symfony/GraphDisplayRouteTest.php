<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\GraphDisplayRoute;

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\InstallationContext;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

test('graph utility links stay under the installation', function (string $configuredPath, string $expectedPrefix): void {
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => $configuredPath]);
    $installation = new InstallationContext($configuration, new RequestStack());
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'));
    $twig->addExtension(new TranslationExtension(new IdentityTranslator()));
    $twig->addFunction(new TwigFunction('installation_path', $installation->path(...)));

    $open = $twig->load('graphing/display/detail.html.twig')->renderBlock('open', ['base' => $configuredPath]);
    expect($open)->toContain('media="print" href="' . $expectedPrefix . 'include/graph-print.css"')
        ->toContain('class="cactiTable graphDetailView"');

    $html = $twig->load('graphing/display/detail.html.twig')->renderBlock('row_open', [
        'base' => $configuredPath,
        'graph' => ['graph_template_id' => 9],
        'graph_id' => 4,
        'row' => ['id' => 2, 'csv_query' => 'local_graph_id=4&rra_id=2'],
        'utilities' => true,
        'edit' => true,
        'realtime' => true,
    ]);

    expect($html)->toContain('href="' . $expectedPrefix . 'graph_xport.php?local_graph_id=4&amp;rra_id=2"')
        ->toContain('href="' . $expectedPrefix . 'graph_templates.php?action=template_edit&amp;id=9"')
        ->toContain('href="' . $expectedPrefix . 'graph_realtime.php?top=0&amp;left=0&amp;local_graph_id=4"');
})->with('graph link paths');

dataset('graph link paths', function (): iterable {
    yield 'default relative links' => ['', './'];
    yield 'root installation' => ['/', '/'];
    yield 'nested installation' => ['/monitoring/kadupul/', '/monitoring/kadupul/'];
    yield 'invalid external installation path' => ['//example.invalid/', '/'];
});

test('only the matching admitted physical page can enter the controller', function (): void {
    $kernel = new Kernel('test', true);
    try {
        foreach (GraphDisplayPage::cases() as $page) {
            $url = '/graphing/display/' . $page->value;
            $spoofed = [GraphDisplayPage::class => $page->value, 'graph_display_actor' => 1, 'local_graph_id' => 4];
            foreach (['GET', 'POST', 'HEAD'] as $method) {
                $reply = $kernel->handle(Request::create($url, $method, $spoofed));
                expect($reply->getStatusCode())->toBe(403)
                    ->and($reply->getContent())->toBe('');
            }
            $request = Request::create($url);
            $request->attributes->set(GraphDisplayPage::class, $page === GraphDisplayPage::Detail ? GraphDisplayPage::Export : GraphDisplayPage::Detail);
            $request->attributes->set('graph_display_actor', 1);
            expect($kernel->handle($request)->getStatusCode())->toBe(403);
        }
    } finally {
        $kernel->shutdown();
    }
});
