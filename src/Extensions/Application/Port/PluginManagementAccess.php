<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\Port;

use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;

/** Admits the current console account to Plugin Management (realm 101). */
interface PluginManagementAccess
{
    /** @throws PluginManagementAccessDenied before any plugin is read or changed */
    public function authorize(): Actor;
}
