<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * On Windows the data input, data query script, ping and SNMP commands run
 * through cmd.exe, which ignores the backslash escape and toggles quoting on
 * every quotation mark. Device values lose the characters cmd.exe acts on and
 * '%', which would expand a variable; only an SNMP credential keeps a '%'.
 * Unix commands are unchanged. The production functions run in a child
 * process with the server OS set as the poller sees it.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function win32_cmd_run(string $os, string $program, array $arguments = array()) {
	$root    = dirname(__DIR__, 4);
	$library = sys_get_temp_dir() . '/win32-cmd-' . bin2hex(random_bytes(6));

	mkdir($library, 0700);
	/* stand-in for the include get_script_query_path() loads itself */
	file_put_contents($library . '/variables.php', '<?php');

	$prelude = '$config = array("is_web" => false, "cacti_server_os" => $argv[2], "base_path" => "C:/cacti", "library_path" => $argv[3],'
		. ' "config_options_array" => array("path_php_binary" => "php.exe", "path_snmpget" => "snmpget.exe"));'
		. 'require $argv[1] . "/include/global_constants.php";'
		. 'require $argv[1] . "/lib/functions.php";'
		. '$arguments = json_decode($argv[4], true);';

	try {
		$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $prelude . $program, $root, $os, $library, json_encode($arguments)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		$out     = stream_get_contents($pipes[1]);
		$err     = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');
	} finally {
		array_map('unlink', glob($library . '/*'));
		rmdir($library);
	}

	return json_decode($out, true);
}

function win32_cmd_function(string $file, string $name) : string {
	return test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/' . $file), $name) . "\n";
}

/* the data input rows and host the script path builders read */
function win32_cmd_db_stubs() : string {
	return 'function db_fetch_row_prepared($sql, $params = array()) {'
		. '  if (strpos($sql, "FROM host") !== false) { return $GLOBALS["arguments"]["host"]; }'
		. '  return array("id" => 1, "data_input_id" => 2, "type_id" => 1, "input_string" => $GLOBALS["arguments"]["input"]);'
		. '}'
		. 'function db_fetch_assoc_prepared($sql, $params = array()) {'
		. '  $rows = array();'
		. '  foreach ($GLOBALS["arguments"]["fields"] as $name => $field) {'
		. '    $rows[] = array("data_name" => $name, "type_code" => $field[0], "value" => $field[1]);'
		. '  }'
		. '  return $rows;'
		. '}';
}

dataset('script path builders', array(
	'poller' => array('get_full_script_path(5)'),
	'test'   => array('get_full_test_script_path(5, 9)'),
));

test('data input commands drop cmd.exe operators from device values on Windows', function (string $call) {
	$host = array('id' => 9, 'hostname' => '%COMSPEC%" & calc', 'snmp_community' => 'pa%ss" | del x', 'description' => '%PATH% rack');

	$fields = array(
		'hostname'       => array('hostname', $host['hostname']),
		'snmp_community' => array('snmp_community', $host['snmp_community']),
		'description'    => array('', $host['description']),
		'note'           => array('', '50%'),
	);

	$result = win32_cmd_run('win32', win32_cmd_db_stubs() . 'echo json_encode(' . $call . ');', array(
		'host'   => $host,
		'input'  => '<path_cacti>/scripts/check.php <hostname> <snmp_community> <description> <note>',
		'fields' => $fields,
	));

	expect($result)->toBe('C:/cacti/scripts/check.php "COMSPEC  calc" "pa%ss  del x" "PATH rack" "50"');
})->with('script path builders');

test('data input commands keep their Unix quoting', function (string $call) {
	$result = win32_cmd_run('unix', win32_cmd_db_stubs() . 'echo json_encode(' . $call . ');', array(
		'host'   => array('id' => 9, 'hostname' => '%h (x) & y'),
		'input'  => '<path_cacti>/scripts/check.php <hostname>',
		'fields' => array('hostname' => array('hostname', '%h (x) & y')),
	));

	expect($result)->toBe("C:/cacti/scripts/check.php '%h (x) & y'");
})->with('script path builders');

test('data query script arguments drop cmd.exe operators and keep credential percent signs', function () {
	$program = win32_cmd_function('lib/data_query.php', 'get_script_query_path')
		. 'function substitute_script_query_path($path) { return $path; }'
		. 'function substitute_host_data($s, $l, $r, $id) { return strtr($s, array("|host_hostname|" => "%USERNAME%\" & calc", "|host_snmp_community|" => "c%m\" > x",'
		. ' "|host_description|" => "%PATH% core", "|query_index|" => "1) & (echo")); }'
		. 'echo json_encode(get_script_query_path($arguments["args"], "C:/cacti/scripts/q.php", 9));';

	$result = win32_cmd_run('win32', $program, array('args' => '|host_hostname| |host_snmp_community| index |query_index| |host_description| x|host_snmp_community|'));

	/* a mixed argument is not a credential, so it loses its '%' too */
	expect($result)->toBe('C:/cacti/scripts/q.php "USERNAME  calc" "c%m  x" "index" "1  echo" "PATH core" "xcm  x"');
});

