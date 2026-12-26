<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AuditSchemaSafety;

use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\BaselineIndex;
use Kadupul\Platform\Domain\Schema\ColumnType;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\ModifyColumn;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\RebuildIndex;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Domain\Schema\UnbuildableClause;

dataset('sign changes', function (): iterable {
    yield 'negative signed values cannot become unsigned' => ['int(11)', 'int(10) unsigned'];
    yield 'unsigned upper range cannot become signed' => ['int(10) unsigned', 'int(11)'];
    yield 'zerofill is effectively unsigned' => ['int(11)', 'int(10) zerofill'];
    yield 'larger unsigned still cannot contain negatives' => ['int(11)', 'bigint(20) unsigned'];
});

test('sign changes remain errors with explicit refusal instead of widening', function (string $liveType, string $targetType): void {
    $table = table($liveType);
    $audit = TableAudit::of($table, new AuditBaseline([baseline($targetType)], []), PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(1)
        ->and($audit->warnings)->toBe(0)
        ->and($audit->widened)->toBe([])
        ->and($audit->findings[0])->toContain('signedness')
        ->and(implode('\n', $audit->findings))->not->toContain('widened locally')
        ->and($audit->clauses[0])->toBeInstanceOf(UnbuildableClause::class)
        ->and($audit->alter($table->status)->buildable())->toBeFalse();
})->with('sign changes');

test('a width increase does not make signed to unsigned conversion safe', function (): void {
    expect(ColumnType::parse('bigint unsigned')->narrows(ColumnType::parse('int')))->toBeTrue()
        ->and(ColumnType::parse('bigint')->narrows(ColumnType::parse('int unsigned')))->toBeFalse()
        ->and(ColumnType::parse('int(10) unsigned')->narrows(ColumnType::parse('int(11) unsigned')))->toBeFalse();
});

test('ordinary widening still retains the larger local type', function (): void {
    $table = table('bigint unsigned');
    $audit = TableAudit::of($table, new AuditBaseline([baseline('int unsigned')], []), PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(0)
        ->and($audit->warnings)->toBe(1)
        ->and($audit->widened)->toHaveCount(1)
        ->and($audit->clauses)->toBe([]);
});

dataset('local collations', function (): iterable {
    yield 'ordinary database default' => ['utf8mb4_general_ci'];
    yield 'explicit binary column' => ['utf8mb4_bin'];
});

test('local collation stays visible but does not block missing column repair', function (string $collation): void {
    $table = table('varchar(20)', $collation);
    $baseline = new AuditBaseline([baseline('varchar(20)', 'utf8mb4_unicode_ci'), new BaselineColumn('t', 2, 'missing', 'int(10)', 'NO', '', '0', '')], []);
    $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(1)
        ->and($audit->warnings)->toBe(1)
        ->and(implode('\n', $audit->findings))->toContain('Collation')
        ->and(implode('\n', $audit->findings))->toContain($collation)
        ->and($audit->alter($table->status)->buildable())->toBeTrue()
        ->and($audit->clauses)->toHaveCount(1);
})->with('local collations');

test('repair of another attribute preserves explicit local collation', function (): void {
    $table = table('varchar(20)', 'utf8mb4_bin', null);
    $audit = TableAudit::of($table, new AuditBaseline([baseline('varchar(20)', 'utf8mb4_unicode_ci')], []), PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(1)
        ->and($audit->warnings)->toBe(1)
        ->and($audit->clauses)->toHaveCount(1)
        ->and($audit->clauses[0])->toBeInstanceOf(ModifyColumn::class)
        ->and($audit->clauses[0]->spec->collation)->toBe('utf8mb4_bin')
        ->and($audit->alter($table->status)->buildable())->toBeTrue();
});

test('collation only drift never schedules a conversion', function (): void {
    $table = table('varchar(20)', 'utf8mb4_bin');
    $audit = TableAudit::of($table, new AuditBaseline([baseline('varchar(20)', 'utf8mb4_unicode_ci')], []), PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(0)
        ->and($audit->warnings)->toBe(1)
        ->and($audit->clauses)->toBe([])
        ->and($audit->alter($table->status))->toBeNull();
});

dataset('hash engines', function (): iterable {
    yield 'InnoDB cannot install HASH' => ['InnoDB', false];
    yield 'MyISAM conversion also cannot install HASH' => ['MyISAM', false];
    yield 'MEMORY supports HASH' => ['MEMORY', true];
});

test('rebuild requires an algorithm supported by the effective engine', function (string $engine, bool $buildable): void {
    $table = table('int(10) unsigned', null, '0', $engine);
    $index = ['Table' => 't', 'Non_unique' => '0', 'Key_name' => 'PRIMARY', 'Seq_in_index' => '1', 'Column_name' => 'x', 'Collation' => 'A', 'Cardinality' => '4', 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];
    $table = new LiveTable('t', $table->status, $table->columns, [$index]);
    $baseline = new AuditBaseline([baseline('int(10) unsigned')], [new BaselineIndex('t', 0, 'PRIMARY', 1, 'x', null, 0, null, null, '', 'HASH', '')]);
    $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);
    expect($audit->errors)->toBe(1)
        ->and($audit->alter($table->status)->buildable())->toBe($buildable)
        ->and($audit->clauses[0])->toBeInstanceOf($buildable ? RebuildIndex::class : UnbuildableClause::class);
})->with('hash engines');

dataset('secondary index drift', function (): iterable {
    yield 'HASH live secondary becomes baseline BTREE' => ['HASH', 'A', '', '', true, 'Index_type'];
    yield 'descending baseline cannot lose its direction' => ['BTREE', 'D', '', '', false, 'Collation'];
    yield 'nullable metadata drift rebuilds only once' => ['BTREE', 'A', '', 'YES', true, 'Null'];
});

test('secondary index metadata drift retains one explicit repair', function (
    string $liveAlgorithm,
    string $baselineDirection,
    string $liveNull,
    string $baselineNull,
    bool $buildable,
    string $attribute
): void {
    $table = table('int(10) unsigned');
    $index = ['Table' => 't', 'Non_unique' => '1', 'Key_name' => 'secondary', 'Seq_in_index' => '1', 'Column_name' => 'x', 'Collation' => 'A', 'Cardinality' => '999', 'Sub_part' => null, 'Packed' => null, 'Null' => $liveNull, 'Index_type' => $liveAlgorithm, 'Comment' => ''];
    $table = new LiveTable('t', $table->status, $table->columns, [$index]);
    $baseline = new AuditBaseline([baseline('int(10) unsigned')], [new BaselineIndex('t', 1, 'secondary', 1, 'x', $baselineDirection, 0, null, null, $baselineNull, 'BTREE', '')]);
    $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);

    expect($audit->errors)->toBe(1)
        ->and($audit->findings)->toHaveCount(1)
        ->and($audit->findings[0])->toContain("Attribute '" . $attribute . "' invalid")
        ->and($audit->clauses)->toHaveCount(1)
        ->and($audit->alter($table->status)->buildable())->toBe($buildable)
        ->and($audit->clauses[0])->toBeInstanceOf($buildable ? RebuildIndex::class : UnbuildableClause::class);
    if ($buildable) {
        expect($audit->clauses[0]->drops)->toBe(['secondary'])
            ->and($audit->clauses[0]->legacy())->toBe("DROP INDEX `secondary`,\n   ADD INDEX `secondary` (`x`) USING BTREE");
    }
})->with('secondary index drift');

test('cardinality alone never schedules an index rebuild', function (): void {
    $table = table('int(10) unsigned');
    $index = ['Table' => 't', 'Non_unique' => '1', 'Key_name' => 'secondary', 'Seq_in_index' => '1', 'Column_name' => 'x', 'Collation' => 'A', 'Cardinality' => '999', 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];
    $table = new LiveTable('t', $table->status, $table->columns, [$index]);
    $baseline = new AuditBaseline([baseline('int(10) unsigned')], [new BaselineIndex('t', 1, 'secondary', 1, 'x', 'A', 0, null, null, '', 'BTREE', '')]);
    $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);

    expect($audit->errors)->toBe(0)
        ->and($audit->findings)->toBe([])
        ->and($audit->clauses)->toBe([])
        ->and($audit->alter($table->status))->toBeNull();
});

function baseline(string $type, ?string $collation = null): BaselineColumn
{
    return new BaselineColumn('t', 1, 'x', $type, 'NO', '', '0', '', $collation);
}

function table(string $type, ?string $collation = null, ?string $default = '0', string $engine = 'InnoDB'): LiveTable
{
    return new LiveTable('t', new TableStatus($engine, 'utf8mb4_general_ci', 'Dynamic', 0), [
        ['Field' => 'x', 'Type' => $type, 'Collation' => $collation, 'Null' => 'NO', 'Key' => '', 'Default' => $default, 'Extra' => ''],
    ], []);
}
