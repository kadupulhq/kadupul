<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

/** The account a second-factor step acts for, as its first factor identified it. */
final readonly class SecondFactorAccount
{
    public function __construct(
        public int $userId,
        public string $username,
        public int $realm,
        public string $address,
    ) {}
}
