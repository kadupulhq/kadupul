<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkAnonymousPresentation;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Symfony\Component\HttpFoundation\Request;

test('unsupported legacy action is bad input for an allowed method', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new \Kadupul\IdentityAccess\Contract\Actor(1, 'admin'));
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(LinkAccess::class);
        $access->method('authorize')->willReturn(new \Kadupul\IdentityAccess\Contract\Actor(1, 'admin'));
        $container->set(LinkAccess::class, $access);
        foreach (['GET', 'HEAD'] as $method) {
            $request = Request::create('/links/legacy?action=unsupported', $method);
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe(400)
                ->and($response->headers->has('Allow'))->toBeFalse()
                ->and($response->headers->get('Cache-Control'))->toContain('no-store');
            $kernel->terminate($request, $response);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('anonymous requests are rejected before preset authorization or input reads', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');

        $console = $this->createMock(ConsoleAccess::class);
        $console->expects($this->exactly(5))->method('consoleActor')->willReturn(null);
        $container->set(ConsoleAccess::class, $console);

        $access = $this->createMock(LinkAccess::class);
        $access->expects($this->never())->method('authorize');
        $container->set(LinkAccess::class, $access);

        $requests = [
            Request::create('/links?filter[]=malformed'),
            Request::create('/links/new'),
            Request::create('/links/1/edit'),
            Request::create('/links/action/delete?ids[]=malformed'),
            Request::create('/links/legacy?action=malformed'),
        ];

        foreach ($requests as $request) {
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe(401, (string) $request->getRequestUri());
            $kernel->terminate($request, $response);
        }
    } finally {
        $kernel->shutdown();
    }
});
