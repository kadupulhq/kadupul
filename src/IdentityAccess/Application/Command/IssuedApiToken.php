<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;

/** A new token with its value, which exists only in this result. */
final readonly class IssuedApiToken
{
    public function __construct(
        public int $id,
        public ApiTokenSecret $secret,
        public int $expires,
    ) {}
}
