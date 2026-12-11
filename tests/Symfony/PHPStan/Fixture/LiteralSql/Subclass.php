<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

use Doctrine\DBAL\Connection;

final class Subclass
{
    public function run(ExtendedConnection $db, string $name): void
    {
        $db->fetchOne($name);
    }
}
