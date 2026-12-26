<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\RequiredValue;

use Kadupul\Platform\Contract\RequiredValue;

test('a failed query is not an absent value', function (): void {
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT)");
    expect(RequiredValue::of($pdo->query('SELECT value FROM settings')))->toBeFalse();
    $pdo->exec("INSERT INTO settings VALUES ('auth_method', '0')");
    expect(RequiredValue::of($pdo->query('SELECT value FROM settings')))->toBe('0');

    $this->expectException(\RuntimeException::class);
    RequiredValue::of($pdo->query('SELECT value FROM missing'));
});
