<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

enum SecondFactorOutcome
{
    case Verified;
    case VerifiedWithRecoveryCode;
    case Wrong;
    /** Wrong, and the failure locked the account. */
    case Locked;
    case RateLimited;
    /** The key or the stored secret is unusable; nothing was counted. */
    case Unavailable;
    /** The account has no confirmed second factor to verify. */
    case NotEnrolled;
}
