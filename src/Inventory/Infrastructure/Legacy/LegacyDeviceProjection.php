<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\ReadModel\DeviceSummary;

/**
 * Converts legacy device rows to read models.
 */
final class LegacyDeviceProjection
{
    /**
     * Builds a list row from a device row.
     * The numeric status is shown as "Down", "Recovering", "Up" or "Error", and any other value as "Unknown".
     *
     * @param array<string, mixed> $row Map from string to mixed.
     */
    public static function summary(array $row): DeviceSummary
    {
        return new DeviceSummary(
            is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0,
            is_scalar($row['description'] ?? null) ? (string) $row['description'] : '',
            is_scalar($row['hostname'] ?? null) ? (string) $row['hostname'] : '',
            ($row['disabled'] ?? '') === 'on',
            match (is_scalar($row['status'] ?? null) ? (int) $row['status'] : 0) {
                1 => 'Down',
                2 => 'Recovering',
                3 => 'Up',
                4 => 'Error',
                default => 'Unknown',
            },
            is_scalar($row['location'] ?? null) ? (string) $row['location'] : '',
            is_scalar($row['external_id'] ?? null) ? (string) $row['external_id'] : '',
        );
    }
}
