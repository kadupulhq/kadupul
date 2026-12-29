<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use Kadupul\Alerting\Domain\Incident\IncidentStatus;

enum IncidentState: string
{
    /** The stored incident could not be read. */
    case Unspecified = 'STATE_UNSPECIFIED';
    case Open = 'OPEN';
    case Acknowledged = 'ACKNOWLEDGED';
    /** Ended because the value recovered. */
    case Closed = 'CLOSED';
    /** Ended because the rule or its data source is gone. */
    case Orphaned = 'ORPHANED';

    public static function of(?IncidentStatus $status): self
    {
        return match ($status) {
            null => self::Unspecified,
            IncidentStatus::Open => self::Open,
            IncidentStatus::Acknowledged => self::Acknowledged,
            IncidentStatus::Closed => self::Closed,
            IncidentStatus::Orphaned => self::Orphaned,
        };
    }
}
