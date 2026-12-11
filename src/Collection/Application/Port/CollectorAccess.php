<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** Console access (realm 8) plus Sites/Devices/Data (realm 3), the realm include/auth.php required of pollers.php. */
interface CollectorAccess
{
    /** @throws \Kadupul\Collection\Application\Query\CollectorAccessDenied */
    public function authorize(): Actor;

    /** Rechecks the account and realms inside the caller's open write transaction. */
    public function assertCurrent(int $actorId): void;
}
