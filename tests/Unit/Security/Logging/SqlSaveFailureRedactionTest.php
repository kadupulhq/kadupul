<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * sql_save() inlines quoted values into the statement it runs. When that
 * statement fails, cacti.log records it, so columns that hold credentials,
 * such as a device's SNMP community and passphrases, must be masked there
 * while the statement that runs still carries them. The production save and
 * execute functions run in a child process against a connection whose
 * statement fails as MySQL reports an oversized value.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function sql_save_redaction_run(int $error) : array {
	$root     = dirname(__DIR__, 4);
	$database = file_get_contents($root . '/lib/database.php');
	$library  = file_get_contents($root . '/lib/functions.php');
	$program  = '';

	foreach (array('sql_save', '_db_replace', 'db_execute', 'db_execute_prepared', 'db_strip_control_chars', 'cacti_safe_column_name') as $name) {
		$program .= test_php_function_source($database, $name) . "\n";
	}

	foreach (array('clean_up_lines', 'cacti_is_sensitive_key') as $name) {
		$program .= test_php_function_source($library, $name) . "\n";
	}

	$program .= 'define("POLLER_VERBOSITY_DEBUG", 5); define("POLLER_VERBOSITY_LOW", 2); define("POLLER_VERBOSITY_DEVDBG", 7); define("MESSAGE_LEVEL_ERROR", 3);'
		. 'function cacti_log($s, $o = false, $e = "CMDPHP", $l = "") { $GLOBALS["logged"][] = $s; }'
		. 'function cacti_count($a) { return is_array($a) ? count($a) : 0; }'
		. 'function cacti_debug_backtrace(...$a) {}'
		. 'function raise_message(...$a) {}'
		. 'function db_warning_handler(...$a) { return true; }'
		. 'function db_fetch_insert_id($c) { return 1; }'
		. 'function db_table_exists($t, $l, $c) { return true; }'
		. 'function db_qstr($v) { return "\'" . addslashes((string) $v) . "\'"; }'
		. 'function db_get_table_column_types($t, $c) {'
		. '  $cols = array();'
		. '  foreach (array("id" => "int", "hostname" => "varchar", "snmp_community" => "varchar", "snmp_password" => "varchar", "snmp_priv_passphrase" => "varchar") as $n => $t) {'
		. '    $cols[$n] = array("type" => $t, "null" => "NO", "extra" => $n === "id" ? "auto_increment" : "", "default" => "");'
		. '  }'
		. '  return $cols;'
		. '}'
		. 'class FailingStatement {'
		. '  public function execute($p = null) { throw new Exception("statement failed", (int) $GLOBALS["argv"][1]); }'
		. '  public function errorCode() { return "00000"; }'
		. '  public function closeCursor() {}'
		. '  public function rowCount() { return 0; }'
		. '}'
		. 'class FailingConnection {'
		. '  public function prepare($sql) { $GLOBALS["executed"][] = $sql; return new FailingStatement(); }'
		. '  public function errorCode() { return "00000"; }'
		. '}'
		. '$GLOBALS["logged"] = array(); $GLOBALS["executed"] = array(); $config = array(); $database_total_queries = 0;'
		. '$saved = sql_save(array("id" => 0, "hostname" => "router-a", "snmp_community" => "c0mmunity-x", "snmp_password" => "auth-pass-y", "snmp_priv_passphrase" => "priv-pass-z"), "host", "id", true, new FailingConnection());'
		. 'echo json_encode(array("saved" => $saved, "logged" => $GLOBALS["logged"], "executed" => $GLOBALS["executed"], "left" => $GLOBALS["database_log_sql"] ?? null));';

	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, (string) $error),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes
	);

	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $err)->and($err)->toBe('');

	return json_decode($out, true);
}

test('a failed save logs its statement without credential values', function (int $error) {
	$result = sql_save_redaction_run($error);
	$logged = implode("\n", $result['logged']);

	expect($result['saved'])->toBeFalse()
		->and($result['left'])->toBeNull()
		->and($logged)->toContain("SQL Save Failed for Table 'host'")
		->and($logged)->toContain("'router-a'")
		->and($logged)->toContain("'********'");

	foreach (array('c0mmunity-x', 'auth-pass-y', 'priv-pass-z') as $secret) {
		expect($logged)->not->toContain($secret)
			->and($result['executed'][0])->toContain($secret);
	}
})->with(array(
	'oversized value' => array(1406),
	'packet too large' => array(1153),
));
