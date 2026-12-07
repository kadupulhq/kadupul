<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A disabled account must not get a session from any entry point: the
 * remember-me cookie, Web Basic authentication, or the shared transition.
 * Disabling an account from the edit form must revoke what it already holds.
 */

require_once dirname(__DIR__, 3) . '/Helpers/AuthEntryProbe.php';
require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function disabled_account_user(array $override = array()) : array {
	return $override + array(
		'id'                   => 42,
		'username'             => 'alice',
		'realm'                => 0,
		'enabled'              => 'on',
		'locked'               => '',
		'password'             => '',
		'must_change_password' => '',
		'password_change'      => 'on',
	);
}

function disabled_account_cookie_scenario(string $enabled) : array {
	return array(
		'config' => array('auth_method' => 1, 'auth_cache_enabled' => 'on'),
		'users'  => array(disabled_account_user(array('enabled' => $enabled))),
		'cache'  => array(array('user_id' => 42, 'token' => hash('sha512', 'valid-token'), 'hostname' => '192.0.2.10')),
		'cookie' => '42,-1,valid-token',
	);
}

function disabled_account_basic_scenario(array $user) : array {
	return array(
		'config' => array('auth_method' => 2),
		'users'  => array(disabled_account_user($user + array('realm' => 2))),
		'server' => array('REMOTE_USER' => 'alice'),
	);
}

function disabled_account_executed(array $result, string $needle) : array {
	return array_values(array_filter($result['executed'], function (array $row) use ($needle) : bool {
		return strpos($row['sql'], $needle) !== false;
	}));
}

test('a remember-me cookie does not restore a session for a disabled account', function () {
	$result = cacti_test_run_auth_entry_probe(disabled_account_cookie_scenario(''));

	expect($result['session'])->not->toHaveKey('sess_user_id')
		->and($result['events'])->toContain('login_page')
		->and($result['events'])->not->toContain('cookie_set')
		->and(disabled_account_executed($result, 'INSERT INTO user_auth_cache'))->toBe(array());
});

test('a remember-me cookie still restores a session for an enabled account', function () {
	$result = cacti_test_run_auth_entry_probe(disabled_account_cookie_scenario('on'));

	expect($result['session']['sess_user_id'] ?? null)->toBe(42)
		->and($result['events'])->toContain('cookie_set')
		->and($result['page_continued'])->toBeTrue();
});

test('check_auth_cookie returns false for a disabled account', function () {
	$scenario         = disabled_account_cookie_scenario('');
	$scenario['call'] = array('type' => 'check_auth_cookie');

	expect(cacti_test_run_auth_entry_probe($scenario)['return'])->toBeFalse();
});

test('Web Basic authentication refuses a disabled account and stops the request', function () {
	$result = cacti_test_run_auth_entry_probe(disabled_account_basic_scenario(array('enabled' => '')));

	expect($result['session'])->not->toHaveKey('sess_user_id')
		->and($result['events'])->toContain('error_page')
		->and($result['page_continued'])->toBeFalse();
});

test('Web Basic authentication refusing a locked account stops the request', function () {
	$result = cacti_test_run_auth_entry_probe(disabled_account_basic_scenario(array('locked' => 'on')));

	expect($result['session'])->not->toHaveKey('sess_user_id')
		->and($result['page_continued'])->toBeFalse();
});

test('Web Basic authentication still logs in an enabled account', function () {
	$result = cacti_test_run_auth_entry_probe(disabled_account_basic_scenario(array()));

	expect($result['session']['sess_user_id'] ?? null)->toBe(42)
		->and($result['page_continued'])->toBeTrue();
});

test('cacti_auth_transition refuses disabled and unknown accounts', function () {
	$cases = array(
		array('users' => array(disabled_account_user(array('enabled' => ''))), 'expect' => false),
		array('users' => array(), 'expect' => false),
		array('users' => array(disabled_account_user(array('locked' => 'on'))), 'expect' => false),
		array('users' => array(disabled_account_user()), 'expect' => true),
	);

	foreach ($cases as $case) {
		$result = cacti_test_run_auth_entry_probe(array(
			'users' => $case['users'],
			'call'  => array('type' => 'cacti_auth_transition', 'args' => array(42, 'login')),
		));

		expect($result['return'])->toBe($case['expect']);
	}
});

/*
 * The guest account is saved disabled by design, so the login guest fallback
 * must still get through the transition. Nothing else may use that exemption.
 */
