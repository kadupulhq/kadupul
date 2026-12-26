<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkEditorPresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Application\Port\LinkStore;
use Symfony\Component\HttpFoundation\Request;

test('create form renders through kernel', function (): void {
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
        $store = $this->createMock(LinkStore::class);
        $store->method('snapshot')->willReturn(['links' => [], 'revision' => str_repeat('a', 64)]);
        $store->method('files')->willReturn([]);
        $container->set(LinkStore::class, $store);
        $request = Request::create('/links/new');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(200, $response->getContent())
            ->and($response->getContent())->toContain('link[_token]')
            ->and($response->getContent())->toContain('link[revision]');
        $posted = Request::create('/links/new', 'POST', ['link' => ['title' => 'X', 'style' => 'TAB', 'filename' => '0', 'fileurl' => 'https://example.org', 'consolesection' => 'External Links', 'consolenewsection' => '', 'enabled' => '1', 'refresh' => '0', 'revision' => str_repeat('a', 64), '_token' => 'csrf-token', 'unknown' => 'injected']], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $response = $kernel->handle($posted);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getContent())->toContain('Unexpected fields were submitted.');
    } finally {
        $kernel->shutdown();
    }
});
