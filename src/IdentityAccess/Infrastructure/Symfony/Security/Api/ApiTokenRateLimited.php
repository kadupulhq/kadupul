<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/** A working token that has used up its requests for now. */
final class ApiTokenRateLimited extends AuthenticationException
{
    public function __construct(public readonly \DateTimeImmutable $retryAfter)
    {
        parent::__construct('The API token has reached its request limit.');
    }
}
