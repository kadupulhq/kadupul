<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum PropertyState: string
{
    case Present = 'PRESENT';
    case Unknown = 'UNKNOWN';
    case Stale = 'STALE';
    case Unsupported = 'UNSUPPORTED';
    case Deleted = 'DELETED';
    case Unmodeled = 'UNMODELED';
}
