<?php

declare(strict_types=1);

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

namespace SnmpAgentMaintenanceTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function db_table_exists($table, $log = true, $db_conn = false) { return true; }
function snmpagent_enabled() { return true; }
function snmpagent_cache_initialized() { return true; }
function api_plugin_is_enabled($plugin) {
	return $plugin === 'maint' && $GLOBALS['maintEnabled'];
}

// Stop after plugin loading, before the poller populates the MIB tables.
class MibCache {
	public function __construct() {
		throw new \LogicException('cache reached');
	}
}

$root = dirname(__DIR__, 4);
$source = file_get_contents($root . '/lib/functions.php');
foreach (array('cacti_normalize_windows_path', 'cacti_path_is_within', 'validate_relative_path_within', 'cacti_plugin_path') as $name) {
	eval('namespace ' . __NAMESPACE__ . ';' . test_php_function_source($source, $name));
}
$source = file_get_contents($root . '/lib/snmpagent.php');
eval('namespace ' . __NAMESPACE__ . ';' . test_php_function_source($source, 'snmpagent_poller_bottom'));

test('the SNMP poller loads only the first available enabled maintenance helper', function ($enabled, $current, $legacy, $expected) {
	global $config;

	$previous = $config;
	$base = sys_get_temp_dir() . '/maint-' . bin2hex(random_bytes(8));
	$plugin = $base . '/plugins/maint';
	mkdir($plugin . '/includes', 0700, true);
	$config = array('base_path' => $base);
	$GLOBALS['maintEnabled'] = $enabled;
	$GLOBALS['maintLoaded'] = array();

	try {
		foreach (array('includes/functions.php' => $current, 'functions.php' => $legacy) as $file => $create) {
			if ($create) {
				file_put_contents($plugin . '/' . $file, '<?php $GLOBALS["maintLoaded"][] = ' . var_export($file, true) . ';');
			}
		}

		expect(fn () => snmpagent_poller_bottom())->toThrow(\LogicException::class, 'cache reached');
		expect($GLOBALS['maintLoaded'])->toBe($expected);
	} finally {
		$config = $previous;
		unset($GLOBALS['maintEnabled'], $GLOBALS['maintLoaded']);
		foreach (array('includes/functions.php', 'functions.php') as $file) {
			if (is_file($plugin . '/' . $file)) {
				unlink($plugin . '/' . $file);
			}
		}
		rmdir($plugin . '/includes');
		rmdir($plugin);
		rmdir($base . '/plugins');
		rmdir($base);
	}
})->with([
	'current' => [true, true, false, ['includes/functions.php']],
	'both' => [true, true, true, ['includes/functions.php']],
	'legacy' => [true, false, true, ['functions.php']],
	'missing' => [true, false, false, []],
	'disabled' => [false, true, true, []],
]);
