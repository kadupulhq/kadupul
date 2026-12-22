<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

function runGraphInputProbe($program, array $arguments = array(), $coverage = null)
{
    $root = dirname(__DIR__, 3);
    $directory = sys_get_temp_dir() . '/graph-input-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    symlink($root . '/lib', $directory . '/lib');
    if ($coverage !== null) {
        $program = 'define("GRAPH_INPUT_TEST_COVERAGE",true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($directory, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';' . $program;
    }
    try {
        $process = proc_open(array_merge(array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $program, $root), $arguments), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            throw new RuntimeException($stderr . $stdout);
        }
        expect($stderr)->toBe('');
        if ($coverage !== null) {
            foreach (glob($directory . '/*.coverage') as $report) {
                $coverage->merge(unserialize(file_get_contents($report)));
            }
        }
        return $stdout;
    } finally {
        unlink($directory . '/lib');
        foreach (glob($directory . '/*.coverage') as $report) {
            unlink($report);
        }
        rmdir($directory);
    }
}

// The page-level method, CSRF, shape and ownership checks of graph_templates_inputs.php
// moved with the page; tests/Symfony/GraphTemplateInputRoutesTest.php and
// GraphTemplateInputEditorTest.php exercise them on the Symfony routes. The graph save
// moved to bin/legacy-graph-editor.php; tests/Symfony/GraphEditorWorkerAccessTest.php
// exercises its input columns and values and the graphs and devices it refuses.

test('graph input SQL rejects untrusted stored columns before further queries', function ($column) {
    $program = <<<'PHP'
require $argv[1] . '/lib/template.php';
function db_fetch_row_prepared(...$args) { return array('column_name' => json_decode($GLOBALS['argv'][2], true), 'graph_template_id' => 2); }
function db_fetch_assoc_prepared(...$args) { throw new Exception('Untrusted identifier reached SQL'); }
if (push_out_graph_input(1, 2, array()) !== false) throw new Exception('Expected rejection');
echo 'REJECTED';
PHP;
    expect(runGraphInputProbe($program, array(json_encode($column)), $this->getTestResultObject()->getCodeCoverage()))->toBe('REJECTED');
})->with(array(
    'expression' => array('text_format, unapproved_expression()'),
    'assignment' => array('text_format = 1 WHERE 1=1 --'),
    'quoted identifier' => array('`text_format`'),
    'wrong field' => array('local_graph_id'),
    'case mismatch' => array('TEXT_FORMAT'),
    'empty' => array(''),
    'null' => array(null),
    'array' => array(array('text_format')),
));

test('graph input propagation uses approved identifiers and bound values', function ($members) {
    $program = <<<'PHP'
require $argv[1] . '/lib/template.php';
function db_fetch_row_prepared(...$args) { return array('column_name' => 'text_format', 'graph_template_id' => 2); }
function cacti_sizeof($value) { return count($value); }
function array_to_sql_or($values, $column) { return $column . ' IN (' . implode(',', array_map('intval', $values)) . ')'; }
function db_fetch_assoc_prepared($sql, $parameters) {
    if (strpos($sql, 'graph_template_input_defs') !== false) return array(array('graph_template_item_id' => 3));
    if (strpos($sql, 'SELECT local_graph_id,`text_format`') === false || $parameters !== array(2)) throw new Exception('Unsafe SELECT');
    return array(array('local_graph_id' => 4, 'text_format' => "a' OR 1=1 --"));
}
function db_execute_prepared($sql, $parameters) {
    if (strpos($sql, 'SET `text_format` = ?') === false || $parameters !== array("a' OR 1=1 --", 4, 5)) throw new Exception('Unsafe UPDATE');
    echo 'BOUND';
}
push_out_graph_input(1, 5, json_decode($argv[2], true));
PHP;
    expect(runGraphInputProbe($program, array(json_encode($members)), $this->getTestResultObject()->getCodeCoverage()))->toBe('BOUND');
})->with(array('no new members' => array(array()), 'new members' => array(array(6))));

test('XML graph input identifiers are checked before any database access', function ($column, $valid) {
    $program = <<<'PHP'
require $argv[1] . '/lib/import.php';
function db_fetch_cell_prepared(...$args) { echo 'ACCEPTED'; exit; }
$xml = array('inputs' => array(array('column_name' => json_decode($argv[2], true))));
$cache = array();
if (xml_to_graph_template('hash', $xml, $cache, '1.0') !== false) throw new Exception('Invalid import accepted');
echo 'REJECTED';
PHP;
    expect(runGraphInputProbe($program, array(json_encode($column)), $this->getTestResultObject()->getCodeCoverage()))->toBe($valid ? 'ACCEPTED' : 'REJECTED');
})->with(array(
    array('text_format', true),
    array('text&#95;format', true),
    array('text_format, unexpected()', false),
    array('local_graph_id', false),
    array(array('text_format'), false),
    array(null, false),
));

test('template duplication rejects poisoned graph input rows before persistence', function () {
    $program = <<<'PHP'
require $argv[1] . '/lib/api_graph.php';
function cacti_sizeof($value) { return count($value); }
function db_fetch_row_prepared(...$args) { return array('id' => 2, 'name' => 'template'); }
function db_fetch_assoc_prepared($sql, $params) {
    return strpos($sql, 'FROM graph_template_input') !== false ? array(array('column_name' => 'unapproved()')) : array();
}
function sql_save(...$args) { throw new Exception('Invalid input reached persistence'); }
if (api_duplicate_graph(0, 2, 'copy') !== false) throw new Exception('Invalid clone accepted');
echo 'REJECTED';
PHP;
    expect(runGraphInputProbe($program, array(), $this->getTestResultObject()->getCodeCoverage()))->toBe('REJECTED');
});

test('graph input rendering checks stored identifiers before SELECT construction', function ($column, $valid) {
    $program = <<<'PHP'
require $argv[1] . '/lib/html_form_template.php';
function cacti_sizeof($value) { return count($value); }
function db_fetch_assoc_prepared(...$args) { return array(array('column_name' => $GLOBALS['argv'][2], 'id' => 7)); }
function db_fetch_row_prepared($sql, $params) {
    if (strpos($sql, 'SELECT gti.`text_format`, gti.id') === false) throw new Exception('Unsafe rendering SELECT');
    echo 'BOUND'; exit;
}
function __($text, ...$args) { return $text; }
function raise_message_javascript(...$args) {}
function cacti_log(...$args) {}
function get_client_addr() { return '127.0.0.1'; }
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
draw_nontemplated_fields_graph_item(2, 0);
PHP;
    expect(runGraphInputProbe($program, array($column), $this->getTestResultObject()->getCodeCoverage()))->toBe($valid ? 'BOUNDSTATUS:200' : 'STATUS:400');
})->with(array(array('text_format', true), array('text_format, unapproved()', false), array('local_graph_id', false)));
