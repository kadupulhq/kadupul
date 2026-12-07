<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Unit\Core\Rrd\BoostArchiveOwnership;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

$root = dirname(__DIR__, 4);
foreach (['boost_is_valid_archive_table', 'boost_parse_archive_table_list'] as $function) {
    eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/lib/boost.php'), $function));
}
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/poller_boost.php'), 'boost_drop_owned_archives'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/poller_boost.php'), 'boost_rotate_output_table'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/poller_boost.php'), 'boost_kill_running_processes'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/poller_boost.php'), 'boost_get_rrd_metadata_batch'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/poller_boost.php'), 'boost_claim_archive_prefix'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents($root . '/lib/data_query.php'), 'data_query_remove_disabled_items'));

function cacti_sizeof(mixed $value): int
{
    return is_array($value) ? count($value) : 0;
}

function time(): int
{
    return 1700000000;
}

function cacti_log(string $message, mixed ...$arguments): void
{
    $GLOBALS['boost_ownership_log'][] = $message;
}

function db_execute(string $sql): bool
{
    $GLOBALS['boost_ownership_sql'][] = $sql;

    if (($GLOBALS['boost_ownership_mode'] ?? '') === 'create-failure' && str_starts_with($sql, 'CREATE TABLE')) {
        return false;
    }
    if (($GLOBALS['boost_ownership_mode'] ?? '') === 'rename-failure' && str_starts_with($sql, 'RENAME TABLE')) {
        return false;
    }

    return ($GLOBALS['boost_ownership_execute'] ?? true) === true;
}

function db_execute_prepared(string $sql, mixed ...$arguments): bool
{
    $GLOBALS['boost_ownership_sql'][] = $sql;

    return true;
}

function db_table_exists(string $table): bool
{
    return in_array($table, $GLOBALS['boost_ownership_tables'] ?? [], true);
}

function db_fetch_assoc_prepared(string $sql, array $params): array|false
{
    if (str_contains($sql, 'poller_output_boost_local_data_ids')) {
        $GLOBALS['boost_ownership_prepared_reads'][] = array($sql, $params);

        return $GLOBALS['boost_ownership_metadata'];
    }

    return $GLOBALS['boost_ownership_processes'];
}

function cacti_process_still_running(int|string $pid): bool
{
    return $GLOBALS['boost_ownership_mode'] === 'stuck'
        || !isset($GLOBALS['boost_ownership_signalled'][(string) $pid]);
}

function cacti_process_kill(int|string $pid, int $signal, string $environment): bool
{
    if ($GLOBALS['boost_ownership_mode'] === 'denied') {
        return false;
    }
    $GLOBALS['boost_ownership_signalled'][(string) $pid] = true;

    return true;
}

function cacti_process_kill_denied(int|string $pid): bool
{
    return $GLOBALS['boost_ownership_mode'] === 'denied';
}

function unregister_process(mixed ...$arguments): void
{
    $GLOBALS['boost_ownership_unregistered'][] = $arguments;
}

function hrtime(bool $asNumber = false): int
{
    $GLOBALS['boost_ownership_clock'] += 1000000000;

    return $GLOBALS['boost_ownership_clock'];
}

function usleep(int $microseconds): void {}

beforeEach(function (): void {
    $GLOBALS['boost_ownership_log'] = [];
    $GLOBALS['boost_ownership_sql'] = [];
    $GLOBALS['boost_ownership_execute'] = true;
    $GLOBALS['boost_ownership_mode'] = '';
    $GLOBALS['boost_ownership_tables'] = [];
    $GLOBALS['boost_ownership_processes'] = [];
    $GLOBALS['boost_ownership_metadata'] = [];
    $GLOBALS['boost_ownership_prepared_reads'] = [];
    $GLOBALS['boost_ownership_signalled'] = [];
    $GLOBALS['boost_ownership_unregistered'] = [];
    $GLOBALS['boost_ownership_clock'] = 0;
});

test('archive ownership is canonical, bounded and rejects ambiguous identifiers', function (): void {
    expect(boost_parse_archive_table_list('poller_output_boost_arch_b,poller_output_boost_arch_a'))
        ->toBe(['poller_output_boost_arch_a', 'poller_output_boost_arch_b'])
        ->and(boost_parse_archive_table_list('poller_output_boost_arch_a,poller_output_boost_arch_a'))->toBeFalse()
        ->and(boost_parse_archive_table_list('poller_output_boost'))->toBeFalse()
        ->and(boost_parse_archive_table_list('poller_output_boost_arch_a`;DROP TABLE settings'))->toBeFalse()
        ->and(boost_parse_archive_table_list('poller_output_boost_arch_' . str_repeat('a', 40)))->toBeFalse()
        ->and(boost_parse_archive_table_list(implode(',', array_map(static fn(int $i): string => 'poller_output_boost_arch_' . $i, range(1, 1025)))))->toBeFalse();
});

test('a completed run drops its exact canonical ownership in one DDL statement', function (): void {
    expect(boost_drop_owned_archives(['poller_output_boost_arch_b', 'poller_output_boost_arch_a']))->toBeTrue()
        ->and($GLOBALS['boost_ownership_sql'])->toBe([
            'DROP TABLE IF EXISTS `poller_output_boost_arch_a`, `poller_output_boost_arch_b`',
        ]);
});

