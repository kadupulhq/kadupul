<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

interface DataTemplateAccess
{
    /** @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied */
    public function authorize(): Actor;

    /** @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied */
    public function assertCurrent(int $actorId): void;
}
