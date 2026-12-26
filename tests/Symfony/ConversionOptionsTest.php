<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConversionOptions;

use Kadupul\Platform\Domain\Schema\ConversionFlag as Flag;
use Kadupul\Platform\Domain\Schema\ConversionOptions;
use Kadupul\Platform\Domain\Schema\ConversionProblem;
use Kadupul\Platform\Domain\Schema\InvalidConversionOptions;
use Kadupul\Platform\Domain\Schema\TableChange;
use Kadupul\Platform\Domain\Schema\TableCharset;
use Kadupul\Platform\Domain\Schema\TableSkip;
use Kadupul\Platform\Domain\Schema\TableStatus;

test('decisions follow the original script', function (?TableStatus $status, array $flags, array $skip, string $size, TableChange|TableSkip $expected): void {
    expect((new ConversionOptions($flags, null, $skip, $size))->decide('t', $status))->toEqual($expected);
})->with('decisions');

dataset('decisions', function (): iterable {
    $myisam = new TableStatus('MyISAM', 'latin1_swedish_ci', 'Fixed', 2);
    $aria = new TableStatus('Aria', 'utf8mb4_unicode_ci', 'Page', 2);
    $innodb = new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 2);
    $compact = new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Compact', 2);
    $limit = '1000000';
    yield 'MyISAM moves to InnoDB' => [$myisam, [Flag::Innodb], [], $limit, new TableChange(false, null, true)];
    yield 'Aria converts but keeps its engine' => [$aria, [Flag::Innodb], [], $limit, new TableChange(false, null, false)];
    yield 'InnoDB needs nothing' => [$innodb, [Flag::Innodb], [], $limit, TableSkip::NothingToChange];
    yield 'a skip-listed MyISAM table still gets a bare ALTER' => [$myisam, [Flag::Innodb], ['t'], $limit, new TableChange(false, null, false)];
    yield 'rebuild never changes the engine' => [$myisam, [Flag::Innodb, Flag::Rebuild], [], $limit, new TableChange(false, null, false)];
    yield 'utf8 converts other collations' => [$myisam, [Flag::Utf8], [], $limit, new TableChange(false, TableCharset::Utf8mb4, false)];
    yield 'utf8 leaves utf8mb4_unicode_ci alone' => [$innodb, [Flag::Utf8], [], $limit, TableSkip::NothingToChange];
    yield 'latin1 converts every real collation' => [$innodb, [Flag::Latin1], [], $limit, new TableChange(false, TableCharset::Latin1, false)];
    yield 'utf8 wins over latin1 in the statement' => [$myisam, [Flag::Utf8, Flag::Latin1], [], $limit, new TableChange(false, TableCharset::Utf8mb4, false)];
    yield 'dynamic converts Compact tables' => [$compact, [Flag::Innodb, Flag::Dynamic], [], $limit, new TableChange(true, null, false)];
    yield 'dynamic never touches Page tables' => [$aria, [Flag::Innodb, Flag::Dynamic], [], $limit, TableSkip::NothingToChange];
    yield 'as many rows as the limit is too many' => [$myisam, [Flag::Innodb], [], '2', TableSkip::TooManyRows];
    yield 'force ignores the limit' => [$myisam, [Flag::Innodb, Flag::Force], [], '2', new TableChange(false, null, true)];
    yield 'an unlisted table has no engine to change' => [null, [Flag::Innodb], [], $limit, TableSkip::NothingToChange];
    yield 'an unlisted table has no collation, so utf8 converts it' => [null, [Flag::Utf8], [], $limit, new TableChange(false, TableCharset::Utf8mb4, false)];
    yield 'zero rows is too many for a zero limit' => [new TableStatus('MyISAM', 'latin1_swedish_ci', 'Fixed', 0), [Flag::Utf8], [], '0', TableSkip::TooManyRows];
    yield 'an unknown row count is below even a zero limit' => [new TableStatus('MyISAM', 'latin1_swedish_ci', 'Fixed', null), [Flag::Utf8], [], '0', new TableChange(false, TableCharset::Utf8mb4, false)];
    yield 'an unlisted table is below even a zero limit' => [null, [Flag::Utf8], [], '0', new TableChange(false, TableCharset::Utf8mb4, false)];
});

test('clauses are in the original order', function (): void {
    expect((new TableChange(true, TableCharset::Utf8mb4, true))->clauses())->toBe(['ROW_FORMAT=Dynamic', 'CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', 'ENGINE=InnoDB'])
        ->and((new TableChange(false, TableCharset::Latin1, false))->clauses())->toBe(['CONVERT TO CHARACTER SET latin1'])
        ->and((new TableChange(false, null, false))->clauses())->toBe([]);
});

test('the failure line keeps the original text', function (): void {
    expect((new TableChange(true, TableCharset::Utf8mb4, true))->legacyFailure('t'))->toBe("FATAL: Conversion of Table 't' Failed.  Command: 'ALTER TABLE `t`  CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, ENGINE=Innodb'")
        ->and((new TableChange(false, null, true))->legacyFailure('t'))->toBe("FATAL: Conversion of Table 't' Failed.  Command: 'ALTER TABLE `t`  ENGINE=Innodb'")
        ->and((new TableChange(true, null, false))->legacyFailure('t'))->toBe("FATAL: Conversion of Table 't' Failed.  Command: 'ALTER TABLE `t` '");
});

test('the summary keeps the original spacing', function (array $flags, string $expected): void {
    expect((new ConversionOptions($flags, null, [], '1000000'))->legacySummary())->toBe($expected);
})->with('summaries');

dataset('summaries', function (): iterable {
    yield 'innodb' => [[Flag::Innodb], 'InnoDB'];
    yield 'utf8' => [[Flag::Utf8], ' utf8'];
    yield 'both' => [[Flag::Innodb, Flag::Utf8], 'InnoDB and  utf8'];
    yield 'latin1 is never named' => [[Flag::Latin1], ''];
});

test('problems are reported in the original order', function (array $flags, ?string $table, array $skip, string $size, ConversionProblem $expected): void {
    expect(fn() => new ConversionOptions($flags, $table, $skip, $size))->toThrow(function (InvalidConversionOptions $invalid) use (&$expected): void {
        expect($invalid->problem)->toBe($expected);
    }, message: 'Expected invalid options');
})->with('problems');

dataset('problems', function (): iterable {
    yield 'table and skip come first' => [[], 't', ['u'], 'x', ConversionProblem::TableAndSkip];
    yield 'then a missing conversion' => [[Flag::Force], null, [], 'x', ConversionProblem::NoConversion];
    yield 'then a size with an exponent' => [[Flag::Innodb], null, [], '1e3', ConversionProblem::Size];
    yield 'or a negative size' => [[Flag::Innodb], null, [], '-1', ConversionProblem::Size];
    yield 'or an empty size' => [[Flag::Innodb], null, [], '', ConversionProblem::Size];
});
