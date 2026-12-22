<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Platform\Contract\RequiredValue;
use PHPUnit\Framework\TestCase;

final class RequiredValueTest extends TestCase
{
    public function testAFailedQueryIsNotAnAbsentValue(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT)");
        self::assertFalse(RequiredValue::of($pdo->query('SELECT value FROM settings')));
        $pdo->exec("INSERT INTO settings VALUES ('auth_method', '0')");
        self::assertSame('0', RequiredValue::of($pdo->query('SELECT value FROM settings')));

        $this->expectException(\RuntimeException::class);
        RequiredValue::of($pdo->query('SELECT value FROM missing'));
    }
}
