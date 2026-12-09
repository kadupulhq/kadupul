<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\ColorTemplateSql;
use Kadupul\Graphing\Infrastructure\Legacy\GprintPresetSql;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPdoSql;
use Kadupul\Graphing\Infrastructure\Legacy\PaletteSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each Graphing feature keeps naming itself in the failures of the shared PDO confirmation. */
final class LegacyPdoSqlLabelTest extends TestCase
{
    /** @return iterable<string, array{class-string<LegacyPdoSql>, string}> */
    public static function features(): iterable
    {
        yield 'palette' => [PaletteSql::class, 'Color'];
        yield 'GPRINT presets' => [GprintPresetSql::class, 'GPRINT'];
        yield 'color templates' => [ColorTemplateSql::class, 'Color template'];
    }

    /** @param class-string<LegacyPdoSql> $sql */
    #[DataProvider('features')]
    public function testAnUnpreparableStatementNamesTheFeatureAndKeepsTheDriverError(string $sql, string $label): void
    {
        $database = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        try {
            $sql::execute($database, 'SELECT * FROM missing_table');
            self::fail('A statement that cannot be prepared was accepted.');
        } catch (\PDOException $error) {
            self::assertSame($label . ' database operation could not be confirmed.', $error->getMessage());
            self::assertSame($database->errorInfo(), $error->errorInfo);
            self::assertStringNotContainsString('missing_table', $error->getMessage());
        }
    }

    /** @param class-string<LegacyPdoSql> $sql */
    #[DataProvider('features')]
    public function testAFailedExecutionAndAFailedReadNameTheFeature(string $sql, string $label): void
    {
        $database = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        $database->exec('CREATE TABLE t(id INTEGER PRIMARY KEY)');
        $statement = $sql::execute($database, 'SELECT id FROM t WHERE id = ?', [1]);
        self::assertFalse($sql::one($statement));

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage($label . ' database operation could not be confirmed.');
        $sql::execute($database, 'SELECT id FROM t WHERE id = ?', ['a', 'b']);
    }
}
