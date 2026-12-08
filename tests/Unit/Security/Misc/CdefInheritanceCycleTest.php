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

    /* the clauses the answer below relies on */
    foreach (array('type = 5', 'ORDER BY parent_id, sequence') as $clause) {
        if (!str_contains($sql, $clause)) {
            throw new \RuntimeException('The inherited CDEF search lost: ' . $clause);
        }
    }
    preg_match('/IN\(([^)]*)\)/', $sql, $match);
    $rows = array();
    $ids  = array_map('intval', explode(',', str_replace("'", '', $match[1])));
    sort($ids);
    /* ORDER BY parent_id, sequence */
    foreach ($ids as $cdef_id) {
        foreach (cic_items()[$cdef_id] ?? array() as $item) {
            if ($item[0] == 5) {
                $rows[] = array('parent_id' => (string) $cdef_id, 'inherited_id' => (string) $item[1]);
            }
        }
    }

    return $rows;
}

function db_fetch_row_prepared($sql, $params = array())
{
    return array();
}

/* as lib/database.php: a flat list of values, null for none, and an array element is not a value db_qstr() can quote */
function array_to_sql_or($array, $sql_column)
{
    if (end($array) === null) {
        array_pop($array);
    }

    if (cacti_sizeof($array)) {
        return '(' . $sql_column . ' IN(' . implode(',', array_map(__NAMESPACE__ . '\\db_qstr', $array)) . '))';
    }
}

function db_qstr($value)
{
    if (!is_scalar($value) && $value !== null) {
        throw new \TypeError('db_qstr() quotes one value, not ' . gettype($value));
    }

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

    /* each CDEF after the one it includes; the cycle is cut where it closes */
    expect(array_keys($deps['cdef']))->toBe(array(3, 2, 1))
        ->and($deps['graph_template'])->toBe(array(9 => 9));
});

test('exporting lists a CDEF after every CDEF it includes', function (array $items, array $expected) {
    $GLOBALS['cic_items'] = $items;

    expect(array_keys(resolve_dependencies('graph_template', 9, array())['cdef']))->toBe($expected);
})->with(array(
    /* root 1 includes 3 and then 2, and 3 includes 2: 2 must come before 3 */
    'shared include listed after its user' => array(array(1 => array(array(5, '3'), array(5, '2')), 3 => array(array(5, '2')), 2 => array(array(4, 'X'))), array(2, 3, 1)),
    'chain' => array(array(1 => array(array(5, '2')), 2 => array(array(5, '3')), 3 => array(array(5, '4')), 4 => array(array(4, 'X'))), array(4, 3, 2, 1)),
    'diamond' => array(array(1 => array(array(5, '2'), array(5, '3')), 2 => array(array(5, '4')), 3 => array(array(5, '4')), 4 => array(array(4, 'X'))), array(4, 2, 3, 1)),
    'no includes' => array(array(1 => array(array(4, 'X'))), array(1)),
));

test('the inherited CDEF search quotes flat ids like the shipped array_to_sql_or', function () {
    expect(fn() => array_to_sql_or(array(array('cdef_id' => 2)), 'cdef_id'))->toThrow(\TypeError::class)
        ->and(array_to_sql_or(array(2, 3), 'cdef_id'))->toBe("(cdef_id IN('2','3'))")
        ->and(array_to_sql_or(array(), 'cdef_id'))->toBeNull();
});

test('a VDEF cycle renders once around the cycle and is logged', function () {
    $GLOBALS['cic_items'] = array(1 => array(array(1, '1'), array(5, '2')), 2 => array(array(5, '1')));

    expect(get_vdef(1))->toBe('VITEM100,')
        ->and(get_vdef(1, true))->toBe('VITEM100, ')
        ->and($GLOBALS['cic_log'])->toHaveCount(2);
});

/*
 * The shipped lib/cdef.php, lib/vdef.php and lib/export.php in a child
 * process, over the same in-memory item tables, so the cycle guards are
 * measured where they ship.
 */
