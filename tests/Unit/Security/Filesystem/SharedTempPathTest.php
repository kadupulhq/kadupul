<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Other local users can write the system temporary directory. The disk
 * counter scripts keep state there between polls, and the developer debug
 * logs append there, so neither may follow a link, a second name or a file
 * another user left in place, with or without the posix extension. The
 * production functions run in a child process whose temporary directory is
 * a fresh fixture. A file owned by another user can not be made without
 * privileges, so that case stands in a different user id for this process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function shared_temp_fixture() : string {
	$dir = sys_get_temp_dir() . '/cacti-shared-tmp-' . bin2hex(random_bytes(6));

	mkdir($dir, 0700);

	return realpath($dir);
}

function shared_temp_cleanup(string $path) : void {
	if (is_link($path) || is_file($path)) {
		unlink($path);

		return;
	}

	if (is_dir($path)) {
		foreach (scandir($path) as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				shared_temp_cleanup($path . '/' . $entry);
			}
		}

		rmdir($path);
	}
}

function shared_temp_run(string $tmp, string $program, bool $posix = true) : array {
	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'sys_temp_dir=' . $tmp, '-d', 'disable_functions=' . ($posix ? '' : 'posix_geteuid'), '-r', $program),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes
	);

	if (!is_resource($process)) {
		throw new RuntimeException('unable to start the PHP child process');
	}

	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');

	return json_decode((string) $out, true);
}

/* the temporary file helpers, with this process's user id optionally replaced */
function shared_temp_helpers(?string $uid = null) : string {
	$root    = dirname(__DIR__, 4);
	$helpers = '';

	foreach (array('lib/database.php' => array('cacti_process_uid', 'cacti_owned_regular_file', 'cacti_debug_log_append'), 'lib/functions.php' => array('cacti_private_temp_base', 'cacti_private_temp_dir', 'cacti_private_temp_file', 'cacti_private_temp_warning')) as $file => $names) {
		$lib = file_get_contents($root . '/' . $file);

		foreach ($names as $name) {
			if ($uid !== null && $name === 'cacti_process_uid') {
				$helpers .= 'function cacti_process_uid() { return ' . $uid . '; }';
			} elseif (strpos($lib, "function $name(") !== false) {
				$helpers .= test_php_function_source($lib, $name) . "\n";
			}
		}
	}

	return $helpers;
}

/* the disk counter function polled twice for one device */
function shared_temp_disk_program(string $script, string $function, string $prelude = '') : string {
	$root    = dirname(__DIR__, 4);
	$helpers = shared_temp_helpers();

	$source = file_get_contents($root . '/scripts/' . $script);

	return $prelude
		. $helpers
		. test_php_function_source($source, 'ss_counter_step') . "\n"
		. test_php_function_source($source, $function) . "\n"
		. 'define("SNMP_POLLER", 1);'
		. 'function cacti_log($m) { $GLOBALS["logged"][] = $m; }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function read_config_option($n, $f = false) { return $GLOBALS["settings"][$n] ?? ""; }'
		. 'function set_config_option($n, $v, $r = false) { $GLOBALS["settings"][$n] = $v; }'
		. 'function db_fetch_row_prepared($sql, $params) { return array("hostname" => "h", "snmp_community" => "c", "snmp_version" => 2, "snmp_username" => "", "snmp_password" => "",'
		. ' "snmp_auth_protocol" => "", "snmp_priv_passphrase" => "", "snmp_priv_protocol" => "", "snmp_context" => "", "snmp_port" => 161, "snmp_timeout" => 500,'
		. ' "ping_retries" => 1, "max_oids" => 10, "snmp_engine_id" => ""); }'
		. 'function cacti_snmp_get(...$args) { return 1000; }'
		. 'function cacti_snmp_walk($host, $community, $oid, ...$rest) {'
		. '  if (substr($oid, -2) === ".2") { return array(array("oid" => $oid . ".1", "value" => "sda")); }'
		. '  return array(array("oid" => $oid . ".1", "value" => "200"));'
		. '}'
		. '$GLOBALS["environ"] = "cmd"; $GLOBALS["poller_id"] = 1; $GLOBALS["logged"] = array();'
		. 'echo json_encode(array("first" => ' . $function . '(9), "second" => ' . $function . '(9), "logged" => $GLOBALS["logged"]));';
}

dataset('disk counter scripts', array(
	'io'    => array('ss_net_snmp_disk_io.php', 'ss_net_snmp_disk_io', '9_io'),
	'bytes' => array('ss_net_snmp_disk_bytes.php', 'ss_net_snmp_disk_bytes', '9_bytes'),
));

dataset('planted names', array(
	'link'        => array('symlink', true),
	'link, no posix'        => array('symlink', false),
	'second name' => array('link', true),
	'second name, no posix' => array('link', false),
));

