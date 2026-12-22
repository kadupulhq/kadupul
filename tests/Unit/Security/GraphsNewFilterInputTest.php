<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Security\GraphsNewFilterInput;

use RuntimeException;

/*
 * graphs_new.php builds an snmp_index IN() list from stored host_snmp_cache
 * rows. Upstream Cacti #8138 (GHSA-j3px-vw6r-g25x) and #7866. GraphRoutesTest
 * covers the template filter of the graph list.
 */

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/PhpSource.php';

function loadProduction(string $root, string $file, array $functions): void
{
    $source = file_get_contents($root . '/' . $file);
    if ($source === false) {
        throw new RuntimeException('Unreadable ' . $file);
    }
    foreach ($functions as $function) {
        // Test-only: loads this repository's own function source into a private namespace.
        eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, $function));
    }
}

loadProduction($root, 'lib/html_graph.php', array('graphs_new_snmp_index_filter_where'));

function record(string $kind, string $sql, array $params = array()): array
{
    $GLOBALS['sqlLog'][] = array('kind' => $kind, 'sql' => $sql, 'params' => $params);
    foreach ($GLOBALS['sqlRows'] as $pattern => $rows) {
        if (preg_match($pattern, $sql)) {
            return $rows;
        }
    }

    return array();
}

function db_qstr($value)
{
    return "'" . addslashes((string) $value) . "'";
}

function db_fetch_assoc_prepared($sql, $params = array())
{
    return record('fetch', $sql, $params);
}

function cacti_sizeof($array)
{
    return is_array($array) ? count($array) : 0;
}

beforeEach(function () {
    $GLOBALS['sqlLog'] = $GLOBALS['sqlRows'] = array();
});

test('the data query pivot quotes each stored snmp index', function (array $indexes, string $expected) {
    $GLOBALS['sqlRows'] = array(
        '/SELECT DISTINCT snmp_index\s+FROM host_snmp_cache/' => array_map(fn($index) => array('snmp_index' => $index), $indexes),
    );

    $where = graphs_new_snmp_index_filter_where(7, 3, 'eth');

    expect($where)->toContain($expected);
})->with(array(
    'plain indexes' => array(array('1', '12'), "AND snmp_index IN('1', '12')"),
    'quote in an index' => array(array("9' OR '1'='1"), "AND snmp_index IN('9\\' OR \\'1\\'=\\'1')"),
    'backslash in an index' => array(array('a\\', 'b'), "AND snmp_index IN('a\\\\', 'b')"),
));
