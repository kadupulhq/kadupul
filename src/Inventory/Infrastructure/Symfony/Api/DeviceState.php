<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** The state of a device at its last poll. */
enum DeviceState: string
{
    case Unspecified = 'STATE_UNSPECIFIED';
    case Down = 'DOWN';
    case Recovering = 'RECOVERING';
    case Up = 'UP';
    case Error = 'ERROR';

    /** @param string $status a status of the DeviceSummary read model */
    public static function fromStatus(string $status): self
    {
        return match ($status) {
            'Down' => self::Down,
            'Recovering' => self::Recovering,
            'Up' => self::Up,
            'Error' => self::Error,
            default => self::Unspecified,
        };
    }
}