function disabled_account_guest_transition(array $user, array $config, string $reason = 'login') : bool {
	return cacti_test_run_auth_entry_probe(array(
		'config' => $config,
		'users'  => array(disabled_account_user($user + array('username' => 'guest'))),
		'call'   => array('type' => 'cacti_auth_transition', 'args' => array(42, $reason)),
	))['return'];
}

test('cacti_auth_transition lets the configured guest log in while it is disabled', function () {
	expect(disabled_account_guest_transition(array('enabled' => ''), array('guest_user' => '42')))->toBeTrue()
		->and(disabled_account_guest_transition(array('enabled' => ''), array('guest_user' => 'guest')))->toBeTrue();
});

test('cacti_auth_transition refuses a locked guest', function () {
	expect(disabled_account_guest_transition(array('enabled' => '', 'locked' => 'on'), array('guest_user' => '42')))->toBeFalse();
});

test('cacti_auth_transition refuses a disabled account that is not the configured guest', function () {
	expect(disabled_account_guest_transition(array('enabled' => ''), array('guest_user' => '3')))->toBeFalse()
		->and(disabled_account_guest_transition(array('enabled' => ''), array()))->toBeFalse();
});

test('cacti_auth_transition keeps the guest exemption off the cookie and Web Basic paths', function () {
	expect(disabled_account_guest_transition(array('enabled' => ''), array('guest_user' => '42'), 'cookie_restore'))->toBeFalse()
		->and(disabled_account_guest_transition(array('enabled' => ''), array('guest_user' => '42'), 'basic_auth'))->toBeFalse();
});

/*
 * user_admin.php runs page code at file scope, so form_save() and the lib/auth.php
 * revocation helpers are lifted out and run in a child with request and
 * database stubs.
 */
