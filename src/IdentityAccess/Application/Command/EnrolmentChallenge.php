<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Domain\TwoFactor\OtpAuthUri;

/** What an account needs to add the key to its authenticator application. */
final readonly class EnrolmentChallenge
{
    public function __construct(public OtpAuthUri $uri) {}
}