test('the Windows ping hostname drops cmd.exe operators and percent signs', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/ping.php');

	preg_match("/shell_exec\\('chcp 437 && ping -w ' . [^;]+;/", $source, $call);

	expect($call)->toHaveCount(1)
		->and($call[0])->toContain("cacti_escapeshellarg(\$this->host['hostname'], true, true)")
		->and(win32_cmd_run('win32', 'echo json_encode(cacti_escapeshellarg("%COMPUTERNAME%\" & calc (x)", true, true));'))->toBe('"COMPUTERNAME  calc x"');
});

test('the SNMP command string drops cmd.exe operators on Windows', function () {
	$program = win32_cmd_function('lib/snmp.php', 'snmp_escape_string')
		. 'echo json_encode(snmp_escape_string("pa\" & calc (x)"));';

	expect(win32_cmd_run('win32', $program))->toBe('"pa  calc x"');
});

test('Unix escaping is unchanged by the cmd.exe flags', function () {
	list($escaped, $native) = win32_cmd_run('unix', 'echo json_encode(array(cacti_escapeshellarg("a\" & %b (c)", true, true, true), escapeshellarg("a\" & %b (c)")));');

	expect($escaped)->toBe($native);
});

test('Windows escaping without the cmd.exe flag is unchanged', function () {
	expect(win32_cmd_run('win32', 'echo json_encode(cacti_escapeshellarg("50% (x)"));'))->toBe('"50% (x)"');
});

/* snmpagent_notification() with only the helpers it uses, so its logging can be stubbed */
function win32_snmptrap_run(array $manager) : array {
	$root      = dirname(__DIR__, 4);
	$functions = file_get_contents($root . '/lib/functions.php');
	$library   = sys_get_temp_dir() . '/win32-trap-' . bin2hex(random_bytes(6));

	mkdir($library, 0700);
	file_put_contents($library . '/poller.php', "<?php\n");

	$program = '$config = array("cacti_server_os" => "win32", "library_path" => $argv[2]);'
		. 'require $argv[1] . "/include/global_constants.php";'
		. '$manager = json_decode($argv[3], true);';

	foreach (array('cacti_escapeshellarg', 'cacti_escapeshellcmd', 'cacti_redact_snmp_command', 'cacti_is_sensitive_key', 'cacti_sizeof') as $name) {
		$program .= test_php_function_source($functions, $name) . "\n";
	}

	$program .= win32_cmd_function('lib/snmpagent.php', 'snmpagent_notification')
		. win32_cmd_function('lib/snmpagent.php', 'snmpagent_loggable_args')
		. '$snmpagent_event_severity = array(2 => "Medium");'
		. 'function read_config_option($n) { return "snmptrap.exe"; }'
		. 'function db_fetch_cell_prepared($sql, $p = array()) { return "1.3.6.1.4.1.9999"; }'
		. 'function db_fetch_assoc_prepared($sql, $p = array()) {'
		. '  if (strpos($sql, "snmpagent_cache_notifications") !== false) { return array(array("attribute" => "note", "oid" => "1.3.6.1.4.1.9999.1", "type" => "DisplayString", "tcType" => "")); }'
		. '  return array($GLOBALS["manager"]);'
		. '}'
		. 'function exec_background($cmd, $args, $redirect = "", $display = "") { $GLOBALS["ran"][] = $args; }'
		. 'function sql_save($a, $t) { return 1; }'
		. 'function cacti_log($m, $o = false, $e = "", $l = 0) { $GLOBALS["logged"][] = $m; }'
		. '$GLOBALS["ran"] = array(); $GLOBALS["logged"] = array();'
		. 'snmpagent_notification("evt", "MIB", array("note" => "%PATH% & calc"), 2);'
		. 'echo json_encode(array("ran" => $GLOBALS["ran"], "logged" => $GLOBALS["logged"]));';

	try {
		$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, $library, json_encode($manager)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		$out     = stream_get_contents($pipes[1]);
		$err     = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');
	} finally {
		unlink($library . '/poller.php');
		rmdir($library);
	}

	return json_decode($out, true);
}

test('snmptrap arguments drop cmd.exe operators on Windows and keep credentials out of the log', function () {
	$manager = array('id' => 1, 'hostname' => 'trap" & calc', 'snmp_port' => 162, 'snmp_version' => 3, 'snmp_message_type' => 1,
		'snmp_community' => '', 'snmp_engine_id' => '80001f88', 'snmp_username' => 'u|x', 'snmp_password' => 'Au%th&Pw',
		'snmp_auth_protocol' => 'SHA', 'snmp_priv_passphrase' => 'Pr%iv(x)', 'snmp_priv_protocol' => 'AES');

	$result = win32_snmptrap_run($manager);
	$args   = $result['ran'][0];

	expect($args)->toContain('"trap  calc:162"')
		->and($args)->toContain('-u "ux"')
		->and($args)->toContain('-A "Au%thPw"')
		->and($args)->toContain('-X "Pr%ivx"')
		->and($args)->toContain('"PATH  calc"')
		->and($args)->not->toMatch('/[&|<>()^]/');

	foreach (array('Au%th', 'Pr%iv') as $secret) {
		expect(implode("\n", $result['logged']))->not->toContain($secret);
	}
});