function cic_native(array $items): array
{
    require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';
    $root = dirname(__DIR__, 4);
    $program = <<<'PHP'
$items = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$GLOBALS['cic_items'] = array();
foreach ($items as $id => $rows) {
    $GLOBALS['cic_items'][(int) $id] = $rows;
}
$GLOBALS['cic_log'] = array();
$GLOBALS['cic_queries'] = 0;
function db_fetch_assoc_prepared($sql, $params = array()) {
    if (str_contains($sql, 'FROM cdef_items') || str_contains($sql, 'FROM vdef_items')) {
        $rows = array();
        foreach ($GLOBALS['cic_items'][$params[0]] ?? array() as $index => $item) {
            $rows[] = array('id' => $params[0] * 100 + $index, 'type' => $item[0], 'value' => $item[1]);
        }
        return $rows;
    }
    return str_contains($sql, 'SELECT cdef_id') ? array(array('cdef_id' => 1)) : array();
}
function db_fetch_assoc($sql) {
    if (++$GLOBALS['cic_queries'] > 20) {
        throw new RuntimeException('inheritance search did not stop');
    }
    foreach (array('type = 5', 'ORDER BY parent_id, sequence') as $clause) {
        if (!str_contains($sql, $clause)) {
            throw new RuntimeException('The inherited CDEF search lost: ' . $clause);
        }
    }
    preg_match('/IN\(([^)]*)\)/', $sql, $match);
    $rows = array();
    $ids = array_map('intval', explode(',', str_replace("'", '', $match[1])));
    sort($ids);
    foreach ($ids as $cdef_id) {
        foreach ($GLOBALS['cic_items'][$cdef_id] ?? array() as $item) {
            if ($item[0] == 5) {
                $rows[] = array('parent_id' => (string) $cdef_id, 'inherited_id' => (string) $item[1]);
            }
        }
    }
    return $rows;
}
function db_fetch_row_prepared($sql, $params = array()) {
    $id = (int) $params[0];
    $item = $GLOBALS['cic_items'][intdiv($id, 100)][$id % 100] ?? null;
    return $item === null ? array() : array('type' => $item[0], 'value' => $item[1]);
}
function db_qstr($value) {
    if (!is_scalar($value) && $value !== null) {
        throw new TypeError('db_qstr() quotes one value, not ' . gettype($value));
    }
    return "'" . $value . "'";
}
function array_to_sql_or($array, $sql_column) {
    if (end($array) === null) {
        array_pop($array);
    }
    if (cacti_sizeof($array)) {
        return '(' . $sql_column . ' IN(' . implode(',', array_map('db_qstr', $array)) . '))';
    }
}
function array_rekey($array, $key, $key_value) {
    return array_column($array, $key_value, $key);
}
function cacti_sizeof($array) { return is_array($array) ? count($array) : 0; }
function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') { $GLOBALS['cic_log'][] = $message; }
function api_plugin_hook_function($name, $param) { return $param; }
require $argv[1] . '/lib/cdef.php';
require $argv[1] . '/lib/vdef.php';
require $argv[1] . '/lib/export.php';
$result = array(
    'cdef' => get_cdef(1),
    'vdef' => get_vdef(1, true),
    'deps' => array_keys(resolve_dependencies('graph_template', 9, array())['cdef'] ?? array()),
    'log' => $GLOBALS['cic_log'],
);
$GLOBALS['nativeChildCoverageMarkers'][] = 'cdef-cycle-resolved';
print json_encode($result);
PHP;
    $process = proc_open(
        child_coverage_command(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $program, $root, json_encode($items, JSON_THROW_ON_ERROR)), $coverage_dir, child_coverage_registration(__FILE__, 'cdef-inheritance-cycle', $items, array('cdef-cycle-resolved'), array('lib/cdef.php', 'lib/vdef.php', 'lib/export.php'), array('lib/cdef.php', 'lib/vdef.php', 'lib/export.php')) + array('collectorPrelude' => 'define("CDEF_INHERITANCE_NATIVE_TEST_COVERAGE", true);')),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    expect(is_resource($process))->toBeTrue();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
    child_coverage_collect($coverage_dir);

    return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
}

test('the shipped resolvers stop at a CDEF or VDEF cycle', function () {
    /* item types: 4 custom string, 5 inherited CDEF or VDEF */
    $result = cic_native(array(1 => array(array(4, 'CURRENT_DATA_SOURCE'), array(5, '2')), 2 => array(array(5, '3')), 3 => array(array(5, '1'))));

    expect($result['cdef'])->toBe('CURRENT_DATA_SOURCE,')
        ->and($result['vdef'])->toBe('CURRENT_DATA_SOURCE, ')
        ->and($result['deps'])->toBe(array(3, 2, 1))
        ->and($result['log'])->toHaveCount(2);
});

test('the shipped export lists a CDEF after every CDEF it includes', function () {
    $result = cic_native(array(1 => array(array(5, '3'), array(5, '2')), 3 => array(array(5, '2')), 2 => array(array(4, 'X'))));

    expect($result['deps'])->toBe(array(2, 3, 1));
});
