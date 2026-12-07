<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The template and package import pages read the upload field's temporary
 * file. They must use it only when PHP reports a complete upload that it
 * wrote for this request. The CLI never receives an upload, so the accepted
 * case is PHP's own is_uploaded_file() contract; these cases cover refusal.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function import_upload_run(array $files) {
	$source = test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'), 'cacti_uploaded_file');

	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', '$_FILES = json_decode($argv[1], true);' . $source . 'echo json_encode(cacti_uploaded_file("import_file"));', json_encode($files)),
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

test('a file PHP did not receive in this request is refused', function () {
	$file = tempnam(sys_get_temp_dir(), 'import-upload-');

	try {
		expect(import_upload_run(array('import_file' => array('name' => 'a.xml', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => 0))))->toBeFalse();
	} finally {
		unlink($file);
	}
});

test('an upload PHP reports as failed or partial is refused', function (int $error) {
	expect(import_upload_run(array('import_file' => array('name' => 'a.xml', 'tmp_name' => '', 'error' => $error, 'size' => 0))))->toBeFalse();
})->with(array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE));

test('a missing or malformed upload field is refused', function (array $files) {
	expect(import_upload_run($files))->toBeFalse();
})->with(array(
	'missing'       => array(array()),
	'not an array'  => array(array('import_file' => 'x')),
	'multiple'      => array(array('import_file' => array('name' => array('a'), 'tmp_name' => array('/etc/hosts'), 'error' => array(0)))),
	'no error code' => array(array('import_file' => array('tmp_name' => '/etc/hosts'))),
));

test('the import pages read the upload only through the check', function () {
	$root = dirname(__DIR__, 4);

	foreach (array('templates_import.php', 'package_import.php', 'color.php') as $page) {
		$source = file_get_contents($root . '/' . $page);

		expect($source)->toContain("cacti_uploaded_file('import_file')")
			->and($source)->not->toContain("\$_FILES['import_file']['tmp_name']");
	}
});

test('the color import reads only a file PHP received in this request', function (bool $uploaded) {
	$file   = tempnam(sys_get_temp_dir(), 'color-upload-');
	$source = test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/color.php'), 'form_save');
	$lib    = test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'), 'cacti_uploaded_file');

	file_put_contents($file, "name,hex\nRed,FF0000\n");

	/* is_uploaded_file() is the PHP boundary: false for any file the CLI names */
	/* a namespace lets header() be stubbed */
	$program = 'namespace ColorImportProbe; $_FILES = array("import_file" => array("name" => "c.csv", "tmp_name" => $argv[1], "error" => 0, "size" => 1));'
		. ($uploaded ? 'function cacti_uploaded_file($f) { return $_FILES[$f]["tmp_name"]; }' : $lib)
		. 'function isset_request_var($n) { return $n === "save_component_import"; }'
		. 'function color_import_processor($d) { $GLOBALS["read"] = $d; return array(); }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function raise_message($id) { $GLOBALS["messages"][] = $id; }'
		. 'function header($h) { $GLOBALS["header"] = $h; }'
		. '$GLOBALS["read"] = null; $GLOBALS["messages"] = array();'
		. 'register_shutdown_function(function () { echo json_encode(array("read" => $GLOBALS["read"], "messages" => $GLOBALS["messages"], "header" => $GLOBALS["header"] ?? "")); });'
		. $source
		. 'form_save();';

	try {
		$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $file), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		$out     = stream_get_contents($pipes[1]);
		$err     = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
	} finally {
		unlink($file);
	}

	expect($err)->toBe('');

	$result = json_decode($out, true);

	if ($uploaded) {
		expect($result['read'])->toBe(array("name,hex\n", "Red,FF0000\n"))
			->and($result['messages'])->toBe(array());
	} else {
		expect($result['read'])->toBeNull()
			->and($result['messages'])->toBe(array(35));
	}

	expect($result['header'])->toBe('Location: color.php?action=import');
})->with(array('received upload' => array(true), 'file PHP did not receive' => array(false)));
