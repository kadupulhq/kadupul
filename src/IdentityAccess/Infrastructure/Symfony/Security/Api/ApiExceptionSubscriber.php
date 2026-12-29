<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Doctrine\DBAL\Exception as DatabaseException;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/** Errors of API requests as the JSON envelope, in place of the HTML error page. */
final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(private ApiRequests $api) {}

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // After the firewall (1) and ErrorListener's logging (0), before its error page (-128).
        return [KernelEvents::EXCEPTION => ['onException', -10]];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->api->matches($event->getRequest())) {
            return;
        }
        $error = $event->getThrowable();
        if ($error instanceof HttpExceptionInterface) {
            $headers = [];
            foreach ($error->getHeaders() as $name => $value) {
                if (is_scalar($value)) {
                    $headers[(string) $name] = (string) $value;
                }
            }
            $event->setResponse(ApiError::fromStatusCode($error->getStatusCode())->response($headers, $error->getStatusCode()));

            return;
        }
        if ($error instanceof InvalidPageRequest) {
            $event->setResponse(ApiError::InvalidArgument->response(violations: [$error->field => $error->getMessage()]));

            return;
        }
        $event->setResponse(($error instanceof DatabaseException || $error instanceof \PDOException ? ApiError::Unavailable : ApiError::Internal)->response());
    }
}
