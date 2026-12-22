<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace DataSourceLimitValidationTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

// lib/functions.php cannot be loaded here, since other test files stub its
// functions, so the pattern matrix runs its real functions from source.
// tests/Symfony/DataSourceEditorWorkerSaveTest.php covers what a save stores.
$functions = file_get_contents(dirname(__DIR__, 3) . '/lib/functions.php');
foreach (array('form_input_validate', 'is_error_message', 'data_source_limit_pattern') as $function) {
    eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($functions, $function));
}

function cacti_sizeof($value)
{
    return is_array($value) ? count($value) : 0;
}
function read_config_option($name)
{
    return '';
}
function raise_message(...$args) {}
function cacti_log(...$args) {}

function limit_accepted(array $tokens, string $value): bool
{
    $_SESSION = array();
    form_input_validate($value, 'rrd_minimum', data_source_limit_pattern($tokens), false, 3);

    return !is_error_message();
}

$numbers = array('0', '-5', '2.5', '.5', '5.', '1e3', '-2.5E-3', 'U');
$refused = array('5 x', '0;x', '1U', 'U 0', 'x U', "5\n", '-', '1e', '0x10', ' 0', '+5', 'u');

test('a limit pattern accepts a number or U and nothing around it', function ($value, $expected) {
    foreach (array(array(), array('ifSpeed'), array('ifSpeed', 'ifHighSpeed')) as $tokens) {
        expect(limit_accepted($tokens, $value))->toBe($expected);
    }
})->with(function () use ($numbers, $refused) {
    return array_merge(
        array_map(fn($value) => array($value, true), $numbers),
        array_map(fn($value) => array($value, false), $refused)
    );
});

test('a limit pattern accepts only the interface speed tokens it is given', function ($tokens, $value, $expected) {
    expect(limit_accepted($tokens, $value))->toBe($expected);
})->with(array(
    array(array(), '|query_ifSpeed|', false),
    array(array('ifSpeed'), '|query_ifSpeed|', true),
    array(array('ifSpeed'), '|query_ifHighSpeed|', false),
    array(array('ifSpeed', 'ifHighSpeed'), '|query_ifHighSpeed|', true),
    array(array('ifSpeed'), '|query_ifSpeed| x', false),
    array(array('ifSpeed'), 'x |query_ifSpeed|', false),
    array(array('ifSpeed'), '|query_ifSpeedx', false),
));
