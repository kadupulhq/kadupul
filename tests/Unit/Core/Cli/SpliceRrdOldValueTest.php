<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

/**
 * getOldRRDValue() in cli/splice_rrd.php returns the newest stored value at or
 * before a timestamp, or 'NaN' when there is none. It runs here from its
 * shipped source against a real SQLite table and against the flattened array.
 */
final class SpliceRrdOldValueTest extends TestCase
{
    private SQLite3 $database;

    protected function setUp(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/cli/splice_rrd.php');
        self::assertIsString($source);
        if (!function_exists('Kadupul\Tests\SpliceRrd\getOldRRDValue')) {
            eval('namespace Kadupul\Tests\SpliceRrd { function debug($message) {} ' . \test_php_function_source($source, 'getOldRRDValue') . ' }');
        }
        $this->database = new SQLite3(':memory:');
        $this->database->exec('CREATE TABLE dsData (dsid int, cf char(10) NOT NULL, timestamp int, value real NOT NULL, PRIMARY KEY (dsid, cf, timestamp))');
        $this->database->exec("INSERT INTO dsData VALUES (0, 'AVERAGE', 100, 1.5), (0, 'AVERAGE', 200, 2.5), (1, 'AVERAGE', 50, 9.0)");
        $GLOBALS['db'] = $this->database;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['db'], $GLOBALS['use_db']);
    }

    public function testDatabaseLookupReturnsTheNewestValueNotAfterTheTime(): void
    {
        $GLOBALS['use_db'] = true;
        $flat = [];
        self::assertSame(2.5, \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 250));
        self::assertSame(1.5, \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 199));
        self::assertSame(9.0, \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 1, 'AVERAGE', 60));
    }

    public function testDatabaseLookupReportsNanWhenNothingIsStoredBeforeTheTime(): void
    {
        $GLOBALS['use_db'] = true;
        $flat = [];
        self::assertSame('NaN', \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 99));
        self::assertSame('NaN', \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'MAX', 250));
        self::assertSame('NaN', \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 7, 'AVERAGE', 250));
    }

    public function testFlattenedLookupIsUnchangedByTheDatabaseBranchRewrite(): void
    {
        $GLOBALS['use_db'] = false;
        $flat = [0 => ['AVERAGE' => [200 => 2.5, 100 => 1.5]]];
        self::assertSame(1.5, \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 150));
        self::assertSame(2.5, \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 200));
        self::assertSame('NaN', \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'AVERAGE', 250), 'newer than the newest sample');
        self::assertSame('NaN', \Kadupul\Tests\SpliceRrd\getOldRRDValue($flat, 0, 'MAX', 150));
    }
}
