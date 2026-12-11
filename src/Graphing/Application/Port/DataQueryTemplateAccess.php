<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** Console access plus the Data Queries realm (13), which data_queries.php required. */
interface DataQueryTemplateAccess
{
    /** @throws \Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied */
    public function authorize(): Actor;

    /**
     * Rechecks the actor inside the caller's write transaction.
     *
     * @throws \Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied
     */
    public function assertCurrent(int $actorId): void;
}
