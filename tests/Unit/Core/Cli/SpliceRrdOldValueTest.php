<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Core\Cli\SpliceRrdOldValue;

use SQLite3;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

// getOldRRDValue() in cli/splice_rrd.php returns the newest stored value at or
// before a timestamp, or 'NaN' when there is none. It runs here from its
// shipped source against a real SQLite table and against the flattened array.

beforeEach(function (): void {
    $source = file_get_contents(dirname(__DIR__, 4) . '/cli/splice_rrd.php');
    expect($source)->toBeString();
    if (!function_exists('Kadupul\Tests\SpliceRrd\getOldRRDValue')) {
        eval('namespace Kadupul\Tests\SpliceRrd { function debug($message) {} ' . \test_php_function_source($source, 'getOldRRDValue') . ' }');
    }
    $this->database = new SQLite3(':memory:');
    $this->database->exec('CREATE TABLE dsData (dsid int, cf char(10) NOT NULL, timestamp int, value real NOT NULL, PRIMARY KEY (dsid, cf, timestamp))');
    $this->database->exec("INSERT INTO dsData VALUES (0, 'AVERAGE', 100, 1.5), (0, 'AVERAGE', 200, 2.5), (1, 'AVERAGE', 50, 9.0)");
    $GLOBALS['db'] = $this->database;
});

afterEach(function (): void {
    unset($GLOBALS['db'], $GLOBALS['use_db']);
});

test('database lookup returns the newest value not after the time', function (): void {
    $GLOBALS['use_db'] = true;
    $flat = [];
    expect(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 250))->toBe(2.5)
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 199))->toBe(1.5)
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 1, 'AVERAGE', 60))->toBe(9.0);
});

test('database lookup reports nan when nothing is stored before the time', function (): void {
    $GLOBALS['use_db'] = true;
    $flat = [];
    expect(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 99))->toBe('NaN')
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'MAX', 250))->toBe('NaN')
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 7, 'AVERAGE', 250))->toBe('NaN');
});

test('flattened lookup is unchanged by the database branch rewrite', function (): void {
    $GLOBALS['use_db'] = false;
    $flat = [0 => ['AVERAGE' => [200 => 2.5, 100 => 1.5]]];
    expect(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 150))->toBe(1.5)
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 200))->toBe(2.5)
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 250))->toBe('NaN', 'newer than the newest sample')
        ->and(\Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'MAX', 150))->toBe('NaN');
});
