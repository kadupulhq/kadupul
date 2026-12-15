<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The log, external link and help routes answer an unavailable installation,
 * such as an offline collector without its primary, with a 503 instead of a
 * 500 that could carry diagnostics.
 */
final readonly class LogLinkHelpExceptionSubscriber implements EventSubscriberInterface
{
    public const array ROUTES = [
        'platform_logs', 'platform_logs_user', 'platform_logs_legacy', 'platform_logs_user_legacy', 'platform_log_purge',
        'platform_help_legacy', 'navigation_link_view', 'navigation_link_view_legacy',
    ];

    public function __construct(private LoggerInterface $logger) {}

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => 'onException'];
    }

    public function onException(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof HttpExceptionInterface || !$error instanceof \RuntimeException
            || !in_array($event->getRequest()->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }
        $this->logger->error('Page request failed. route={route} class={class} source={file}:{line}', [
            'route' => $event->getRequest()->attributes->get('_route'), 'class' => $error::class,
            'file' => basename($error->getFile()), 'line' => $error->getLine(),
        ]);
        $event->setResponse(new Response('This page is temporarily unavailable.', 503, ['Cache-Control' => 'private, no-store', 'Content-Type' => 'text/plain; charset=UTF-8']));
    }
}
