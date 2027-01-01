<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use Kadupul\ResourceGraph\Application\Query\GraphReadDenied;
use Kadupul\ResourceGraph\Application\Error\GraphAborted;
use Kadupul\ResourceGraph\Application\Error\GraphCancelled;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphFailedPrecondition;
use Kadupul\ResourceGraph\Application\Error\GraphInvalidArgument;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphOutOfRange;
use Kadupul\ResourceGraph\Application\Error\GraphPermissionDenied;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;
use Kadupul\ResourceGraph\Application\Error\GraphUnauthenticated;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Runs one read and turns its failures into the API's errors. This table is
 * the only mapping of daemon statuses, and no daemon message reaches a client.
 */
final class GraphApiCall
{
    /**
     * @template T
     * @param callable(): T $read
     * @param bool $paged whether the request presented a page token
     * @return T
     */
    public static function run(callable $read, bool $paged = false): mixed
    {
        try {
            return $read();
        } catch (GraphReadDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        } catch (GraphRpcException $error) {
            // The kernel logs the whole exception chain, and a daemon message
            // may name a scope the caller cannot see. Only the status is kept.
            $cause = new \RuntimeException('Graph daemon status ' . $error->status() . '.');
            throw match (true) {
                // Hidden and absent are one answer.
                $error instanceof GraphNotFound => new NotFoundHttpException(),
                $error instanceof GraphInvalidArgument, $error instanceof GraphOutOfRange => new BadRequestHttpException(previous: $cause),
                $error instanceof GraphFailedPrecondition && $paged => new InvalidPageRequest('pageToken', 'pageToken is not valid for this list.'),
                $error instanceof GraphResourceExhausted => new TooManyRequestsHttpException(previous: $cause),
                $error instanceof GraphUnavailable, $error instanceof GraphDeadlineExceeded, $error instanceof GraphCancelled,
                $error instanceof GraphAborted, $error instanceof GraphPermissionDenied, $error instanceof GraphUnauthenticated
                    // The last two are the daemon refusing this web server, which is a deployment fault.
                    => new ServiceUnavailableHttpException(previous: $cause),
                default => new HttpException(500, previous: $cause),
            };
        }
    }

    private function __construct() {}
}
