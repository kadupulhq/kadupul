<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** Configuration > Settings requires realm 15, as settings.php did. */
interface SettingsAccess
{
    /** @throws \Kadupul\Platform\Application\Query\SettingsAccessDenied */
    public function authorize(): Actor;
}
