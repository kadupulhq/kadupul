<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Contract;

interface DeviceRules
{
    /**
     * Apply existing configured rules to authorized, locked devices.
     *
     * @param array<array-key, mixed> $deviceIds
     */
    public function apply(array $deviceIds): void;
}
