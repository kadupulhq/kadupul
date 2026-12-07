<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\TwoFactor;

/** What a password sign-in must do next for an account. */
enum TwoFactorRequirement
{
    /** Enrolled: a code or a recovery code completes the sign-in. */
    case Verify;
    /** Not enrolled and no policy applies. */
    case Optional;
    /** A policy applies and its deadline has not passed: enrolment may wait. */
    case EnrolWithinGrace;
    /** A policy deadline has passed, or an administrator reset the factor. */
    case EnrolNow;
}
