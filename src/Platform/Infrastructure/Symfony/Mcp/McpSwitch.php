<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use Symfony\AI\McpBundle\Http\MiddlewareFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns /mcp on for the hosts in KADUPUL_MCP_HOSTS (ADR 0016, decision 8). One
 * setting does both, so the server cannot be on without a list of its hosts.
 */
final readonly class McpSwitch implements EventSubscriberInterface
{
    private const string ROUTE = '_mcp_endpoint_kadupul';

    /** @var list<string> */
    private array $hosts;

    /** @param string|null $hosts host names or addresses without a port, separated by commas */
    public function __construct(#[Autowire(env: 'default::KADUPUL_MCP_HOSTS')] ?string $hosts)
    {
        // Anything else is left out, so "*" or a URL never opens the server to every host.
        $this->hosts = array_values(array_filter(
            array_map(trim(...), explode(',', $hosts ?? '')),
            static fn(string $host): bool => preg_match('/\A(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])\z/i', $host) === 1,
        ));
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // After the router (32) and before the firewall (8), so a server that is off looks like any unknown path.
        return [KernelEvents::REQUEST => ['onRequest', 16], KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($this->hosts === [] && self::serves($event->getRequest())) {
            throw new NotFoundHttpException();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (self::serves($event->getRequest())) {
            $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        }
    }

    /** The checks of the Host and Origin headers, for the hosts of this process. */
    public function middleware(): MiddlewareFactory
    {
        return new MiddlewareFactory($this->hosts);
    }

    private static function serves(Request $request): bool
    {
        return $request->attributes->get('_route') === self::ROUTE;
    }
}
