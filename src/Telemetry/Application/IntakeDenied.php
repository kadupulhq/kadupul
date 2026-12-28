<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Application;

/** Keep the cause private so a rejected producer cannot enumerate assignments. */
final class IntakeDenied extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The collector is not authorized to submit this batch.');
    }
}
