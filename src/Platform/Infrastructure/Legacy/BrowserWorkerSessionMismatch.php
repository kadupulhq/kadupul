<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Contract\BrowserWorkerAccessDenied;
use Kadupul\Platform\Contract\BrowserWorkerNotStarted;

/** The native session no longer matches the admitted actor, so no worker started. */
final class BrowserWorkerSessionMismatch extends \RuntimeException implements BrowserWorkerNotStarted, BrowserWorkerAccessDenied
{
    public function __construct()
    {
        parent::__construct('Console compatibility requires the admitted native session.');
    }

    #[\Override]
    public function sessionEnded(): bool
    {
        return true;
    }
}