test('invalid ownership and failed DDL fail closed', function (): void {
    expect(boost_drop_owned_archives(['poller_output_boost']))->toBeFalse()
        ->and($GLOBALS['boost_ownership_sql'])->toBe([]);

    $GLOBALS['boost_ownership_execute'] = false;
    expect(boost_drop_owned_archives(['poller_output_boost_arch_a']))->toBeFalse()
        ->and($GLOBALS['boost_ownership_sql'])->toBe(['DROP TABLE IF EXISTS `poller_output_boost_arch_a`']);
});

test('rotation skips retained names and swaps the live table atomically', function (): void {
    $GLOBALS['boost_ownership_tables'] = ['poller_output_boost_arch_1700000000'];

    expect(boost_rotate_output_table())->toBe('poller_output_boost_arch_1700000001')
        ->and($GLOBALS['boost_ownership_sql'])->toBe([
            'CREATE TABLE `poller_output_boost_1700000001` LIKE poller_output_boost',
            'RENAME TABLE poller_output_boost TO `poller_output_boost_arch_1700000001`, `poller_output_boost_1700000001` TO poller_output_boost',
        ]);
});

test('rotation leaves the live table in place after unexplained DDL failures', function (string $mode): void {
    $GLOBALS['boost_ownership_mode'] = $mode;
    $GLOBALS['boost_ownership_tables'] = ['poller_output_boost'];

    expect(boost_rotate_output_table())->toBeFalse();
    if ($mode === 'rename-failure') {
        expect($GLOBALS['boost_ownership_sql'])->toContain('DROP TABLE IF EXISTS `poller_output_boost_1700000000`');
    } else {
        expect($GLOBALS['boost_ownership_sql'])->toHaveCount(1);
    }
})->with(['create-failure', 'rename-failure']);

test('a new master claims archives only after stale workers have exited', function (): void {
    $GLOBALS['boost_ownership_mode'] = 'exits';
    $GLOBALS['boost_ownership_processes'] = [[
        'pid' => 123,
        'tasktype' => 'boost',
        'taskname' => 'child',
        'taskid' => 1,
    ]];

    expect(boost_kill_running_processes())->toBeTrue()
        ->and($GLOBALS['boost_ownership_unregistered'])->toHaveCount(1);
});

test('a live or unsignalable stale worker keeps archive ownership fenced', function (string $mode): void {
    $GLOBALS['boost_ownership_mode'] = $mode;
    $GLOBALS['boost_ownership_processes'] = [[
        'pid' => 123,
        'tasktype' => 'boost',
        'taskname' => 'child',
        'taskid' => 1,
    ]];

    expect(boost_kill_running_processes())->toBeFalse()
        ->and($GLOBALS['boost_ownership_unregistered'])->toBe([])
        ->and(implode("\n", $GLOBALS['boost_ownership_log']))->toContain('leaving it registered');
})->with(['stuck', 'denied']);

test('orphan removal clears the live queue and leaves archived rows under run ownership', function (): void {
    data_query_remove_disabled_items([7, 11]);

    expect($GLOBALS['boost_ownership_sql'])->toHaveCount(2)
        ->and($GLOBALS['boost_ownership_sql'][0])->toContain('DELETE FROM poller_item')
        ->and($GLOBALS['boost_ownership_sql'][1])->toContain('DELETE FROM poller_output_boost')
        ->and(implode("\n", $GLOBALS['boost_ownership_sql']))->not->toContain('poller_output_boost_arch');
});

test('worker metadata is loaded once per range in the database order of each source', function (): void {
    $GLOBALS['boost_ownership_metadata'] = [
        ['local_data_id' => 7, 'data_source_name' => 'z', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd'],
        ['local_data_id' => 7, 'data_source_name' => 'a', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd'],
        ['local_data_id' => 7, 'data_source_name' => 'a', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd'],
        ['local_data_id' => 11, 'data_source_name' => 'z', 'rrd_name' => 'z', 'rrd_path' => '/rra/11.rrd'],
        ['local_data_id' => 11, 'data_source_name' => 'a', 'rrd_name' => '', 'rrd_path' => '/rra/11.rrd'],
    ];

    expect(boost_get_rrd_metadata_batch(3, 11, 2))->toBe([
        7 => ['rrd_path' => '/rra/7.rrd', 'rrd_template' => 'z:a'],
        11 => ['rrd_path' => '/rra/11.rrd', 'rrd_template' => 'z'],
    ])->and($GLOBALS['boost_ownership_prepared_reads'][0][1])->toBe(['', 2, 3, 11]);

    $GLOBALS['boost_ownership_metadata'] = false;
    expect(boost_get_rrd_metadata_batch(3, 11, 2))->toBeFalse();
});

test('a run claims the oldest archives that fit one child argument', function (bool $windows, int $count, int $expected): void {
    $tables = [];
    foreach (range(1, $count) as $index) {
        $name = 'poller_output_boost_arch_' . (1700000000 + $index);
        $tables[$name] = $name;
    }
    $claimed = boost_claim_archive_prefix($tables, $windows);

    expect(array_keys($claimed))->toBe(array_slice(array_keys($tables), 0, $expected))
        ->and(strlen('--archive-tables=' . implode(',', $claimed)))->toBeLessThan($windows ? 32767 - 4096 : 131072)
        ->and(boost_parse_archive_table_list(implode(',', $claimed)))->toBe(array_values($claimed));
})->with([
    'all fit' => [false, 3, 3],
    'ownership limit' => [false, 1500, 1024],
    'Windows command line' => [true, 1024, 682],
    'Windows small backlog' => [true, 600, 600],
]);
