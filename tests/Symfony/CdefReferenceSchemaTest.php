<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\CdefReferenceSchema;
use PHPUnit\Framework\TestCase;

/** Silent handles report a failed catalog read only through their error codes. */
final class CdefReferenceSchemaTest extends TestCase
{
    public function testAStatementTheServerRefusedIsNotAnEmptyResult(): void
    {
        $database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('read failed');
        CdefReferenceSchema::rows($database, $database->query('SELECT * FROM missing'), 'read failed', 'fetch failed');
    }

    public function testAnInterruptedFetchIsNotAShortResult(): void
    {
        $database = new \PDO('sqlite::memory:');
        $database->exec('SELECT 1');
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('fetchAll')->willReturn([['Table' => 'cdef']]);
        $statement->method('errorCode')->willReturn('HY000');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fetch failed');
        CdefReferenceSchema::rows($database, $statement, 'read failed', 'fetch failed');
    }
}
