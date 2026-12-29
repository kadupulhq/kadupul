<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Contract;

/** One approved binding on the assigned device. Its protocol is part of the grant. */
final readonly class AssignedSeries
{
    public function __construct(
        public CollectionProtocol $protocol,
        public MetricId $metric,
        public ResourceId $resource,
        public MetricType $type,
        public Unit $unit,
    ) {}
}
