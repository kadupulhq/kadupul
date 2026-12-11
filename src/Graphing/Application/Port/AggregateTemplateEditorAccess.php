<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** Console access with the Aggregate Templates realm, checked before a worker is started. */
interface AggregateTemplateEditorAccess
{
    /** @throws \Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied */
    public function authorize(): Actor;
}
