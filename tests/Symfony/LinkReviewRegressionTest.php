<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkReviewRegression;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Application\Port\LinkPreferences;
use Kadupul\Navigation\Application\Port\LinkStore;
use Kadupul\Navigation\Application\Query\LinkAccessDenied;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Infrastructure\Symfony\Form\LinkType;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;

dataset('revocations', function (): iterable {
    foreach (['/links/new', '/links/1/edit', '/links/action/delete?ids[]=1', '/links'] as $path) {
        foreach ([false, true] as $unauthenticated) {
            yield [$path, 'query', $unauthenticated];
        }
    }
    foreach (['load', 'save'] as $stage) {
        foreach ([false, true] as $unauthenticated) {
            yield ['/links', $stage, $unauthenticated];
        }
    }
});

test('later authorization denials return controlled responses', function (string $path, string $stage, bool $unauthenticated): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
        $actor = new Actor(1, 'admin');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(LinkAccess::class);
        $calls = 0;
        $access->method('authorize')->willReturnCallback(static function () use (&$calls, $stage, $actor, $unauthenticated): Actor {
            if (++$calls > 1 && $stage === 'query') {
                throw new LinkAccessDenied($unauthenticated);
            }
            return $actor;
        });
        $container->set(LinkAccess::class, $access);
        $store = $this->createMock(LinkStore::class);
        $store->method('defaultRows')->willReturn(10);
        $store->expects($this->never())->method('snapshot');
        $store->expects($this->never())->method('list');
        $container->set(LinkStore::class, $store);
        $preferences = $this->createMock(LinkPreferences::class);
        if ($stage === 'load') {
            $preferences->method('load')->willThrowException(new LinkAccessDenied($unauthenticated));
            $preferences->expects($this->never())->method('save');
        } else {
            $preferences->method('load')->willReturn(null);
            if ($stage === 'save') {
                $preferences->method('save')->willThrowException(new LinkAccessDenied($unauthenticated));
            }
        }
        $container->set(LinkPreferences::class, $preferences);
        $response = $kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe($unauthenticated ? 401 : 403)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->getContent())->toBe('Access denied.');
    } finally {
        $kernel->shutdown();
    }
})->with('revocations');

test('remote collector renders filters without preference writes', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $actor = new Actor(1, 'admin');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(LinkAccess::class);
        $access->method('authorize')->willReturn($actor);
        $container->set(LinkAccess::class, $access);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 2]);
        $container->set(LegacyConfiguration::class, $configuration);
        $preferences = $this->createMock(LinkPreferences::class);
        $preferences->method('load')->willReturn(['filter' => 'remembered']);
        $preferences->expects($this->never())->method('save');
        $container->set(LinkPreferences::class, $preferences);
        $store = $this->createMock(LinkStore::class);
        $store->method('defaultRows')->willReturn(10);
        $store->expects($this->once())->method('list')->with($this->callback(static fn(array $filters): bool => $filters['filter'] === 'requested'))->willReturn(['links' => [], 'total' => 0]);
        $container->set(LinkStore::class, $store);
        $response = $kernel->handle(Request::create('/links?filter=requested'));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('value="requested"');
    } finally {
        $kernel->shutdown();
    }
});

test('existing section with synthetic label remains selectable', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $factory = $kernel->getContainer()->get('test.service_container')->get(FormFactoryInterface::class);
        $form = $factory->create(LinkType::class, null, ['files' => [], 'sections' => ['New Name Below'], 'csrf_protection' => false]);
        $choices = $form->get('consolesection')->createView()->vars['choices'];
        expect(array_map(static fn($choice) => $choice->value, $choices))->toBe(['External Links', 'New Name Below', ExternalLink::NEW_SECTION_SELECTION]);
        $form->submit(['title' => 'Example', 'style' => 'CONSOLE', 'filename' => '0', 'fileurl' => 'https://example.org', 'consolesection' => 'New Name Below', 'consolenewsection' => '', 'enabled' => '1', 'refresh' => '0', 'revision' => str_repeat('a', 64)]);
        expect($form->isValid())->toBeTrue((string) $form->getErrors(true))
            ->and($form->getData()['consolesection'])->toBe('New Name Below');
    } finally {
        $kernel->shutdown();
    }
});

test('sort direction has localized label', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('fr');
        $html = $container->get('twig')->render('navigation/links.html.twig', ['links' => [], 'filters' => ['filter' => '', 'rows' => 10, 'sort_column' => 'sortorder', 'sort_direction' => 'ASC', 'page' => 1, 'limit' => 10], 'total' => 0, 'viewPath' => '/link.php']);
        $document = new \DOMDocument();
        expect(@$document->loadHTML('<?xml encoding="UTF-8">' . $html))->toBeTrue();
        $labels = (new \DOMXPath($document))->query('//label[select[@name="sort_direction"]]');
        expect($labels->length)->toBe(1)
            ->and($labels->item(0)->textContent)->toContain('Sens du tri');
    } finally {
        $kernel->shutdown();
    }
});
