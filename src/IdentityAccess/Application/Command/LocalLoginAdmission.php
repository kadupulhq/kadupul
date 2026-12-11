<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

/** Whether a local login whose password was verified may proceed, and on what terms. */
enum LocalLoginAdmission
{
    case Admitted;
    /** Admitted, but every page except the password change is closed until it is changed. */
    case AdmittedPasswordChangeRequired;
    /** The password fails secpass_forceold and the account may not change it. */
    case ComplexityDenied;
    /** No direct or group realm and no guest graph access. */
    case NoAccess;

    public function isAdmitted(): bool
    {
        return $this === self::Admitted || $this === self::AdmittedPasswordChangeRequired;
    }
}
