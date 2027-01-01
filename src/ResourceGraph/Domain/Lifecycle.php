<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum Lifecycle: string
{
    case Active = 'ACTIVE';
    case Deleted = 'DELETED';
    case Retired = 'RETIRED';
    case Contested = 'CONTESTED';
}
