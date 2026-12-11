<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract;

/** The browser worker refused the actor before any feature code ran. */
interface BrowserWorkerAccessDenied extends \Throwable
{
    /** True when the native session no longer belongs to the admitted actor. */
    public function sessionEnded(): bool;
}
