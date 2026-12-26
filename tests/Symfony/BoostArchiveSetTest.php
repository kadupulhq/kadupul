<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BoostArchiveSet;

use Kadupul\Graphing\Domain\BoostArchiveSet;

test('canonicalizes an owned archive set', function (): void {
    $set = new BoostArchiveSet(['poller_output_boost_arch_20', 'poller_output_boost_arch_10']);

    expect($set->tables)->toBe(['poller_output_boost_arch_10', 'poller_output_boost_arch_20'])
        ->and($set->cliArgument())->toBe('poller_output_boost_arch_10,poller_output_boost_arch_20');
});

test('the largest set fits one argument and the worker input', function (): void {
    $tables = array_map(
        static fn(int $index): string => substr('poller_output_boost_arch_' . $index . '_' . str_repeat('x', 64), 0, 64),
        range(1, BoostArchiveSet::MAX_TABLES),
    );
    $set = new BoostArchiveSet($tables);

    // Linux limits one argv string to 128 KiB; the partition worker reads at most 131072 bytes.
    expect(strlen('--archive-tables=' . $set->cliArgument()))->toBeLessThan(131072);
    $input = json_encode(['run' => str_repeat('a', 32), 'partition' => 1, 'archives' => $set->tables, 'total_rows' => PHP_INT_MAX, 'data_sources' => PHP_INT_MAX]);
    expect(strlen((string) $input))->toBeLessThanOrEqual(131072);
});

test('the legacy parser and the master claim use the same limit', function (): void {
    $root = dirname(__DIR__, 2);
    require_once $root . '/tests/Helpers/PhpSource.php';
    if (!function_exists('boost_parse_archive_table_list')) {
        foreach (['boost_is_valid_archive_table', 'boost_parse_archive_table_list'] as $function) {
            eval(test_php_function_source((string) file_get_contents($root . '/lib/boost.php'), $function));
        }
    }
    $names = array_map(static fn(int $index): string => 'poller_output_boost_arch_' . $index, range(1, BoostArchiveSet::MAX_TABLES + 1));

    expect(boost_parse_archive_table_list(implode(',', array_slice($names, 0, BoostArchiveSet::MAX_TABLES))))->toHaveCount(BoostArchiveSet::MAX_TABLES)
        ->and(boost_parse_archive_table_list(implode(',', $names)))->toBeFalse()
        ->and((string) file_get_contents($root . '/poller_boost.php'))->toContain('$claim_limit = ' . BoostArchiveSet::MAX_TABLES . ';');
});

dataset('invalid sets', function (): iterable {
    yield 'empty' => [[]];
    yield 'duplicate' => [['poller_output_boost_arch_10', 'poller_output_boost_arch_10']];
    yield 'live queue' => [['poller_output_boost']];
    yield 'SQL suffix' => [['poller_output_boost_arch_10`; DROP TABLE settings; --']];
    yield 'newline' => [["poller_output_boost_arch_10\n"]];
    yield 'non-string' => [[42]];
    yield 'longer than a database identifier' => [['poller_output_boost_arch_' . str_repeat('a', 40)]];
    yield 'too many' => [array_map(static fn(int $index): string => 'poller_output_boost_arch_' . $index, range(1, 1025))];
});

test('rejects invalid archive sets', function (array $tables): void {
    $this->expectException(\InvalidArgumentException::class);
    new BoostArchiveSet($tables);
})->with('invalid sets');
