<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\BoostArchiveSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoostArchiveSetTest extends TestCase
{
    public function testCanonicalizesAnOwnedArchiveSet(): void
    {
        $set = new BoostArchiveSet(['poller_output_boost_arch_20', 'poller_output_boost_arch_10']);

        self::assertSame(['poller_output_boost_arch_10', 'poller_output_boost_arch_20'], $set->tables);
        self::assertSame('poller_output_boost_arch_10,poller_output_boost_arch_20', $set->cliArgument());
    }

    public function testTheLargestSetFitsOneArgumentAndTheWorkerInput(): void
    {
        $tables = array_map(
            static fn(int $index): string => substr('poller_output_boost_arch_' . $index . '_' . str_repeat('x', 64), 0, 64),
            range(1, BoostArchiveSet::MAX_TABLES),
        );
        $set = new BoostArchiveSet($tables);

        // Linux limits one argv string to 128 KiB; the partition worker reads at most 131072 bytes.
        self::assertLessThan(131072, strlen('--archive-tables=' . $set->cliArgument()));
        $input = json_encode(['run' => str_repeat('a', 32), 'partition' => 1, 'archives' => $set->tables, 'total_rows' => PHP_INT_MAX, 'data_sources' => PHP_INT_MAX]);
        self::assertLessThanOrEqual(131072, strlen((string) $input));
    }

    public function testTheLegacyParserAndTheMasterClaimUseTheSameLimit(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/tests/Helpers/PhpSource.php';
        if (!function_exists('boost_parse_archive_table_list')) {
            foreach (['boost_is_valid_archive_table', 'boost_parse_archive_table_list'] as $function) {
                eval(test_php_function_source((string) file_get_contents($root . '/lib/boost.php'), $function));
            }
        }
        $names = array_map(static fn(int $index): string => 'poller_output_boost_arch_' . $index, range(1, BoostArchiveSet::MAX_TABLES + 1));

        self::assertCount(BoostArchiveSet::MAX_TABLES, boost_parse_archive_table_list(implode(',', array_slice($names, 0, BoostArchiveSet::MAX_TABLES))));
        self::assertFalse(boost_parse_archive_table_list(implode(',', $names)));
        self::assertStringContainsString('$claim_limit = ' . BoostArchiveSet::MAX_TABLES . ';', (string) file_get_contents($root . '/poller_boost.php'));
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function invalidSets(): iterable
    {
        yield 'empty' => [[]];
        yield 'duplicate' => [['poller_output_boost_arch_10', 'poller_output_boost_arch_10']];
        yield 'live queue' => [['poller_output_boost']];
        yield 'SQL suffix' => [['poller_output_boost_arch_10`; DROP TABLE settings; --']];
        yield 'newline' => [["poller_output_boost_arch_10\n"]];
        yield 'non-string' => [[42]];
        yield 'longer than a database identifier' => [['poller_output_boost_arch_' . str_repeat('a', 40)]];
        yield 'too many' => [array_map(static fn(int $index): string => 'poller_output_boost_arch_' . $index, range(1, 1025))];
    }

    /** @param list<mixed> $tables */
    #[DataProvider('invalidSets')]
    public function testRejectsInvalidArchiveSets(array $tables): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BoostArchiveSet($tables);
    }
}
