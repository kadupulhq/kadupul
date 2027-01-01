<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\ResourceGraph\Application\Error\GraphAborted;
use Kadupul\ResourceGraph\Application\Error\GraphAlreadyExists;
use Kadupul\ResourceGraph\Application\Error\GraphCancelled;
use Kadupul\ResourceGraph\Application\Error\GraphDataLoss;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphFailedPrecondition;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphInvalidArgument;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphOutOfRange;
use Kadupul\ResourceGraph\Application\Error\GraphPermissionDenied;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;
use Kadupul\ResourceGraph\Application\Error\GraphUnauthenticated;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\ResourceGraph\Application\Error\GraphUnimplemented;
use Kadupul\ResourceGraph\Application\Error\GraphUnknown;

/** The gRPC status codes, each as the exception the application sees. */
final class GrpcStatus
{
    private const array CLASSES = [
        1 => GraphCancelled::class, 2 => GraphUnknown::class, 3 => GraphInvalidArgument::class, 4 => GraphDeadlineExceeded::class,
        5 => GraphNotFound::class, 6 => GraphAlreadyExists::class, 7 => GraphPermissionDenied::class, 8 => GraphResourceExhausted::class,
        9 => GraphFailedPrecondition::class, 10 => GraphAborted::class, 11 => GraphOutOfRange::class, 12 => GraphUnimplemented::class,
        13 => GraphInternal::class, 14 => GraphUnavailable::class, 15 => GraphDataLoss::class, 16 => GraphUnauthenticated::class,
    ];

    public static function failure(int $code, string $message = ''): GraphRpcException
    {
        $class = self::CLASSES[$code] ?? GraphUnknown::class;

        return new $class($message);
    }

    private function __construct() {}
}