function disabled_account_run_user_save(array $request, bool $template = false, string $was_locked = '') : array {
	$root   = dirname(__DIR__, 4);
	$admin  = file_get_contents($root . '/user_admin.php');
	$auth   = file_get_contents($root . '/lib/auth.php');

	$source = <<<'PHP'
<?php
$scenario = json_decode(stream_get_contents(STDIN), true);

$GLOBALS['req']      = $scenario['request'];
$GLOBALS['executed'] = array();
$GLOBALS['saved']    = array();
$GLOBALS['template'] = $scenario['template'];
$GLOBALS['was_locked'] = $scenario['was_locked'];
$_SESSION            = array('sess_user_id' => 1);

function isset_request_var($name) {
	return isset($GLOBALS['req'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['req'][$name] ?? $default;
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return $GLOBALS['req'][$name] ?? '';
}

function get_request_var($name, $default = '') {
	return $GLOBALS['req'][$name] ?? $default;
}

function is_error_message() {
	return false;
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function raise_message($id, $message = '', $level = 0) {
}

function form_input_validate($field_value, $field_name, $regexp_match, $allow_nulls, $custom_message = 3) {
	return $field_value;
}

function input_validate_input_number($value, $variable = '') {
}

function compat_password_hash($password, $algo, $options = array()) {
	return 'hashed';
}

function read_config_option($name, $force = false) {
	return $name == 'admin_user' ? 1 : '';
}

function is_template_account($user_id) {
	return $GLOBALS['template'];
}

function api_plugin_hook_function($name, $parm = null) {
	return $parm;
}

function api_plugin_hook($name) {
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return strpos($sql, 'locked') !== false ? $GLOBALS['was_locked'] : '';
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array();
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['executed'][] = array('sql' => trim(preg_replace('/\s+/', ' ', $sql)), 'params' => $params);

	return true;
}

function sql_save($save, $table) {
	$GLOBALS['saved'][] = $save;

	return $save['id'];
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

PHP;

	$source .= cacti_test_function_source($admin, 'form_save') . "\n\n";
	$source .= cacti_test_function_source($auth, 'user_disable') . "\n\n";
	$source .= cacti_test_function_source($auth, 'reset_user_perms') . "\n\n";

	foreach (array('auth_user_lock_revoke', 'auth_session_epoch_bump') as $function) {
		if (strpos($auth, "\nfunction $function(") !== false) {
			$source .= cacti_test_function_source($auth, $function) . "\n\n";
		}
	}
	$source .= "form_save();\n";
	$source .= "print json_encode(array('executed' => \$GLOBALS['executed'], 'saved' => \$GLOBALS['saved']));\n";

	return cacti_test_run_php_source($source, array('template' => $template, 'was_locked' => $was_locked, 'request' => $request + array(
		'save_component_user' => 1,
		'id'                  => '7',
		'username'            => 'bob',
		'realm'               => '0',
		'password'            => '',
		'password_confirm'    => '',
		'login_opts'          => '1',
	)));
}

test('disabling an account from the edit form revokes its tokens and sessions', function () {
	$result = disabled_account_run_user_save(array('enabled' => ''));

	expect($result['saved'][0]['enabled'])->toBe('')
		->and(disabled_account_executed($result, 'DELETE FROM user_auth_cache WHERE user_id = ?'))->toContain(array('sql' => 'DELETE FROM user_auth_cache WHERE user_id = ?', 'params' => array('7')))
		->and(disabled_account_executed($result, 'DELETE FROM sessions WHERE user_id = ?'))->toContain(array('sql' => 'DELETE FROM sessions WHERE user_id = ?', 'params' => array('7')));
});

test('saving an enabled account from the edit form keeps its sessions', function () {
	$result = disabled_account_run_user_save(array('enabled' => 'on'));

	expect($result['saved'][0]['enabled'])->toBe('on')
		->and(disabled_account_executed($result, 'DELETE FROM sessions'))->toBe(array());
});

test('saving a template or guest account from the edit form keeps its sessions', function () {
	$result = disabled_account_run_user_save(array('enabled' => 'on'), true);

	expect($result['saved'][0]['enabled'])->toBe('')
		->and(disabled_account_executed($result, 'DELETE FROM user_auth_cache'))->toBe(array())
		->and(disabled_account_executed($result, 'DELETE FROM sessions'))->toBe(array());
});

test('locking an account from the edit form ends its sessions and remembered logins', function () {
	$result = disabled_account_run_user_save(array('enabled' => 'on', 'locked' => 'on'));

	expect($result['saved'][0]['locked'])->toBe('on')
		->and(disabled_account_executed($result, 'DELETE FROM user_auth_cache WHERE user_id = ?'))->toContain(array('sql' => 'DELETE FROM user_auth_cache WHERE user_id = ?', 'params' => array('7')))
		->and(disabled_account_executed($result, 'DELETE FROM sessions WHERE user_id = ?'))->toContain(array('sql' => 'DELETE FROM sessions WHERE user_id = ?', 'params' => array('7')))
		->and(disabled_account_executed($result, 'session_epoch'))->toHaveCount(1)
		->and($result['executed'][count($result['executed']) - 1]['params'])->toBe(array('7'));
});

test('an administrator saving an account the failed-login lockout locked ends its sessions', function () {
	$result = disabled_account_run_user_save(array('enabled' => 'on', 'locked' => 'on'), false, 'on');

	expect(disabled_account_executed($result, 'DELETE FROM sessions WHERE user_id = ?'))->toContain(array('sql' => 'DELETE FROM sessions WHERE user_id = ?', 'params' => array('7')))
		->and(disabled_account_executed($result, 'session_epoch'))->toHaveCount(1);
});

test('saving a locked template account keeps its sessions', function () {
	$result = disabled_account_run_user_save(array('enabled' => 'on', 'locked' => 'on'), true);

	expect(disabled_account_executed($result, 'DELETE FROM sessions'))->toBe(array())
		->and(disabled_account_executed($result, 'session_epoch'))->toBe(array());
});

test('unlocking or leaving an account unlocked keeps its sessions', function (string $was) {
	$result = disabled_account_run_user_save(array('enabled' => 'on', 'locked' => ''), false, $was);

	expect(disabled_account_executed($result, 'DELETE FROM sessions'))->toBe(array())
		->and(disabled_account_executed($result, 'session_epoch'))->toBe(array());
})->with(array('was locked' => array('on'), 'was unlocked' => array('')));

test('the failed-login lockout does not end sessions', function () {
	$auth  = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
	$start = strpos($auth, "if (\$failed >= \$max && \$user['locked'] != 'on') {");

	expect($start)->not->toBeFalse();

	$lock = test_php_block_source($auth, "if (\$failed >= \$max && \$user['locked'] != 'on')");

	expect($lock)->toContain("SET `locked` = 'on'")
		->and($lock)->not->toContain('auth_user_lock_revoke')
		->and($lock)->not->toContain('DELETE FROM sessions');
});
