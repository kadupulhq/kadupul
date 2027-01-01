<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum Warning: string
{
    case HistoryUnavailable = 'HISTORY_UNAVAILABLE';
    case Truncated = 'TRUNCATED';
    case Stale = 'STALE';
    case Incomplete = 'INCOMPLETE';
}
