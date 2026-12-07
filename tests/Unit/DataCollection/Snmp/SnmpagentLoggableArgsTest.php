<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace SnmpagentLoggableArgsTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

// The production helpers run here; the manager row is the only input.
$functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');
/* cacti_escapeshellarg() reads the server OS from $config; each test sets it and puts it back */
function loggable_args_os(string $os, callable $test) {
	$had   = array_key_exists('config', $GLOBALS);
	$saved = $had ? $GLOBALS['config'] : null;

	$GLOBALS['config']['cacti_server_os'] = $os;

	try {
		return $test();
	} finally {
		if ($had) {
			$GLOBALS['config'] = $saved;
		} else {
			unset($GLOBALS['config']);
		}
	}
}

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

foreach (array('cacti_sizeof', 'cacti_is_sensitive_key', 'cacti_redact_snmp_command', 'cacti_escapeshellarg') as $name) {
	eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($functions, $name));
}
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/snmpagent.php'), 'snmpagent_loggable_args'));

test('a passphrase with a quote is masked even though the shell escaped it', function () {
	$manager = array('snmp_password' => "it's secret", 'snmp_priv_passphrase' => "pr'iv", 'snmp_community' => '', 'hostname' => 'receiver');
	$args    = "-v 3 -u admin -l authPriv -a 'SHA' -A 'it'\\''s secret' -x 'AES' -X 'pr'\\''iv' 'receiver:162' \"\" '1.3.6.1'";

	$logged = loggable_args_os('unix', fn () => snmpagent_loggable_args($args, $manager));

	expect($logged)->not->toContain('secret')
		->and($logged)->not->toContain("pr'")
		->and($logged)->toContain('-u admin')
		->and($logged)->toContain("'receiver:162'");
});

test('a v2c community is masked and nothing else changes', function () {
	$logged = loggable_args_os('unix', fn () => snmpagent_loggable_args("-v 2c -c 'publ1c' 'receiver:162' \"\" '1.3.6.1'", array('snmp_community' => 'publ1c', 'hostname' => 'receiver')));

	expect($logged)->not->toContain('publ1c')
		->and($logged)->toContain("'receiver:162'")
		->and($logged)->toContain("'1.3.6.1'");
});

test('on Windows a credential is masked in the form cmd.exe escaping gave it, wherever it appears', function () {
	/* the community, with the characters cmd.exe acts on removed, also sent as a varbind value */
	$manager = array('snmp_community' => 'pub&li%c', 'snmp_password' => 'Au"th pw', 'hostname' => 'receiver');
	$args    = '-v 2c -c "publi%c" -- "receiver:162" "" "1.3.6.1" "1.3.6.1.2" s "publi%c" "1.3.6.1.3" s "Auth pw"';

	$logged = loggable_args_os('win32', fn () => snmpagent_loggable_args($args, $manager));

	expect($logged)->not->toContain('publi')
		->and($logged)->not->toContain('Auth pw')
		->and($logged)->toContain('"receiver:162"')
		->and($logged)->toContain('"1.3.6.1.2" s');
});
