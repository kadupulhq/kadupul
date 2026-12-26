<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\NativeSessionFirewall;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\NativeSessionRoutes;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\ProductVersion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

test('session authenticates through the firewall and does not retain identity', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $access = $this->createMock(AuthenticatedSession::class);
        $access->expects($this->exactly(3))->method('consoleActor')->willReturnOnConsecutiveCalls(new Actor(9, 'first'), null, new Actor(10, 'second'));
        $container->set(AuthenticatedSession::class, $access);
        $about = $this->createMock(AuthenticatedAccess::class);
        $about->expects($this->never())->method('authenticatedActor');
        $container->set(AuthenticatedAccess::class, $about);
        $tokens = $container->get(TokenStorageInterface::class);

        $request = Request::create('/session');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['id' => 9, 'username' => 'first'])
            ->and($tokens->getToken()?->getUser())->toBeInstanceOf(SessionIdentity::class)
            ->and($tokens->getToken()->getUserIdentifier())->toBe('9')
            ->and($tokens->getToken()->getRoleNames())->toBe([])
            ->and($request->hasSession())->toBeFalse()
            ->and($response->headers->getCookies())->toBe([]);

        $denied = $kernel->handle(Request::create('/session'));
        expect($denied->getStatusCode())->toBe(401)
            ->and(json_decode($denied->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['error' => 'authentication_required'])
            ->and($tokens->getToken())->toBeNull();

        expect($kernel->handle(Request::create('/session'))->getStatusCode())->toBe(200)
            ->and($tokens->getToken()->getUserIdentifier())->toBe('10')
            ->and($kernel->handle(Request::create('/healthz'))->getStatusCode())->toBe(200)
            ->and($tokens->getToken())->toBeNull();
    } finally {
        $kernel->shutdown();
    }
});

test('a guest session is not consulted outside the viewer routes', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $viewer = $this->createMock(ViewerAccess::class);
        $viewer->expects($this->never())->method('viewer');
        $container->set(ViewerAccess::class, $viewer);
        $about = $this->createMock(AuthenticatedAccess::class);
        $about->expects($this->once())->method('authenticatedActor')->willReturn(null);
        $container->set(AuthenticatedAccess::class, $about);

        // About admits signed-in accounts only, so a guest session must not reach it.
        $response = $kernel->handle(Request::create('/about'));
        expect($response->getStatusCode())->not->toBe(200)
            ->and($container->get(TokenStorageInterface::class)->getToken())->toBeNull();

        $routes = $container->get(NativeSessionRoutes::class);
        $guestRoutes = [];
        foreach ($container->get('router')->getRouteCollection()->all() as $name => $route) {
            $request = Request::create('/');
            $request->attributes->set('_route', $name);
            if ($routes->admitsGuest($request)) {
                $guestRoutes[] = $name;
            }
        }
        sort($guestRoutes);
        expect($guestRoutes)->toBe(['navigation_link_view', 'navigation_link_view_legacy', 'platform_help_legacy', 'platform_log_purge',
            'platform_logs', 'platform_logs_legacy', 'platform_logs_user', 'platform_logs_user_legacy']);
    } finally {
        $kernel->shutdown();
    }
});

test('about identity cannot authorize a session subrequest', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $about = $this->createMock(AuthenticatedAccess::class);
        $about->expects($this->once())->method('authenticatedActor')->willReturn(new Actor(9, 'no-console-realm'));
        $container->set(AuthenticatedAccess::class, $about);
        $console = $this->createMock(AuthenticatedSession::class);
        $console->expects($this->never())->method('consoleActor');
        $container->set(AuthenticatedSession::class, $console);
        $tokens = $container->get(TokenStorageInterface::class);
        $forwarded = false;
        $container->get('event_dispatcher')->addListener(KernelEvents::CONTROLLER, function (ControllerEvent $event) use ($kernel, $tokens, &$forwarded): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $forwarded = true;
            $token = $tokens->getToken();
            expect($token)->not->toBeNull()
                ->and($kernel->handle(Request::create('/session'), HttpKernelInterface::SUB_REQUEST)->getStatusCode())->toBe(403)
                ->and($tokens->getToken())->toBe($token);
        });
        expect($kernel->handle(Request::create('/about/legacy'))->getStatusCode())->toBe(302)
            ->and($forwarded)->toBeTrue();
    } finally {
        $kernel->shutdown();
    }
});

test('backend failure does not reuse the previous identity or read protected content', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $calls = 0;
        $access = $this->createMock(AuthenticatedAccess::class);
        $access->method('authenticatedActor')->willReturnCallback(static function () use (&$calls): Actor {
            if (++$calls > 1) {
                throw new \RuntimeException('Fixture database unavailable.');
            }
            return new Actor(9, 'operator');
        });
        $container->set(AuthenticatedAccess::class, $access);
        $version = $this->createMock(ProductVersion::class);
        $version->expects($this->never())->method('release');
        $container->set(ProductVersion::class, $version);
        expect($kernel->handle(Request::create('/about/legacy'))->getStatusCode())->toBe(302);
        $response = $kernel->handle(Request::create('/about'));
        expect($response->getStatusCode())->toBe(500)
            ->and($container->get(TokenStorageInterface::class)->getToken())->toBeNull();
    } finally {
        $kernel->shutdown();
    }
});

dataset('route scopes', function (): iterable {
    yield ['session', true];
    yield ['platform_about', true];
    yield ['platform_about_legacy', true];
    yield ['inventory_devices', false];
    yield ['platform_installer', false];
    yield ['platform_about_extra', false];
    yield [null, false];
});

test('firewall scope uses only reviewed route names', function (?string $route, bool $matches): void {
    $request = Request::create('/monitoring/app.php/about');
    $request->attributes->set('_route', $route);
    expect((new NativeSessionRoutes())->matches($request))->toBe($matches);
})->with('route scopes');
