<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * A CDEF or VDEF can include another of its kind, and an imported template
 * can make two of them include each other. Rendering the graph and exporting
 * its template must both stop at the cycle. get_cdef(), get_vdef() and
 * resolve_dependencies() run in this namespace over in-memory item tables.
 */

namespace CdefInheritanceCycleTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\get_cdef')) {
    $root = dirname(__DIR__, 4);

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/lib/cdef.php'), 'get_cdef')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/lib/vdef.php'), 'get_vdef')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/lib/export.php'), 'resolve_dependencies')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/lib/functions.php'), 'array_rekey')); // nosemgrep: php.lang.security.eval-use.eval-use
}

/* cdef_id => list of items; type 5 includes the CDEF named by value */
function cic_items(): array
{
    return $GLOBALS['cic_items'];
}

function db_fetch_assoc_prepared($sql, $params = array())
{
    if (str_contains($sql, 'FROM cdef_items') || str_contains($sql, 'FROM vdef_items')) {
        $rows = array();
        foreach (cic_items()[$params[0]] ?? array() as $index => $item) {
            $rows[] = array('id' => $params[0] * 100 + $index, 'type' => $item[0], 'value' => $item[1]);
        }

        return $rows;
    }

    if (str_contains($sql, 'SELECT cdef_id')) {
        return array(array('cdef_id' => 1));
    }

    return array();
}

/* the inherited CDEF search, answered from the same table */
function db_fetch_assoc($sql)
{
    $GLOBALS['cic_queries']++;

    if ($GLOBALS['cic_queries'] > 20) {
        throw new \RuntimeException('inheritance search did not stop');
    }

    preg_match('/IN\(([^)]*)\)/', $sql, $match);
    $rows = array();
    foreach (array_map('intval', explode(',', str_replace("'", '', $match[1]))) as $cdef_id) {
        foreach (cic_items()[$cdef_id] ?? array() as $item) {
            if ($item[0] == 5) {
                $rows[] = array('cdef_id' => (string) $item[1]);
            }
        }
    }

    return $rows;
}

function db_fetch_row_prepared($sql, $params = array())
{
    return array();
}

function array_to_sql_or($array, $sql_column)
{
    return '(' . $sql_column . ' IN(' . implode(',', array_map(fn($value) => "'" . $value . "'", $array)) . '))';
}

function db_qstr($value)
{
    return "'" . $value . "'";
}

function cacti_sizeof($array)
{
    return is_array($array) ? count($array) : 0;
}

function get_vdef_item_name($vdef_item_id)
{
    return 'VITEM' . $vdef_item_id;
}

function get_cdef_item_name($cdef_item_id)
{
    return 'ITEM' . $cdef_item_id;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '')
{
    $GLOBALS['cic_log'][] = $message;
}

function api_plugin_hook_function($name, $param)
{
    return $param;
}

beforeEach(function () {
    $GLOBALS['cic_queries'] = 0;
    $GLOBALS['cic_log']     = array();
});

test('a CDEF cycle renders once around the cycle and is logged', function () {
    $GLOBALS['cic_items'] = array(1 => array(array(4, 'CURRENT_DATA_SOURCE'), array(5, '2')), 2 => array(array(5, '1')));

    expect(get_cdef(1))->toBe('ITEM100,')
        ->and($GLOBALS['cic_log'])->toHaveCount(1);
});

test('a CDEF included twice without a cycle renders both times', function () {
    $GLOBALS['cic_items'] = array(1 => array(array(5, '2'), array(5, '2')), 2 => array(array(4, 'X')));

    expect(get_cdef(1))->toBe('ITEM200,ITEM200')
        ->and($GLOBALS['cic_log'])->toBe(array());
});

test('exporting a graph template stops at a CDEF cycle and lists each CDEF once', function () {
    $GLOBALS['cic_items'] = array(1 => array(array(5, '2')), 2 => array(array(5, '3')), 3 => array(array(5, '1')));

    $deps = resolve_dependencies('graph_template', 9, array());

    expect(array_keys($deps['cdef']))->toEqualCanonicalizing(array(1, 2, 3))
        ->and($deps['graph_template'])->toBe(array(9 => 9));
});

test('a VDEF cycle renders once around the cycle and is logged', function () {
    $GLOBALS['cic_items'] = array(1 => array(array(1, '1'), array(5, '2')), 2 => array(array(5, '1')));

    expect(get_vdef(1))->toBe('VITEM100,')
        ->and(get_vdef(1, true))->toBe('VITEM100, ')
        ->and($GLOBALS['cic_log'])->toHaveCount(2);
});
