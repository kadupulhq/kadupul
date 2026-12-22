<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Schema\AddColumn;
use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\AuditMode;
use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\BaselineIndex;
use Kadupul\Platform\Domain\Schema\ColumnDrift;
use Kadupul\Platform\Domain\Schema\ColumnExtra;
use Kadupul\Platform\Domain\Schema\ColumnType;
use Kadupul\Platform\Domain\Schema\DefaultCharset;
use Kadupul\Platform\Domain\Schema\DropIndex;
use Kadupul\Platform\Domain\Schema\IndexDrift;
use Kadupul\Platform\Domain\Schema\InvalidAuditSchema;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\ModifyColumn;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\RebuildIndex;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Domain\Schema\UnbuildableClause;
use Kadupul\Platform\Domain\Schema\WidenedColumn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditSchemaTest extends TestCase
{
    private const string UTF8 = 'utf8mb4_unicode_ci';

    /** @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string} $live Type, Null, Key, Default, Extra */
    private static function live(string $table, array $live, string $collation = self::UTF8, string $engine = 'InnoDB'): LiveTable
    {
        return new LiveTable($table, new TableStatus($engine, $collation, 'Dynamic', 0), [
            ['Field' => 'x', 'Type' => $live[0], 'Null' => $live[1], 'Key' => $live[2], 'Default' => $live[3], 'Extra' => $live[4], 'Collation' => null],
        ], []);
    }

    /** @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string} $row table_type, table_null, table_key, table_default, table_extra */
    private static function baseline(string $table, array $row): AuditBaseline
    {
        return new AuditBaseline([new BaselineColumn($table, 1, 'x', ...$row)], []);
    }

    /**
     * @return iterable<string, array{0: list<?string>, 1: list<?string>, 2: list<string>, 3: ?string}>
     */
    public static function columnCases(): iterable
    {
        yield 'lost auto_increment' => [['int(10) unsigned', 'NO', 'PRI', null, ''], ['int(10) unsigned', 'NO', 'PRI', null, 'auto_increment'],
            ["ERROR Col: 'x', Attribute 'Extra' invalid. Should be: 'auto_increment', Is: ''"], 'MODIFY COLUMN `x` int(10) unsigned NOT NULL auto_increment'];
        yield 'lost default 5' => [['int(10) unsigned', 'NO', '', null, ''], ['int(10) unsigned', 'NO', '', '5', ''],
            ["ERROR Col: 'x', Attribute 'Default' invalid. Should be: '5', Is: NULL"], "MODIFY COLUMN `x` int(10) unsigned NOT NULL DEFAULT '5'"];
        yield 'lost default 0 is detected' => [['int(10) unsigned', 'NO', '', null, ''], ['int(10) unsigned', 'NO', '', '0', ''],
            ["ERROR Col: 'x', Attribute 'Default' invalid. Should be: '0', Is: NULL"], "MODIFY COLUMN `x` int(10) unsigned NOT NULL DEFAULT '0'"];
        yield 'narrow type' => [['mediumint(8) unsigned', 'NO', '', '0', ''], ['int(10) unsigned', 'NO', '', '0', ''],
            ["ERROR Col: 'x', Attribute 'Type' invalid. Should be: 'int(10) unsigned', Is: 'mediumint(8) unsigned'"], "MODIFY COLUMN `x` int(10) unsigned NOT NULL DEFAULT '0'"];
        yield 'nullable drift' => [['varchar(20)', 'YES', '', '', ''], ['varchar(20)', 'NO', '', '', ''],
            ["ERROR Col: 'x', Attribute 'Null' invalid. Should be: 'NO', Is: 'YES'"], "MODIFY COLUMN `x` varchar(20) NOT NULL DEFAULT ''"];
        yield 'unsupported baseline EXTRA is surfaced' => [['timestamp', 'NO', '', 'current_timestamp()', ''], ['timestamp', 'NO', '', 'current_timestamp()', '1'],
            ["ERROR Col: 'x', Attribute 'Extra' invalid. Should be: '1', Is: ''"], 'MODIFY COLUMN `x` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP 1'];
        yield 'key metadata is compared through indexes' => [['int(10) unsigned', 'NO', '', '0', ''], ['int(10) unsigned', 'NO', 'MUL', '0', ''], [], null];
        yield 'lost on update' => [['timestamp', 'YES', '', 'current_timestamp()', ''], ['timestamp', 'YES', '', 'current_timestamp()', 'on update current_timestamp()'],
            ["ERROR Col: 'x', Attribute 'Extra' invalid. Should be: 'on update current_timestamp()', Is: ''"], 'MODIFY COLUMN `x` timestamp DEFAULT CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP'];
        yield 'string default' => [['char(2)', 'YES', '', '00', ''], ['char(2)', 'YES', '', 'FF', ''],
            ["ERROR Col: 'x', Attribute 'Default' invalid. Should be: 'FF', Is: '00'"], 'MODIFY COLUMN `x` char(2) DEFAULT "FF"'];
    }

    /**
     * @param list<?string> $live
     * @param list<?string> $baseline
     * @param list<string> $findings
     */
    #[DataProvider('columnCases')]
    public function testColumnDriftReportsDifferencesAndBuildsTheExpectedClause(array $live, array $baseline, array $findings, ?string $legacy): void
    {
        $result = ColumnDrift::audit(self::live('t', $live), self::baseline('t', $baseline), PluginSchemaChanges::none(), true);

        self::assertSame($findings, $result['lines']);
        self::assertSame($legacy, isset($result['clauses'][0]) ? $result['clauses'][0]->legacy() : null);
        self::assertSame($legacy === null ? 0 : 1, $result['errors']);
    }

    /**
     * The audit schema's type first, then the live one.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function narrowings(): iterable
    {
        $integers = ['tinyint(3) unsigned', 'smallint(5) unsigned', 'mediumint(8) unsigned', 'int(10) unsigned', 'bigint(20) unsigned'];
        foreach ($integers as $i => $listed) {
            foreach ($integers as $j => $live) {
                yield $listed . ' over ' . $live => [$listed, $live, $i < $j];
            }
        }
        yield 'signed target narrows unsigned live data' => ['int(10)', 'int(10) unsigned', true];
        yield 'unsigned target narrows signed live data' => ['int(10) unsigned', 'int(10)', true];
        yield 'the same signed integer' => ['mediumint(8)', 'mediumint(8)', false];
        yield 'a smaller signed integer' => ['mediumint(8)', 'int(11)', true];
        yield 'the display width alone' => ['int(10) unsigned', 'int(11) unsigned', false];
        yield 'a shorter varchar' => ['varchar(100)', 'varchar(255)', true];
        yield 'the same varchar' => ['varchar(255)', 'varchar(255)', false];
        yield 'a longer varchar' => ['varchar(255)', 'varchar(100)', false];
        yield 'a shorter char' => ['char(2)', 'char(3)', true];
        yield 'a char shorter than a varchar' => ['char(20)', 'varchar(40)', true];
        yield 'a varchar shorter than a char' => ['varchar(20)', 'char(40)', true];
        yield 'fewer decimal digits' => ['decimal(10,2)', 'decimal(12,2)', true];
        yield 'fewer digits after the point' => ['decimal(12,2)', 'decimal(12,4)', true];
        yield 'fewer digits before the point' => ['decimal(10,4)', 'decimal(10,2)', true];
        yield 'the same decimal' => ['decimal(10,2)', 'decimal(10,2)', false];
        yield 'a wider decimal' => ['decimal(12,4)', 'decimal(10,2)', false];
        yield 'a decimal at the default precision' => ['decimal', 'decimal(10,0)', false];
        yield 'an integer over a varchar' => ['int(10) unsigned', 'varchar(255)', false];
        yield 'text over mediumtext' => ['text', 'mediumtext', false];
        yield 'double over decimal' => ['double', 'decimal(20,2)', false];
    }

    #[DataProvider('narrowings')]
    public function testOnlyASmallerIntegerStringOrDecimalNarrows(string $listed, string $live, bool $narrows): void
    {
        $type = static fn(string $text): ColumnType => ColumnType::parse($text) ?? throw new \LogicException('Not a column type: ' . $text);

        self::assertSame($narrows, $type($listed)->narrows($type($live)));
    }

    public function testAColumnWiderThanTheAuditSchemaIsReportedAndNeverNarrowed(): void
    {
        // What widen-id-columns leaves in data_local: the audit schema still
        // lists mediumint, and its default differs too.
        $live = self::live('data_local', ['int(10) unsigned', 'NO', 'MUL', '0', '']);
        $baseline = self::baseline('data_local', ['mediumint(8) unsigned', 'NO', 'MUL', '5', '']);

        foreach ([true, false] as $output) {
            $result = ColumnDrift::audit($live, $baseline, PluginSchemaChanges::none(), $output);

            self::assertSame($output ? ["WARNING Col: 'x', widened locally.  Audit schema: 'mediumint(8) unsigned', Is: 'int(10) unsigned'.  Not narrowed."] : [], $result['lines']);
            self::assertSame([[], 0, 1], [$result['clauses'], $result['errors'], $result['warnings']]);
            self::assertSame([['x', 'int(10) unsigned', 'mediumint(8) unsigned']], array_map(static fn(WidenedColumn $column): array => [$column->field, $column->type, $column->baseline], $result['widened']));
        }
        $audit = TableAudit::of($live, $baseline, PluginSchemaChanges::none(), true);
        self::assertNull($audit->alter($live->status));
        self::assertSame(1, $audit->warnings);
        self::assertCount(1, $audit->widened);
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function numericDefaultClauses(): iterable
    {
        yield 'nullable numeric literal' => ['int(10)', 'YES', '5', " DEFAULT '5'", '5'];
        yield 'nullable empty remains empty' => ['int(10)', 'YES', '', ' DEFAULT ""', ''];
        yield 'not null legacy integer width supplies zero' => ['int(10)', 'NO', '', ' DEFAULT "0"', '0'];
        yield 'not null unsigned without display width preserves empty' => ['int unsigned', 'NO', '', " DEFAULT ''", ''];
    }

    #[DataProvider('numericDefaultClauses')]
    public function testNumericDefaultDriftPreservesLegacyTextAndTypedDefault(string $type, string $nullable, string $default, string $suffix, string $typedDefault): void
    {
        // #617: do not normalize an empty default merely because the type is numeric.
        // The legacy producer's int( display-width branch supplies zero only there.
        $baseline = self::baseline('t', [$type, $nullable, '', $default, '']);
        $live = self::live('t', [$type, $nullable, '', null, '']);
        $audit = ColumnDrift::audit($live, $baseline, PluginSchemaChanges::none(), true);
        self::assertSame(1, $audit['errors']);
        self::assertSame(0, $audit['warnings']);
        self::assertCount(1, $audit['clauses']);
        $clause = $audit['clauses'][0];
        self::assertInstanceOf(ModifyColumn::class, $clause);
        self::assertSame('MODIFY COLUMN `x` ' . $type . ($nullable === 'NO' ? ' NOT NULL' : '') . $suffix, $clause->legacy());
        self::assertSame($typedDefault, $clause->spec->default);
        self::assertSame($nullable === 'NO', $clause->spec->notNull);
        self::assertFalse($clause->spec->defaultNow);
        self::assertSame($type, $clause->spec->type->sql());
    }

    public function testIntegerDisplayWidthOmissionAloneDoesNotProduceDrift(): void
    {
        $audit = ColumnDrift::audit(
            self::live('t', ['int unsigned', 'NO', '', '0', '']),
            self::baseline('t', ['int(10) unsigned', 'NO', '', '0', '']),
            PluginSchemaChanges::none(),
            true
        );
        self::assertSame(['lines' => [], 'errors' => 0, 'warnings' => 0, 'clauses' => [], 'widened' => []], $audit);
    }

    public function testNullAndEmptyStringDefaultsAreDifferentAndRepairPreservesTheEmptyDefault(): void
    {
        $result = ColumnDrift::audit(
            self::live('t', ['varchar(20)', 'YES', '', null, '']),
            self::baseline('t', ['varchar(20)', 'YES', '', '', '']),
            PluginSchemaChanges::none(),
            true,
        );

        self::assertSame(["ERROR Col: 'x', Attribute 'Default' invalid. Should be: '', Is: NULL"], $result['lines']);
        self::assertInstanceOf(ModifyColumn::class, $result['clauses'][0]);
        self::assertSame('', $result['clauses'][0]->spec->default);
    }

    public function testColumnCollationDriftIsReportedAndNeverRepairedAutomatically(): void
    {
        $table = new LiveTable('t', new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0), [
            ['Field' => 'x', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Key' => '', 'Default' => '', 'Extra' => '', 'Collation' => 'utf8mb4_bin'],
        ], []);
        $baseline = new AuditBaseline([new BaselineColumn('t', 1, 'x', 'varchar(20)', 'NO', '', '', '', 'utf8mb4_unicode_ci')], []);

        $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);

        self::assertSame(0, $audit->errors);
        self::assertSame(1, $audit->warnings);
        self::assertStringContainsString("Attribute 'Collation'", $audit->findings[0]);
        self::assertStringContainsString('not converted', $audit->findings[0]);
        self::assertSame([], $audit->clauses);
        self::assertNull($audit->alter($table->status));
    }

    public function testPrefixIndexDriftIsReportedButRepairDoesNotDropThePrefix(): void
    {
        $baseline = new AuditBaseline([], [new BaselineIndex('t', 1, 'name', 1, 'name', 'A', 10, '10', null, '', 'BTREE', '')]);
        $live = ['Table' => 't', 'Non_unique' => '1', 'Key_name' => 'name', 'Seq_in_index' => '1', 'Column_name' => 'name',
            'Collation' => 'A', 'Cardinality' => '10', 'Sub_part' => '5', 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];

        $result = IndexDrift::audit(new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [], [$live]), $baseline, true);

        self::assertStringContainsString("Attribute 'Sub_part'", $result['lines'][0]);
        self::assertInstanceOf(UnbuildableClause::class, $result['clauses'][0]);
    }

    public function testUtf8MbGeneralCollationIsNotTreatedAsLatin(): void
    {
        self::assertFalse(self::live('t', ['text', 'NO', '', null, ''], 'utf8mb4_general_ci')->latin());
    }

    public function testTheModifyCarriesTypedPartsFromTheRewrittenRow(): void
    {
        $clause = ColumnDrift::audit(self::live('t', ['timestamp', 'YES', '', 'current_timestamp()', '']), self::baseline('t', ['timestamp', 'YES', '', 'current_timestamp()', 'on update current_timestamp()']), PluginSchemaChanges::none(), false)['clauses'][0];

        self::assertInstanceOf(ModifyColumn::class, $clause);
        self::assertSame(['x', 'timestamp', false, null, true, ColumnExtra::OnUpdateNow], [$clause->spec->name, $clause->spec->type->sql(), $clause->spec->notNull, $clause->spec->default, $clause->spec->defaultNow, $clause->spec->extra]);
    }

    public function testAMissingColumnIsAddedAfterItsBaselinePredecessor(): void
    {
        $baseline = new AuditBaseline([
            new BaselineColumn('t', 1, 'x', 'int(10) unsigned', 'NO', 'PRI', null, 'auto_increment'),
            new BaselineColumn('t', 2, 'name', 'varchar(64)', 'NO', '', '', ''),
        ], []);
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'x', 'Type' => 'int(10) unsigned', 'Null' => 'NO', 'Key' => 'PRI', 'Default' => null, 'Extra' => 'auto_increment']], []);

        $result = ColumnDrift::audit($table, $baseline, PluginSchemaChanges::none(), true);

        self::assertSame(["WARNING Col: 'name' is missing from 't'"], $result['lines']);
        self::assertInstanceOf(AddColumn::class, $result['clauses'][0]);
        self::assertSame(["ADD COLUMN `name` varchar(64) NOT NULL DEFAULT '' AFTER `x`", 'x'], [$result['clauses'][0]->legacy(), $result['clauses'][0]->after]);
    }

    public function testColumnNamesUseCaseInsensitiveExactMatching(): void
    {
        // The old LIKE query treated underscores as wildcards and missed this drift.
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'HOSTXID', 'Type' => 'int', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '']], []);
        self::assertFalse($table->hasColumn('host_id'));
        self::assertTrue($table->hasColumn('hostxid'));
    }

    public function testTheShapeIgnoresRowCountsAndCardinalityOnly(): void
    {
        $index = static fn(string $cardinality): array => ['Table' => 't', 'Non_unique' => '1', 'Key_name' => 'a', 'Seq_in_index' => '1', 'Column_name' => 'a',
            'Collation' => 'A', 'Cardinality' => $cardinality, 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];
        $table = static fn(string $collation, ?string $default, int $rows, string $cardinality): LiveTable => new LiveTable(
            't',
            new TableStatus('InnoDB', $collation, 'Dynamic', $rows),
            [['Field' => 'a', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => 'MUL', 'Default' => $default, 'Extra' => '']],
            [$index($cardinality)]
        );
        $read = $table(self::UTF8, '0', 10, '10');

        self::assertTrue($read->sameShape($table(self::UTF8, '0', 99, '99')));
        self::assertFalse($read->sameShape($table(self::UTF8, '1', 10, '10')));
        self::assertFalse($read->sameShape($table('latin1_swedish_ci', '0', 10, '10')));
    }

    public function testAPluginColumnIsNotAWarning(): void
    {
        $table = new LiveTable('host', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'thold_x', 'Type' => 'int', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '']], []);
        $baseline = new AuditBaseline([new BaselineColumn('host', 1, 'id', 'int(10) unsigned', 'NO', 'PRI', null, 'auto_increment')], []);

        $plugin = ColumnDrift::audit($table, $baseline, new PluginSchemaChanges([], [['HOST', 'THOLD_X']]), true);
        $other = ColumnDrift::audit($table, $baseline, PluginSchemaChanges::none(), true);

        self::assertSame(0, $plugin['warnings']);
        self::assertSame(["WARNING Col: 'thold_x', does not exist in default Kadupul.  Plugin possible"], array_slice($other['lines'], 0, 1));
        self::assertSame(1, $other['warnings']);
    }

    public function testIndexesAreDroppedRebuiltAndAddedAsTheOriginalDid(): void
    {
        $index = static fn(string $key, int $seq, string $column, int $nonUnique = 1): BaselineIndex => new BaselineIndex('t', $nonUnique, $key, $seq, $column, 'A', 0, null, null, '', 'BTREE', '');
        $baseline = new AuditBaseline([new BaselineColumn('t', 1, 'a', 'int(10)', 'NO', '', '0', ''), new BaselineColumn('t', 2, 'b', 'int(10)', 'NO', '', '0', '')], [
            $index('ab', 1, 'a'), $index('ab', 2, 'b'), $index('b', 1, 'b'),
        ]);
        $live = static fn(string $key, string $seq, string $column): array => ['Table' => 't', 'Non_unique' => '1', 'Key_name' => $key, 'Seq_in_index' => $seq, 'Column_name' => $column,
            'Collation' => 'A', 'Cardinality' => '0', 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];
        $columns = [['Field' => 'a', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''], ['Field' => 'b', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => '']];
        $table = new LiveTable('t', new TableStatus('MyISAM', 'latin1_swedish_ci', 'Dynamic', 0), $columns, [$live('ab', '1', 'a'), $live('extra', '1', 'b')]);

        $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), true);

        self::assertSame([
            "WARNING Index: 'extra', does not exist in default Kadupul.  Dropping.",
            "WARNING Index: 'ab', has differing number of columns.  Dropping.",
            "ERROR Index: 'b', is missing from 't'",
        ], $audit->findings);
        self::assertSame([DropIndex::class, RebuildIndex::class, RebuildIndex::class], array_map(static fn(object $clause): string => $clause::class, $audit->clauses));
        self::assertSame(
            "ALTER TABLE `t`\n   DROP INDEX extra,\n   DROP INDEX `ab`,\n   ADD INDEX `ab` (`a`,`b`) USING BTREE,\n   ADD INDEX `b` (`b`) USING BTREE,\n   ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=latin1;",
            $audit->alter($table->status)->legacy()
        );
    }

    public function testAnInexpressibleClauseMakesTheTableUnbuildable(): void
    {
        // No USING: the original never closed the column list, and the server refused it.
        $baseline = new AuditBaseline([new BaselineColumn('t', 1, 'a', 'int(10)', 'NO', '', '0', '')], [new BaselineIndex('t', 1, 'a', 1, 'a', 'A', 0, null, null, '', null, '')]);
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'a', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => '']], []);

        $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), false);
        $alter = $audit->alter($table->status);

        self::assertInstanceOf(UnbuildableClause::class, $audit->clauses[0]);
        self::assertSame('ADD INDEX `a` (`a`', $audit->clauses[0]->legacy());
        self::assertFalse($alter->buildable());
        // An unknown charset has no typed form either.
        self::assertFalse((new TableAudit('t', AuditTableStatus::Audited, [], 1, 0, [new DropIndex('x')]))->alter(new TableStatus('InnoDB', 'koi8r_general_ci', 'Dynamic', 0))->buildable());
        self::assertSame(DefaultCharset::Utf8mb4, (new TableAudit('t', AuditTableStatus::Audited, [], 1, 0, [new DropIndex('x')]))->alter(new TableStatus('InnoDB', null, null, null))->charset);
    }

    public function testATableOutsideTheBaselineIsUnknownOrAPlugin(): void
    {
        $table = self::live('thold_data', ['int', 'NO', '', null, '']);
        self::assertSame(AuditTableStatus::Unknown, TableAudit::of($table, AuditBaseline::empty(), PluginSchemaChanges::none(), true)->status);
        self::assertSame(AuditTableStatus::Plugin, TableAudit::of($table, AuditBaseline::empty(), new PluginSchemaChanges(['THOLD_DATA'], []), true)->status);
    }

    public function testTheShippedDumpParses(): void
    {
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));

        self::assertCount(1125, $baseline->columnRows);
        self::assertCount(419, $baseline->indexRows);
        self::assertSame(['data_source_profile_id'], array_map(static fn(BaselineIndex $index): string => $index->columnName, $baseline->index('data_template_data', 'data_source_profile_id')));
        self::assertSame(['data_input_field_id'], array_map(static fn(BaselineIndex $index): string => $index->columnName, $baseline->index('data_template_rrd', 'data_input_field_id')));
        self::assertSame(['class', 'time'], array_map(static fn(BaselineIndex $index): string => $index->columnName, $baseline->index('user_auth_row_cache', 'class_time')));
        self::assertSame(['local_data_id', 'rrd_name', 'time'], array_map(static fn(BaselineIndex $index): string => $index->columnName, $baseline->index('data_source_stats_hourly_cache', 'local_data_id')));
        // mysqldump wrote each table's rows in primary key order under a case-insensitive collation.
        self::assertSame(['graph_template_id', 'PRIMARY', 'user_id'], array_values(array_unique(array_map(static fn(BaselineIndex $index): string => $index->keyName, $baseline->indexes('AGGREGATE_GRAPH_TEMPLATES')))));
    }

    public function testInstalledCdefReferenceIndexesArePreservedByTheShippedAudit(): void
    {
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));
        foreach (['aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $name) {
            $columns = array_map(static fn(BaselineColumn $column): array => [
                'Field' => $column->field, 'Type' => $column->type, 'Null' => $column->null,
                'Key' => $column->key, 'Default' => $column->default, 'Extra' => $column->extra,
            ], $baseline->columns($name));
            $indexes = array_map(static fn(BaselineIndex $index): array => [
                'Table' => $name, 'Non_unique' => (string) $index->nonUnique, 'Key_name' => $index->keyName,
                'Seq_in_index' => (string) $index->seqInIndex, 'Column_name' => $index->columnName,
                'Collation' => $index->collation, 'Cardinality' => '0', 'Sub_part' => $index->subPart,
                'Packed' => $index->packed, 'Null' => $index->null, 'Index_type' => $index->indexType,
                'Comment' => $index->comment,
            ], array_values(array_filter($baseline->indexes($name), static fn(BaselineIndex $index): bool => $index->keyName !== 'kadupul_cdef_reference')));
            // The real primary installer adds this CDEF lookup index. It must
            // remain a supported part of the installed schema during repairs.
            $indexes[] = ['Table' => $name, 'Non_unique' => '1', 'Key_name' => 'kadupul_cdef_reference',
                'Seq_in_index' => '1', 'Column_name' => 'cdef_id', 'Collation' => 'A',
                'Cardinality' => '0', 'Sub_part' => null, 'Packed' => null, 'Null' => 'YES',
                'Index_type' => 'BTREE', 'Comment' => ''];
            $table = new LiveTable($name, new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), $columns, $indexes);
            $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), false);
            self::assertSame(0, $audit->errors, $name . ': the required CDEF index must not be removed');
            self::assertSame(0, $audit->warnings, $name);
            self::assertSame([], $audit->clauses, $name);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unusableDumps(): iterable
    {
        yield 'another table' => ["INSERT INTO `user_auth` VALUES (1,'admin');"];
        yield 'an extended insert' => ["INSERT INTO `table_columns` VALUES ('a',1,'b','int','NO','',NULL,''),('a',2,'c','int','NO','',NULL,'');"];
        yield 'a missing value' => ["INSERT INTO `table_columns` VALUES ('a',1,'b','int','NO','',NULL);"];
        yield 'a sequence that is text' => ["INSERT INTO `table_columns` VALUES ('a','1','b','int','NO','',NULL,'');"];
        yield 'a default that is a number' => ["INSERT INTO `table_columns` VALUES ('a',1,'b','int','NO','',0,'');"];
        yield 'an index row one value short' => ["INSERT INTO `table_indexes` VALUES ('a',0,'PRIMARY',1,'id','A',NULL,NULL,'','BTREE','');"];
        yield 'a function call' => ["INSERT INTO `table_indexes` VALUES ('a',0,'PRIMARY',1,'id','A',SLEEP(1),NULL,NULL,'','BTREE','');"];
    }

    #[DataProvider('unusableDumps')]
    public function testAnyOtherInsertMakesTheDumpUnusable(string $line): void
    {
        try {
            AuditSchemaDump::parse("-- header\n" . $line . "\n");
            self::fail('Expected the dump to be refused');
        } catch (InvalidAuditSchema $invalid) {
            self::assertSame(2, $invalid->lineNumber);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hostileDumps(): iterable
    {
        yield 'a statement after the row' => ["INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');DROP TABLE host;(1);"];
        yield 'a second row smuggled into the tuple' => ["INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'')),(('t',2,'y','int','NO','',NULL,'');"];
        yield 'an escaped closing quote' => ["INSERT INTO `table_columns` VALUES ('t',1,'x\\','int(10)','NO','',NULL,'');"];
        yield 'a comment' => ["INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'') /* x */;"];
        yield 'an unquoted word' => ["INSERT INTO `table_columns` VALUES ('t',1,'x',CHAR(96),'NO','',NULL,'');"];
    }

    #[DataProvider('hostileDumps')]
    public function testALineThatIsMoreThanOneRowOfLiteralsIsRefused(string $line): void
    {
        $this->expectException(InvalidAuditSchema::class);
        AuditSchemaDump::parse($line);
    }

    /** @return iterable<string, array{string}> */
    public static function otherWrites(): iterable
    {
        yield 'INSERT IGNORE' => ["INSERT IGNORE INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');"];
        yield 'REPLACE' => ["REPLACE INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');"];
        yield 'lowercase' => ["insert into `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');"];
        yield 'indented' => ["  INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');"];
        yield 'a tab after INSERT' => ["INSERT\tINTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');"];
        yield 'a versioned comment' => ["/*!40000 INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'') */;"];
    }

    /** Rows written any other way than the one form parsed would otherwise be skipped without a word. */
    #[DataProvider('otherWrites')]
    public function testAnyOtherWayOfWritingRowsIsRefusedNotSkipped(string $line): void
    {
        try {
            AuditSchemaDump::parse("-- header\n/*!40000 ALTER TABLE `table_columns` DISABLE KEYS */;\n" . $line . "\n");
            self::fail('Expected the dump to be refused');
        } catch (InvalidAuditSchema $invalid) {
            self::assertSame(3, $invalid->lineNumber);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function backslashDefaults(): iterable
    {
        yield 'a trailing backslash' => ["'abc\\\\'", 'abc\\'];
        yield 'a backslash before the closing quote' => ["'abc\\\\\\''", "abc\\'"];
    }

    /** The literal the adapter quotes is the decoded value, whole, so its backslash cannot escape the closing quote. */
    #[DataProvider('backslashDefaults')]
    public function testADefaultEndingInABackslashStaysOneLiteral(string $dumped, string $default): void
    {
        $baseline = AuditSchemaDump::parse("INSERT INTO `table_columns` VALUES ('t',1,'a','varchar(20)','NO','',{$dumped},'');");
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'a', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Key' => '', 'Default' => 'x', 'Extra' => '']], []);

        $clauses = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), false)->clauses;

        self::assertCount(1, $clauses);
        self::assertInstanceOf(ModifyColumn::class, $clauses[0]);
        self::assertSame($default, $clauses[0]->spec->default);
        self::assertTrue($clauses[0]->spec->type->sql() === 'varchar(20)' && $clauses[0]->spec->notNull);
    }

    public function testAHostileIndexColumnMakesTheRebuildUnbuildable(): void
    {
        $baseline = AuditSchemaDump::parse("INSERT INTO `table_indexes` VALUES ('t',1,'k',1,'a`), DROP TABLE host, ADD INDEX z (`a','A',0,NULL,NULL,'','BTREE','');");

        $clauses = IndexDrift::audit(new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [], []), $baseline, false)['clauses'];

        self::assertCount(1, $clauses);
        self::assertInstanceOf(UnbuildableClause::class, $clauses[0]);
    }

    /** The added column's own name, type and default are fine; only the column it follows is not. */
    public function testAHostileAfterNameAloneMakesTheAddUnbuildable(): void
    {
        $baseline = AuditSchemaDump::parse(implode("\n", [
            "INSERT INTO `table_columns` VALUES ('t',1,'x` int, DROP TABLE host, ADD `y','int(10)','NO','','0','');",
            "INSERT INTO `table_columns` VALUES ('t',2,'name','varchar(64)','NO','','','');",
        ]));
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'x` int, DROP TABLE host, ADD `y', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => '']], []);

        $clauses = ColumnDrift::audit($table, $baseline, PluginSchemaChanges::none(), false)['clauses'];

        self::assertCount(1, $clauses);
        self::assertInstanceOf(UnbuildableClause::class, $clauses[0]);
        self::assertSame("ADD COLUMN `name` varchar(64) NOT NULL DEFAULT '' AFTER `x` int, DROP TABLE host, ADD `y`", $clauses[0]->legacy());
    }

    /**
     * The file is data even when a value reads as SQL: a default stays one
     * literal for the adapter to quote, and a name, type, EXTRA or USING that
     * would add a clause has no typed form, so its table's ALTER is not sent.
     */
    public function testHostileBaselineValuesStayLiteralOrUnbuildable(): void
    {
        $baseline = AuditSchemaDump::parse(implode("\n", [
            "INSERT INTO `table_columns` VALUES ('t',1,'a','int(10)','NO','','0\\' , DROP TABLE host -- ','');",
            "INSERT INTO `table_columns` VALUES ('t',2,'b` int, DROP TABLE host, ADD `c','int(10)','NO','','0','');",
            "INSERT INTO `table_columns` VALUES ('t',3,'d','int(10) NOT NULL, DROP TABLE host','NO','','0','');",
            "INSERT INTO `table_columns` VALUES ('t',4,'e','int(10)','NO','','0','auto_increment, DROP TABLE host');",
            "INSERT INTO `table_indexes` VALUES ('t',1,'k`, DROP TABLE host, ADD INDEX `z',1,'a','A',0,NULL,NULL,'','BTREE','');",
            "INSERT INTO `table_indexes` VALUES ('t',1,'u',1,'a','A',0,NULL,NULL,'','BTREE; DROP TABLE host','');",
        ]));
        $table = new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'a', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '1', 'Extra' => '']], []);

        $audit = TableAudit::of($table, $baseline, PluginSchemaChanges::none(), false);

        self::assertSame(
            [ModifyColumn::class, UnbuildableClause::class, UnbuildableClause::class, UnbuildableClause::class, UnbuildableClause::class, UnbuildableClause::class],
            array_map(static fn(object $clause): string => $clause::class, $audit->clauses),
        );
        self::assertInstanceOf(ModifyColumn::class, $audit->clauses[0]);
        self::assertSame("0' , DROP TABLE host -- ", $audit->clauses[0]->spec->default);
        self::assertFalse($audit->alter($table->status)?->buildable());
    }

    public function testTypedClausesNameLiveObjectsExactly(): void
    {
        // The baseline matched "HostId" without letter case; the MODIFY names the live column.
        $modify = ColumnDrift::audit(
            new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [['Field' => 'HostId', 'Type' => 'int(10)', 'Null' => 'NO', 'Key' => '', 'Default' => '5', 'Extra' => '']], []),
            new AuditBaseline([new BaselineColumn('t', 1, 'hostid', 'int(10)', 'NO', '', '7', '')], []),
            PluginSchemaChanges::none(),
            false,
        )['clauses'][0];
        self::assertInstanceOf(ModifyColumn::class, $modify);
        self::assertSame(['HostId', "MODIFY COLUMN `hostid` int(10) NOT NULL DEFAULT '7'"], [$modify->spec->name, $modify->legacy()]);

        // in_array() reads the baseline's "1e1" as the live "10", so the
        // original would have dropped `1e1`, which the server does not have.
        $live = ['Table' => 't', 'Non_unique' => '1', 'Key_name' => '10', 'Seq_in_index' => '1', 'Column_name' => 'a',
            'Collation' => 'A', 'Cardinality' => '0', 'Sub_part' => null, 'Packed' => null, 'Null' => '', 'Index_type' => 'BTREE', 'Comment' => ''];
        $rebuild = IndexDrift::audit(
            new LiveTable('t', new TableStatus('InnoDB', self::UTF8, 'Dynamic', 0), [], [$live]),
            new AuditBaseline([], [new BaselineIndex('t', 1, '10', 1, 'a', 'A', 0, null, null, '', 'BTREE', ''), new BaselineIndex('t', 1, '1e1', 1, 'b', 'A', 0, null, null, '', 'BTREE', '')]),
            false,
        )['clauses'];
        self::assertCount(1, $rebuild);
        self::assertInstanceOf(UnbuildableClause::class, $rebuild[0]);
        self::assertSame("DROP INDEX `1e1`,\n   ADD INDEX `1e1` (`b`) USING BTREE", $rebuild[0]->legacy());
    }

    public function testDumpEscapesAreDecoded(): void
    {
        $baseline = AuditSchemaDump::parse("INSERT INTO `table_columns` VALUES ('t',1,'x','varchar(5)','YES','','it\\'s \\\\ \\n','');");

        self::assertSame("it's \\ \n", $baseline->columnRows[0]->default);
    }

    public function testDumpReadsColumnCollationAndStillAcceptsTheOldEightFieldFormat(): void
    {
        $baseline = AuditSchemaDump::parse(implode("\n", [
            "INSERT INTO `table_columns` VALUES ('t',1,'old','int(10)','NO','',NULL,'');",
            "INSERT INTO `table_columns` VALUES ('t',2,'text','varchar(20)','NO','','','', 'utf8mb4_general_ci');",
        ]));

        self::assertNull($baseline->column('t', 'old')?->collation);
        self::assertSame('utf8mb4_general_ci', $baseline->column('t', 'text')?->collation);
        self::assertSame(['t'], $baseline->tableNames());
    }

    public function testShippedAuditBaselineContainsTheColumnCollations(): void
    {
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));

        self::assertNotNull($baseline->column('host', 'hostname')?->collation);
        self::assertContains('data_debug', $baseline->tableNames());
    }

    public function testShippedBoostRunIdIsNullableSoLegacyChildRowsDoNotCollide(): void
    {
        $column = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'))->column('poller_output_boost_processes', 'run_id');

        self::assertNotNull($column);
        self::assertSame('char(32)', $column->type);
        self::assertSame('YES', $column->null);
        self::assertNull($column->default);
    }

    #[DataProvider('freshTimestampColumns')]
    public function testShippedTimestampBaselineHasNoSyntheticExtraAttribute(string $table, string $field): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql');
        self::assertIsString($source);
        $column = AuditSchemaDump::parse($source)->column($table, $field);
        self::assertNotNull($column);
        self::assertSame('', $column->extra);
        self::assertSame('current_timestamp()', $column->default);
    }

    /** @return iterable<string, array{string, string}> */
    public static function freshTimestampColumns(): iterable
    {
        yield 'process start' => ['processes', 'started'];
        yield 'session start' => ['sessions', 'start_time'];
        yield 'permission cache update' => ['user_auth_cache', 'last_update'];
        yield 'row cache update' => ['user_auth_row_cache', 'time'];
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function columnTypes(): iterable
    {
        yield 'int' => ['int(10) unsigned', 'int(10) unsigned'];
        yield 'mysql 8 int' => ['int unsigned', 'int unsigned'];
        yield 'decimal' => ['decimal(10,2)', 'decimal(10,2)'];
        yield 'varchar' => ['varchar(191)', 'varchar(191)'];
        yield 'timestamp' => ['timestamp', 'timestamp'];
        yield 'mediumtext' => ['mediumtext', 'mediumtext'];
        yield 'varchar without a length' => ['varchar', null];
        yield 'enum' => ["enum('a','b')", null];
        yield 'text unsigned' => ['text unsigned', null];
        yield 'an injected clause' => ['int(10), DROP TABLE host', null];
        yield 'the true the script made of an empty type' => ['1', null];
    }

    #[DataProvider('columnTypes')]
    public function testColumnTypesOutsideTheGrammarAreRefused(string $text, ?string $sql): void
    {
        self::assertSame($sql, ColumnType::parse($text)?->sql());
    }

    public function testModesFollowTheOriginalPrecedence(): void
    {
        self::assertSame(AuditMode::Repair, AuditMode::first([AuditMode::Load, AuditMode::Report, AuditMode::Repair]));
        self::assertSame(AuditMode::Report, AuditMode::first([AuditMode::Alters, AuditMode::Report]));
        self::assertNull(AuditMode::first([]));
    }
}
