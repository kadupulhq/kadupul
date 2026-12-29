<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Application\Query\GraphViewDenied;
use Kadupul\IdentityAccess\Contract\Actor;

/** Decides whether the current account may view graphs at all. Which graphs is up to VisibleGraphs. */
interface GraphViewAccess
{
    /** @throws GraphViewDenied */
    public function authorize(): Actor;
}
