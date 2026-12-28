<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Contract;

/** Only a trusted transport adapter may supply this identity and its provisioned site. */
final readonly class AuthenticatedCollector
{
    public function __construct(public string $collectorId, public int $siteId)
    {
        if (preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $collectorId) !== 1 || $siteId < 1) {
            throw new InvalidTelemetryValue('A collector needs a valid workload identity and a positive site id.');
        }
    }
}
