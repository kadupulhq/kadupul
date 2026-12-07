<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The Symfony session of the session firewall, attached only to the requests
 * that firewall serves. Every other route keeps running without one, because
 * the native session remains the only session there until stage e (ADR 0015).
 */
final readonly class SessionFirewallSession implements EventSubscriberInterface
{
    public function __construct(
        private SessionFirewallRoutes $routes,
        #[Autowire(service: 'kadupul.security.session_storage_factory')]
        private SessionStorageFactoryInterface $storage,
    ) {}

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // Before the router (32) and the firewall (8).
            KernelEvents::REQUEST => ['onRequest', 129],
            KernelEvents::RESPONSE => ['onResponse', -1000],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->hasSession() || !$this->routes->matches($request)) {
            return;
        }

        $session = null;
        $request->setSessionFactory(function () use ($request, &$session): SessionInterface {
            if ($session === null) {
                $session = new Session($this->storage->createStorage($request));
                // Resume only a well-formed identifier from the cookie, as SessionListener does.
                $id = $request->cookies->get($session->getName());
                if (is_string($id) && preg_match('/\A[a-zA-Z0-9,-]{22,250}\z/D', $id) === 1) {
                    $session->setId($id);
                }
            }

            return $session;
        });
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasSession(true) || !$this->routes->matches($request)) {
            return;
        }
        $session = $request->getSession();
        if (!$session->isStarted()) {
            return;
        }
        $session->save();

        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($request->cookies->get($session->getName()) !== $session->getId()) {
            $response->headers->setCookie(Cookie::create($session->getName(), $session->getId(), 0, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
        }
    }
}
