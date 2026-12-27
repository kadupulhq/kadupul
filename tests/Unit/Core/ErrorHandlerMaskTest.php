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

namespace ErrorHandlerMaskTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function IgnoreErrorHandler($message) { return false; }
function cacti_log($string, $output = false, $environ = 'CMDPHP') {
	$GLOBALS['maskMessages'][] = $string;
}
function cacti_debug_backtrace($entry = '', $html = false, $record = true, $limit = 0, $skip = 0) {
	$GLOBALS['maskTraces']++;
}

$source = file_get_contents(dirname(__DIR__, 3) . '/lib/functions.php');
eval('namespace ' . __NAMESPACE__ . ';' . test_php_function_source($source, 'CactiErrorHandler'));

test('only unsuppressed warnings reach the log and backtrace', function () {
	$GLOBALS['maskMessages'] = array();
	$GLOBALS['maskTraces'] = 0;
	$mask = error_reporting(E_ALL);
	set_error_handler(function (...$args) {
		CactiErrorHandler(...$args);
		return true;
	});

	try {
		@trigger_error('suppressed warning', E_USER_WARNING);
		trigger_error('visible warning', E_USER_WARNING);
	} finally {
		restore_error_handler();
		error_reporting($mask);
	}

	expect($GLOBALS['maskMessages'])->toHaveCount(1)
		->and($GLOBALS['maskMessages'][0])->toContain('visible warning')
		->and($GLOBALS['maskTraces'])->toBe(1);
});
