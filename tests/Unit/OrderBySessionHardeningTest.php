<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$htmlUtilitySource = file_get_contents(__DIR__ . '/../../lib/html_utility.php');

test('sort order uses normalized column helper before session sql generation', function () use ($htmlUtilitySource) {
	expect($htmlUtilitySource)->toContain('function cacti_normalize_sort_column($column)');
	expect($htmlUtilitySource)->toContain('cacti_build_sort_fragment($column, $direction)');
});

test('get_order_string normalizes, validates and builds the sort fragment', function () {
    require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
    $code = <<<'PHP'
        chdir($argv[1]);
        require 'lib/functions.php';
        require 'lib/html_utility.php';
        $_SERVER['SCRIPT_NAME'] = 'sorting.php';
        $page = get_order_string_page(false);
        $_SESSION['sort_data'][$page] = ['name' => 'DESC', 'retired' => 'ASC', 'id' => 'invalid'];
        $_SESSION['sort_string'][$page] = 'ORDER BY retired ASC';
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE items (id INTEGER, name TEXT)");
        $db->exec("INSERT INTO items VALUES (3, 'b'), (1, 'a'), (2, 'b')");
        $sql = 'SELECT id FROM items ' . get_order_string(['name', 'id']);
        echo json_encode($db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        PHP;
    $result = test_php_run([PHP_BINARY, '-r', $code, dirname(__DIR__, 2)]);
    expect($result['status'])->toBe(0, $result['err'])
        ->and($result['out'])->toBe('[2,3,1]');
});
