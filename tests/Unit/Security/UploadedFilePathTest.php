<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The template and package import pages read an upload only when PHP reports
 * that it arrived whole through this request. cacti_uploaded_file_path() runs
 * in this namespace, where is_uploaded_file() answers from a list of paths
 * PHP would have accepted.
 */

namespace UploadedFilePathTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\cacti_uploaded_file_path')) {
    $source = file_get_contents(dirname(__DIR__, 3) . '/lib/html_utility.php');

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, 'cacti_uploaded_file_path')); // nosemgrep: php.lang.security.eval-use.eval-use
}

function is_uploaded_file($path)
{
    return in_array($path, $GLOBALS['ufp_uploaded'], true);
}

beforeEach(function () {
    $this->savedFiles = $_FILES;
    $GLOBALS['ufp_uploaded'] = array('/upload/phpA1');
});

afterEach(function () {
    $_FILES = $this->savedFiles;
});

test('a complete upload yields its temporary path', function () {
    $_FILES = array('import_file' => array('tmp_name' => '/upload/phpA1', 'error' => UPLOAD_ERR_OK, 'name' => 'package.xml.gz'));

    expect(cacti_uploaded_file_path('import_file'))->toBe('/upload/phpA1');
});

test('a missing, failed or foreign upload yields nothing', function (array $files) {
    $_FILES = $files;

    expect(cacti_uploaded_file_path('import_file'))->toBeFalse();
})->with(array(
    'no field' => array(array()),
    'partial upload' => array(array('import_file' => array('tmp_name' => '/upload/phpA1', 'error' => UPLOAD_ERR_PARTIAL))),
    'size limit' => array(array('import_file' => array('tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE))),
    'missing error code' => array(array('import_file' => array('tmp_name' => '/upload/phpA1'))),
    'path PHP did not upload' => array(array('import_file' => array('tmp_name' => '/etc/hostname', 'error' => UPLOAD_ERR_OK))),
    'multiple files' => array(array('import_file' => array('tmp_name' => array('/upload/phpA1'), 'error' => array(UPLOAD_ERR_OK)))),
));
