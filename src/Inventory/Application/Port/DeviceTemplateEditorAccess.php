<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** Console access with the Device Templates realm, checked before a worker is started. */
interface DeviceTemplateEditorAccess
{
    /** @throws \Kadupul\Inventory\Application\Query\InventoryAccessDenied */
    public function authorize(): Actor;
}
