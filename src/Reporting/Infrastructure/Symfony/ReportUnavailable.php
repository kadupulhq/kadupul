<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A report route that cannot reach its installation, such as an offline
 * remote collector refused by the installation configuration before routing
 * finishes, answers 503 without diagnostics instead of 500.
 */
final readonly class ReportUnavailable implements EventSubscriberInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => 'onException'];
    }

    public function onException(ExceptionEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        $error = $event->getThrowable();
        if (!is_string($route) || !str_starts_with($route, 'reporting_') || $error instanceof HttpExceptionInterface || !$error instanceof \RuntimeException) {
            return;
        }
        $this->logger->error('Report request failed. class={class} source={file}:{line}', [
            'class' => $error::class, 'file' => basename($error->getFile()), 'line' => $error->getLine(),
        ]);
        $event->setResponse(new Response('Reports are unavailable. Reload before retrying.', 503, ReportGate::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '30']));
    }
}
