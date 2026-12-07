<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace BoostRowBudgetDatabase;

use PDO;
use RuntimeException;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

$budget_source = file_get_contents(dirname(__DIR__, 2) . '/poller_boost.php');
if ($budget_source === false) {
    throw new RuntimeException('Cannot read the Boost poller.');
}
// The production claim steps, in the order boost_prepare_process_table() applies them.
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($budget_source, 'boost_claim_archive_prefix'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($budget_source, 'boost_claim_row_budget'));

function db_fetch_cell(string $sql): mixed
{
    $GLOBALS['row_budget_contract']['counts'][] = $sql;

    // Like the legacy helper, a failed query reads as false.
    $statement = $GLOBALS['row_budget_contract']['db']->query($sql);

    return $statement === false ? false : $statement->fetchColumn();
}

function cacti_log(string $message): void
{
    $GLOBALS['row_budget_contract']['log'][] = $message;
}

/** A disposable schema holding the shipped live table and archives made from it, as rotation makes them. */
function archives(array $rows): PDO
{
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        throw new RuntimeException('KADUPUL_TEST_MYSQL_DSN is required for the disposable database contract.');
    }
    // Creating a schema needs the administrative account where CI provides one.
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $db = new PDO($dsn, getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $schema = 'boost_budget_' . bin2hex(random_bytes(6));
    $db->exec('CREATE DATABASE `' . $schema . '`');
    $db->exec('USE `' . $schema . '`');
    $GLOBALS['row_budget_contract'] = ['db' => $db, 'schema' => $schema, 'counts' => [], 'log' => []];
    // The shipped definition uses a zero timestamp default.
    $db->exec("SET SESSION sql_mode = ''");
    expect(preg_match('/^CREATE TABLE `poller_output_boost` \(.*?^\) ENGINE=InnoDB ROW_FORMAT=Dynamic;/ms', (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'), $ddl))->toBe(1);
    $db->exec($ddl[0]);
    foreach ($rows as $table => $count) {
        $db->exec('CREATE TABLE `' . $table . '` LIKE poller_output_boost');
        $insert = $db->prepare('INSERT INTO `' . $table . '` (local_data_id, rrd_name, time, output) VALUES (?, ?, FROM_UNIXTIME(?), ?)');
        for ($i = 0; $i < $count; $i++) {
            $insert->execute([$i + 1, 'value', 1700000000 + $i * 300, '1']);
        }
    }

    return $db;
}

function claim(int $budget): array
{
    $db = $GLOBALS['row_budget_contract']['db'];
    $tables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'poller\\_output\\_boost\\_arch\\_%' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $GLOBALS['row_budget_contract']['counts'] = [];
    $claimed = boost_claim_row_budget(boost_claim_archive_prefix(array_combine($tables, $tables), false), $budget);

    return $claimed === false ? [false] : array_values($claimed);
}

afterEach(function () {
    if (isset($GLOBALS['row_budget_contract']['schema'])) {
        $GLOBALS['row_budget_contract']['db']->exec('DROP DATABASE IF EXISTS `' . $GLOBALS['row_budget_contract']['schema'] . '`');
    }
    unset($GLOBALS['row_budget_contract']);
});

test('a backlog over the row budget is claimed oldest first, whole tables at a time, until it drains', function () {
    $sizes = ['poller_output_boost_arch_1700000300' => 5, 'poller_output_boost_arch_1700000600' => 5, 'poller_output_boost_arch_1700000900' => 2, 'poller_output_boost_arch_1700001200' => 5];
    $db = archives($sizes);

    // Each run claims what fits in 8 rows, and always at least its oldest archive.
    $runs = [];
    while (($claimed = claim(8)) !== []) {
        expect($claimed)->not->toContain(false);
        $runs[] = $claimed;
        foreach ($claimed as $table) {
            $db->exec('DROP TABLE `' . $table . '`');
        }
    }

    expect($runs)->toBe([
        ['poller_output_boost_arch_1700000300'],
        ['poller_output_boost_arch_1700000600', 'poller_output_boost_arch_1700000900'],
        ['poller_output_boost_arch_1700001200'],
    ])
        // Every archive is claimed exactly once, in name order.
        ->and(array_merge(...$runs))->toBe(array_keys($sizes));
});

test('an oldest archive larger than the budget is still claimed, and its count stops one row past the budget', function () {
    archives(['poller_output_boost_arch_1700000300' => 40, 'poller_output_boost_arch_1700000600' => 1]);

    expect(claim(8))->toBe(['poller_output_boost_arch_1700000300'])
        ->and($GLOBALS['row_budget_contract']['counts'])->toHaveCount(1)
        ->and($GLOBALS['row_budget_contract']['db']->query($GLOBALS['row_budget_contract']['counts'][0])->fetchColumn())->toBe(9);
});

test('a backlog within the budget is claimed whole, and a zero budget claims without counting', function () {
    archives(['poller_output_boost_arch_1700000300' => 3, 'poller_output_boost_arch_1700000600' => 0, 'poller_output_boost_arch_1700000900' => 4]);

    expect(claim(8))->toHaveCount(3)
        ->and(claim(0))->toHaveCount(3)
        ->and($GLOBALS['row_budget_contract']['counts'])->toBe([]);
});

test('an archive that cannot be counted stops the claim', function () {
    $db = archives(['poller_output_boost_arch_1700000300' => 3]);
    $db->exec('CREATE VIEW `poller_output_boost_arch_1700000600` AS SELECT 1 AS missing FROM poller_output_boost_arch_1700000300');
    $db->exec('DROP TABLE poller_output_boost_arch_1700000300');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

    expect(claim(8))->toBe([false])
        ->and($GLOBALS['row_budget_contract']['log'])->toBe(['ERROR: Boost could not count the rows of archive table: poller_output_boost_arch_1700000600']);
});
