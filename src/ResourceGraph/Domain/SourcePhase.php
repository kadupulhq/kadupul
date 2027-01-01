<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum SourcePhase: string
{
    case Disabled = 'DISABLED';
    case Connecting = 'CONNECTING';
    case Synchronizing = 'SYNCHRONIZING';
    case Live = 'LIVE';
    case Degraded = 'DEGRADED';
}
