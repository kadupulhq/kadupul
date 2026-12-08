<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * templates_import.php must not import a file PHP reports as a failed upload
 * or did not receive as an upload in this request. form_save() and the real
 * cacti_uploaded_file_path() run in a child process, because the page ends
 * with exit; is_uploaded_file() is the PHP boundary and is answered there.
 */

namespace TemplatesImportUploadCheckTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function run_templates_import(int $error, bool $uploaded): array
{
    $root = dirname(__DIR__, 3);
    $dir  = realpath(sys_get_temp_dir()) . '/templates-upload-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    file_put_contents($dir . '/upload.xml', '<cacti></cacti>');

    $page   = \test_php_function_source(file_get_contents($root . '/templates_import.php'), 'form_save');
    $helper = \test_php_function_source(file_get_contents($root . '/lib/html_utility.php'), 'cacti_uploaded_file_path') . \test_php_function_source(file_get_contents($root . '/lib/html_utility.php'), 'cacti_upload_failed');

    $stubs = <<<'PHP'
        function isset_request_var($name) { return $name === 'save_component_import'; }
        // reached only once the upload is accepted; the import itself is covered elsewhere
        function get_filter_request_var($name) { $GLOBALS['events'][] = 'accepted'; exit; }
        const MESSAGE_LEVEL_ERROR = 3;
        function __($text) { return $text; }
        function raise_message($id, $text, $level) { $GLOBALS['events'][] = 'message:' . $text; }
        function header($value) { $GLOBALS['events'][] = 'header:' . $value; }
        function is_uploaded_file($path) { return getenv('UPLOADED') === '1'; }
        PHP;

    $runner = '<?php namespace ' . __NAMESPACE__ . 'Child;' . "\n"
        . $stubs . "\n" . $page . "\n" . $helper . "\n"
        . '$GLOBALS["events"] = array();' . "\n"
        . '$_FILES = array("import_file" => array("tmp_name" => getenv("UPLOAD"), "name" => "x.xml", "error" => (int) getenv("UPLOAD_ERROR")));' . "\n"
        . 'register_shutdown_function(function () { print json_encode($GLOBALS["events"]); });' . "\n"
        . 'form_save();' . "\n";
    file_put_contents($dir . '/run.php', $runner);

    $process = proc_open(
        array(PHP_BINARY, '-d', 'auto_prepend_file=', $dir . '/run.php'),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        $dir,
        array_merge(getenv(), array('UPLOAD' => $dir . '/upload.xml', 'UPLOAD_ERROR' => (string) $error, 'UPLOADED' => $uploaded ? '1' : '0'))
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    unlink($dir . '/upload.xml');
    unlink($dir . '/run.php');
    rmdir($dir);

    expect($stderr)->toBe('');

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

test('a complete upload is accepted', function () {
    expect(run_templates_import(UPLOAD_ERR_OK, true))->toBe(array('accepted'));
});

test('an upload PHP reports as failed or did not receive is not imported', function (int $error, bool $uploaded, string $message) {
    expect(run_templates_import($error, $uploaded))->toBe(array('message:' . $message, 'header:Location: templates_import.php'));
})->with(array(
    'partial upload' => array(UPLOAD_ERR_PARTIAL, true, 'The template file was not uploaded completely. Select the file and try again.'),
    'not an upload' => array(UPLOAD_ERR_OK, false, 'The template file was not uploaded completely. Select the file and try again.'),
    'no file chosen' => array(UPLOAD_ERR_NO_FILE, false, 'Select a template file to import.'),
));
