<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

beforeEach(function () {
    $GLOBALS['config'] = array('is_web' => false, 'config_options_array' => array('allow_unsafe_metachars' => '', 'log_validation' => ''));
    $_SESSION = array();
    $_REQUEST = array();
    $GLOBALS['_CACTI_REQUEST'] = array();
    $_GET = array();
    $_POST = array();
    $_SERVER['SCRIPT_NAME'] = 'sort-contract.php';
});

test('sanitize_sql_column() allows valid columns', function () {
	expect(sanitize_sql_column('hostname'))->toBe('hostname');
	expect(sanitize_sql_column('host.id'))->toBe('host.id');
	expect(sanitize_sql_column('ua.full_name'))->toBe('ua.full_name');
});

test('sanitize_sql_column() strips malicious characters', function () {
	expect(sanitize_sql_column("hostname; DROP TABLE users"))->toBe('hostnameDROPTABLEusers');
	expect(sanitize_sql_column("id` OR 1=1 --"))->toBe('idOR11');
	expect(sanitize_sql_column("user_auth.locked"))->toBe('user_auth.locked');
});

test('sanitize_sql_column() handles non-string inputs safely', function () {
	expect(sanitize_sql_column(['a', 'b']))->toBe(''); // Non-scalar input is rejected without a conversion warning.
	expect(sanitize_sql_column(null))->toBe('');
	expect(sanitize_sql_column(123))->toBe('123');
});

test('update_order_string() enforces ASC/DESC direction', function () {

	$_SESSION['valid_sort_columns'][get_order_string_page(false)] = array('hostname');
	set_request_var('sort_column', 'hostname');
	set_request_var('sort_direction', 'ASC; --');
	update_order_string();

	$order = get_order_string();
	expect($order)->toContain('ASC');
	expect($order)->not->toContain(';');
	expect($order)->not->toContain('--');
});

test('update_order_string() handles multi-column sorting', function () {
    $page = get_order_string_page(false);
    $_SESSION['sort_data'][$page] = ['col1' => 'ASC', 'removed' => 'DESC'];
    set_request_var('sort_column', 'col2');
    set_request_var('sort_direction', 'DESC');
    set_request_var('add', 'true');
    update_order_string();

    expect(get_order_string(['col1', 'col2']))->toBe('ORDER BY `col1` ASC, `col2` DESC');
    expect($_SESSION['sort_data'][$page])->toBe(['col1' => 'ASC', 'col2' => 'DESC']);

    // A new request starts the table counter over, so model pagination with its next key.
    $_SESSION['sort_data'][get_order_string_page(false)] = $_SESSION['sort_data'][$page];
    $_REQUEST = $GLOBALS['_CACTI_REQUEST'] = [];
    expect(get_order_string(['col1', 'col2']))->toBe('ORDER BY `col1` ASC, `col2` DESC');
});

test('update_order_string() uses session allowlist', function () {

	$page = get_order_string_page(false);
	$_SESSION['valid_sort_columns'][$page] = ['hostname', 'description'];

	set_request_var('sort_column', 'secret_column');
	set_request_var('sort_direction', 'ASC');
	update_order_string();

	$order = get_order_string();
	expect($order)->not->toContain('secret_column');

	$_SESSION['valid_sort_columns'][get_order_string_page(false)] = ['hostname', 'description'];
	set_request_var('sort_column', 'description');
	update_order_string();
	$order = get_order_string();
	expect($order)->toContain('description');
});

test('get_order_string() fallback sanitization works', function () {
    set_request_var('sort_column', 'dangerous` column');
    set_request_var('sort_direction', 'ASC');
    expect(get_order_string())->toBe('');

    // Without a registered list, a plain column still sorts and an expression does not.
    set_request_var('sort_column', 'description');
    set_request_var('sort_direction', 'DESC');
    expect(get_order_string())->toBe('ORDER BY `description` DESC');
    set_request_var('sort_column', 'SLEEP(1)');
    expect(get_order_string())->toBe('');

    $page = get_order_string_page(false);
    $_SESSION['sort_data'][$page] = ['retired' => 'DESC'];
    set_request_var('sort_column', ['id']);
    expect(get_order_string(['description', 'id']))->toBe('ORDER BY `description` ASC');
    expect($_SESSION['sort_data'][$page])->toBe(['description' => 'ASC']);
});