test('a disk counter script does not write through a name left in its state directory', function (string $script, string $function, string $file, string $plant, bool $posix) {
	$tmp    = shared_temp_fixture();
	$victim = $tmp . '/victim';

	try {
		/* an older release created the directories writable by everyone */
		mkdir($tmp . '/cacti/net-snmp-devio', 0777, true);
		chmod($tmp . '/cacti', 0777);
		chmod($tmp . '/cacti/net-snmp-devio', 0777);
		file_put_contents($victim, 'keep');
		$plant($victim, $tmp . '/cacti/net-snmp-devio/' . $file);

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function), $posix);

		clearstatcache();

		$slot = $tmp . '/cacti/net-snmp-devio/' . $file;

		expect(file_get_contents($victim))->toBe('keep')
			->and(fileinode($victim))->not->toBe(fileinode($slot))
			->and(is_link($slot))->toBeFalse()
			->and(is_file($slot))->toBeTrue()
			->and(stat($slot)['nlink'])->toBe(1)
			->and(fileperms($tmp . '/cacti') & 0777)->toBe(0700)
			->and(fileperms($tmp . '/cacti/net-snmp-devio') & 0777)->toBe(0700)
			->and($result['logged'])->toBe(array());
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts')->with('planted names');

test('a disk counter script does not use a directory left at its state file name', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/cacti/net-snmp-devio/' . $file . '/inner', 0700, true);

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function));

		/* two polls, one warning */
		expect(is_dir($tmp . '/cacti/net-snmp-devio/' . $file . '/inner'))->toBeTrue()
			->and($result['logged'])->toHaveCount(1)
			->and($result['logged'][0])->toContain('disk counters');
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('a state file or directory owned by another user is not used', function () {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/cacti/net-snmp-devio', 0700, true);
		file_put_contents($tmp . '/cacti/net-snmp-devio/9_io', 'theirs');

		/* the fixture is this user's, so another user id sees it as foreign */
		$other = (string) (fileowner($tmp) + 1);

		$result = shared_temp_run($tmp, shared_temp_helpers($other)
			. '$dir = sys_get_temp_dir() . "/cacti/net-snmp-devio";'
			. 'echo json_encode(array('
			. ' "dir" => cacti_private_temp_dir("cacti/net-snmp-devio"),'
			. ' "file" => cacti_private_temp_file($dir, "9_io"),'
			. ' "log" => cacti_debug_log_append("cacti-sql.log", "x")));');

		expect($result['dir'])->toBeFalse()
			->and($result['file'])->toBe($tmp . '/cacti/net-snmp-devio/9_io')
			->and(file_exists($tmp . '/cacti/net-snmp-devio/9_io'))->toBeFalse()
			->and($result['log'])->toBeFalse();
	} finally {
		shared_temp_cleanup($tmp);
	}
});

test('a disk counter script keeps its counters between polls', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function));

		expect($result['first'])->toContain(':0')
			->and($result['second'])->toBe($script === 'ss_net_snmp_disk_io.php' ? 'reads:0 writes:0' : 'bytesread:0 byteswritten:0')
			->and(fileperms($tmp . '/cacti') & 0777)->toBe(0700)
			->and(fileperms($tmp . '/cacti/net-snmp-devio') & 0777)->toBe(0700)
			->and(is_file($tmp . '/cacti/net-snmp-devio/' . $file))->toBeTrue();
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('a disk counter script refuses a state directory that is a link', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/elsewhere');
		symlink($tmp . '/elsewhere', $tmp . '/cacti');

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function));

		/* two polls, one warning */
		expect(scandir($tmp . '/elsewhere'))->toBe(array('.', '..'))
			->and($result['logged'])->toHaveCount(1)
			->and($result['logged'][0])->toContain('disk counters');
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

function shared_temp_debug_program() : string {
	return shared_temp_helpers()
		. 'echo json_encode(array(cacti_debug_log_append("cacti-sql.log", "one\n"), cacti_debug_log_append("cacti-sql.log", "two\n")));';
}

test('the debug log is created by this user and appended to', function () {
	$tmp = shared_temp_fixture();

	try {
		expect(shared_temp_run($tmp, shared_temp_debug_program()))->toBe(array(true, true))
			->and(file_get_contents($tmp . '/cacti-sql.log'))->toBe("one\ntwo\n");
	} finally {
		shared_temp_cleanup($tmp);
	}
});

