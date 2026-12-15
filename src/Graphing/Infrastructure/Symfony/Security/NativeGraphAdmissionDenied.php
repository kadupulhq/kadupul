<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Preserve the internal graph routes' empty, non-cacheable refusal. */
final readonly class NativeGraphAdmissionDenied implements EventSubscriberInterface
{
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 10]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof AccessDeniedException
            && $error->getAttributes() === [NativeGraphAdmissionVoter::ATTRIBUTE]
            && in_array($event->getRequest()->attributes->get('_route'), NativeGraphAdmissionVoter::ROUTES, true)) {
            $event->setResponse(new Response('', 403, ['Cache-Control' => 'private, no-store']));
        }
    }
}
