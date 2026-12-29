<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps one HTTP request to one short MCP message, because the rate limit counts
 * HTTP requests. The current protocol has no batches; the SDK still answers them.
 */
final readonly class McpRequestLimits implements EventSubscriberInterface
{
    /** Tool arguments are a few short filters. The session keeps what a client says about itself. */
    private const int MAX_BODY_BYTES = 8192;

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // After the firewall (8), so a request without a token learns nothing else.
        return [KernelEvents::REQUEST => ['onRequest', 4]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!McpSwitch::serves($request) || !$request->isMethod(Request::METHOD_POST)) {
            return;
        }
        // The header first, so a body that says it is too large is not read.
        if ((int) $request->headers->get('Content-Length') > self::MAX_BODY_BYTES || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        // Decoded as the SDK does, which also reads an object with the names 0, 1, 2 as a batch.
        $message = json_decode($request->getContent(), true);
        if (is_array($message) && array_is_list($message)) {
            throw new BadRequestHttpException();
        }
        // The server has nothing to announce. The SDK would still hold a PHP worker for 30 seconds.
        if (is_array($message) && ($message['method'] ?? null) === 'subscriptions/listen') {
            throw new BadRequestHttpException();
        }
    }
}
