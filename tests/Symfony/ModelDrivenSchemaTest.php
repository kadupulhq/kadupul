<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\BaselineIndex;
use PHPUnit\Framework\TestCase;

/**
 * The model-driven monitoring tables are defined three times: cacti.sql for
 * a fresh install, the 1.2.37 step for an upgrade, and the audit baseline.
 * ModelDrivenSchemaDatabaseTest proves the same on a real server.
 */
abstract class ModelDrivenSchemaFixture extends TestCase
{
    protected const string STEP = '1.2.38';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/install/upgrades/1_2_37.php';
    }

    /** @return iterable<string, array{string}> */
    public static function tables(): iterable
    {
        yield 'bindings' => ['kadupul_metric_binding'];
        yield 'ownership' => ['kadupul_writer_ownership'];
    }

    protected static function freshInstall(string $table): string
    {
        $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertIsString($sql);
        self::assertSame(1, preg_match_all('/^CREATE TABLE ' . $table . ' \(.*?^\) [^;\n]*;/ms', $sql, $found), $table . ' must be created once in cacti.sql');

        return rtrim($found[0][0], ';');
    }

    protected static function normalized(string $create): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace('CREATE TABLE IF NOT EXISTS ', 'CREATE TABLE ', $create));
    }

    /** @return list<string> */
    protected static function columnNames(string $create): array
    {
        preg_match_all('/^\s+([a-z_]+) [a-z]/m', $create, $found);

        return array_values(array_filter($found[1], static fn(string $name): bool => !in_array($name, ['PRIMARY', 'KEY'], true)));
    }

    /** @return list<string> */
    protected static function keyColumns(string $create, string $key): array
    {
        self::assertSame(1, preg_match('/^\s+' . $key . ' \(([^)]+)\)/m', $create, $found), $key . ' missing');

        return array_map('trim', explode(',', $found[1]));
    }
}

pest()->extend(ModelDrivenSchemaFixture::class);

dataset('tables', ModelDrivenSchemaFixture::tables(...));

test('fresh install and upgrade create the same table', function (string $table): void {
    $upgrade = upgrade_model_driven_monitoring_tables()[$table]['create'];
    self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS ' . $table . ' (', $upgrade, 'an upgrade rerun must not fail on a table it already created');

    expect(self::normalized($upgrade))->toBe(self::normalized(self::freshInstall($table)));
})->with('tables');

test('the upgrade confirms the columns it creates', function (string $table): void {
    $definition = upgrade_model_driven_monitoring_tables()[$table];

    expect($definition['columns'])->toBe(self::columnNames($definition['create']));
    expect($definition['primary'])->toBe(self::keyColumns($definition['create'], 'PRIMARY KEY'));
})->with('tables');

test('the audit baseline lists the same columns and keys', function (string $table): void {
    $dump = file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql');
    expect($dump)->toBeString();
    $baseline = AuditSchemaDump::parse($dump);
    $create = self::freshInstall($table);

    expect($baseline->hasTable($table))->toBeTrue();
    expect(array_map(static fn(BaselineColumn $c): string => $c->field, $baseline->columns($table)))->toBe(self::columnNames($create));
    expect(array_map(static fn(BaselineColumn $c): int => $c->sequence, $baseline->columns($table)))->toBe(range(1, count(self::columnNames($create))));
    $keys = [];
    foreach ($baseline->indexes($table) as $index) {
        expect($index)->toBeInstanceOf(BaselineIndex::class);
        $keys[$index->keyName][$index->seqInIndex] = $index->columnName;
        expect($index->nonUnique)->toBe($index->keyName === 'PRIMARY' ? 0 : 1);
    }
    $expected = ['PRIMARY' => self::keyColumns($create, 'PRIMARY KEY')];
    if (preg_match('/^\s*KEY (\w+) \(/m', $create, $named) === 1) {
        $expected[$named[1]] = self::keyColumns($create, 'KEY ' . $named[1]);
    }
    ksort($keys);
    ksort($expected);
    expect(array_map(static fn(array $columns): array => array_values($columns), $keys))->toBe($expected);
})->with('tables');

test('the step is reachable above the deployed release', function (): void {
    $root = dirname(__DIR__, 2);
    expect(version_compare(trim((string) file_get_contents($root . '/include/cacti_version')), self::STEP, '>='))->toBeTrue();
    self::assertMatchesRegularExpression("/^\\s*'1\\.2\\.37'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.38'\\s*=>\\s*'0103',/m", (string) file_get_contents($root . '/include/global_arrays.php'));
    expect(function_exists('upgrade_to_1_2_37'))->toBeTrue();
});
