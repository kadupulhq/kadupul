<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

enum Direction: string
{
    case Ascending = 'ASC';
    case Descending = 'DESC';
}
