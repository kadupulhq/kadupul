<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyPdoSqlLabel;

use Kadupul\Graphing\Infrastructure\Legacy\ColorTemplateSql;
use Kadupul\Graphing\Infrastructure\Legacy\GprintPresetSql;
use Kadupul\Graphing\Infrastructure\Legacy\PaletteSql;

// Each Graphing feature keeps naming itself in the failures of the shared PDO confirmation.

dataset('features', function (): iterable {
    yield 'palette' => [PaletteSql::class, 'Color'];
    yield 'GPRINT presets' => [GprintPresetSql::class, 'GPRINT'];
    yield 'color templates' => [ColorTemplateSql::class, 'Color template'];
});

test('an unpreparable statement names the feature and keeps the driver error', function (string $sql, string $label): void {
    $database = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    expect(fn() => $sql::execute($database, 'SELECT * FROM missing_table'))->toThrow(function (\PDOException $error) use (&$label, &$database): void {
        expect($error->getMessage())->toBe($label . ' database operation could not be confirmed.')
            ->and($error->errorInfo)->toBe($database->errorInfo())
            ->and($error->getMessage())->not->toContain('missing_table');
    }, message: 'A statement that cannot be prepared was accepted.');
})->with('features');

test('a failed execution and a failed read name the feature', function (string $sql, string $label): void {
    $database = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $database->exec('CREATE TABLE t(id INTEGER PRIMARY KEY)');
    $statement = $sql::execute($database, 'SELECT id FROM t WHERE id = ?', [1]);
    expect($sql::one($statement))->toBeFalse();

    $this->expectException(\PDOException::class);
    $this->expectExceptionMessage($label . ' database operation could not be confirmed.');
    $sql::execute($database, 'SELECT id FROM t WHERE id = ?', ['a', 'b']);
})->with('features');