test('the debug log is not appended through a link or a second name', function (string $plant, bool $posix) {
	$tmp = shared_temp_fixture();

	try {
		file_put_contents($tmp . '/victim', 'keep');
		$plant($tmp . '/victim', $tmp . '/cacti-sql.log');

		expect(shared_temp_run($tmp, shared_temp_debug_program(), $posix))->toBe(array(false, false))
			->and(file_get_contents($tmp . '/victim'))->toBe('keep');
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('planted names');

test('the debug log is not created through a dangling link', function () {
	$tmp = shared_temp_fixture();

	try {
		symlink($tmp . '/missing', $tmp . '/cacti-sql.log');

		expect(shared_temp_run($tmp, shared_temp_debug_program()))->toBe(array(false, false))
			->and(file_exists($tmp . '/missing'))->toBeFalse();
	} finally {
		shared_temp_cleanup($tmp);
	}
});

test('the debug log works without the posix extension', function () {
	$tmp = shared_temp_fixture();

	try {
		expect(shared_temp_run($tmp, shared_temp_debug_program(), false))->toBe(array(true, true))
			->and(file_get_contents($tmp . '/cacti-sql.log'))->toBe("one\ntwo\n")
			->and(glob($tmp . '/cacti-uid-*'))->toBe(array());
	} finally {
		shared_temp_cleanup($tmp);
	}
});

test('no debug log write names the shared temporary directory directly', function () {
	$root = dirname(__DIR__, 4);

	foreach (array('lib/database.php', 'lib/functions.php') as $file) {
		expect(file_get_contents($root . '/' . $file))->not->toMatch('/file_put_contents\(sys_get_temp_dir\(\)\s*\.\s*\'\/cacti-(sql|option)\.log\'/');
	}
});

/* Windows reports no owners to PHP, so the state goes where only the poller account writes */
function shared_temp_windows_prelude(string $tmp, string $username, ?string $local) : string {
	return '$config = array("cacti_server_os" => "win32", "base_path" => ' . var_export($tmp . '/install', true) . ');'
		. 'putenv(' . var_export('USERNAME=' . $username, true) . ');'
		. ($local === null ? 'putenv("LOCALAPPDATA");' : 'putenv(' . var_export('LOCALAPPDATA=' . $local, true) . ');');
}

test('on Windows a disk counter script keeps its counters in the poller account\'s local application data', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/local');

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function, shared_temp_windows_prelude($tmp, 'poll er', $tmp . '/local')));

		expect($result['logged'])->toBe(array())
			->and(is_file($tmp . '/local/cacti-poll_er/cacti/net-snmp-devio/' . $file))->toBeTrue()
			->and(file_exists($tmp . '/cacti'))->toBeFalse();
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('on Windows without local application data no counters are kept and one warning is logged', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/install/cache', 0700, true);

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function, shared_temp_windows_prelude($tmp, 'poller', null)));

		expect($result['logged'])->toHaveCount(1)
			->and(scandir($tmp . '/install/cache'))->toBe(array('.', '..'))
			->and(file_exists($tmp . '/cacti'))->toBeFalse();
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('on Windows an account directory that leads elsewhere is refused', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/local');
		mkdir($tmp . '/elsewhere');
		symlink($tmp . '/elsewhere', $tmp . '/local/cacti-poller');

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function, shared_temp_windows_prelude($tmp, 'poller', $tmp . '/local')));

		expect($result['logged'])->toHaveCount(1)
			->and(scandir($tmp . '/elsewhere'))->toBe(array('.', '..'));
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('on Windows without an account name no counters are kept and one warning is logged', function (string $script, string $function, string $file) {
	$tmp = shared_temp_fixture();

	try {
		mkdir($tmp . '/local');

		$result = shared_temp_run($tmp, shared_temp_disk_program($script, $function, shared_temp_windows_prelude($tmp, '', $tmp . '/local')));

		expect($result['logged'])->toHaveCount(1)
			->and(scandir($tmp . '/local'))->toBe(array('.', '..'))
			->and(file_exists($tmp . '/cacti'))->toBeFalse();
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with('disk counter scripts');

test('the state warning is logged at most once an hour across poller runs', function (?int $age, bool $logged) {
	$program = shared_temp_helpers()
		. 'function cacti_log($m) { $GLOBALS["logged"][] = $m; }'
		. '$GLOBALS["settings"] = array(); $GLOBALS["logged"] = array();'
		. 'function read_config_option($n, $f = false) { return $GLOBALS["settings"][$n] ?? ""; }'
		. 'function set_config_option($n, $v, $r = false) { $GLOBALS["settings"][$n] = $v; }'
		. ($age === null ? '' : '$GLOBALS["settings"]["private_temp_warned_" . hash("sha256", "WARNING: x")] = time() - ' . $age . ';')
		. 'cacti_private_temp_warning("WARNING: x"); cacti_private_temp_warning("WARNING: x");'
		. 'echo json_encode(array("logged" => $GLOBALS["logged"]));';

	$tmp = shared_temp_fixture();

	try {
		expect(shared_temp_run($tmp, $program)['logged'])->toBe($logged ? array('WARNING: x') : array());
	} finally {
		shared_temp_cleanup($tmp);
	}
})->with(array(
	'never logged'           => array(null, true),
	'logged a minute ago'    => array(60, false),
	'logged two hours ago'   => array(7200, true),
	'stamp from the future'  => array(-7200, true),
));
