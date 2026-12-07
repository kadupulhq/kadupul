<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * package_get_details() writes each package downloaded from a repository to
 * a temporary file before reading it. The file must be one this request
 * created, readable only by its owner, and removed afterwards; a name another
 * local user could have prepared must not be written through. The page
 * function runs in this namespace with the request, repository and import
 * helpers stubbed and sys_get_temp_dir() naming a directory the test owns.
 */

namespace PackageImportTempFileTest;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\package_get_details')) {
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents(dirname(__DIR__, 3) . '/package_import.php'), 'package_get_details')); // nosemgrep: php.lang.security.eval-use.eval-use
}

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
    define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

function sys_get_temp_dir()
{
    return $GLOBALS['pit_root'];
}

function get_filter_request_var($name, $filter = null)
{
    return array('package_ids' => '0', 'package_location' => '1', 'data_source_profile' => '1')[$name] ?? '';
}

function isset_request_var($name)
{
    return false;
}

function get_repo_manifest_file($repo_id)
{
    return json_encode(array('manifest' => array(array('filename' => 'cisco_router.xml.gz', 'name' => 'Cisco Router'))));
}

function get_repo_file($repo_id, $filename, $save = true)
{
    return 'downloaded package';
}

function import_validate_public_key($xmlfile, $save)
{
    clearstatcache(true, $xmlfile);
    $GLOBALS['pit_seen'] = array(
        'path'     => $xmlfile,
        'mode'     => fileperms($xmlfile) & 0777,
        'nlink'    => stat($xmlfile)['nlink'],
        'link'     => is_link($xmlfile),
        'contents' => file_get_contents($xmlfile),
    );

    return 'key';
}

function import_package($xmlfile, $profile_id, $remove_orphans, $replace_svalues, $preview)
{
    return array();
}

function package_prepare_import_array(&$templates, &$files, $package_name, $filename, $data) {}

function import_display_package_data($templates, $files, $package_name, $filename, $data) {}

function raise_message_javascript($title, $header, $message)
{
    throw new \RuntimeException('package refused');
}

function cacti_sizeof($value)
{
    return is_array($value) ? count($value) : 0;
}

function html_escape($text)
{
    return $text;
}

function __($text, ...$args)
{
    return vsprintf($text, $args);
}

beforeEach(function () {
    $GLOBALS['pit_root'] = realpath(\sys_get_temp_dir()) . '/package-temp-' . bin2hex(random_bytes(8));
    mkdir($GLOBALS['pit_root'], 0700);
    $GLOBALS['pit_seen'] = null;
    $this->savedSession = $_SESSION ?? null;
    $_SESSION = array('sess_user_id' => 1);
});

afterEach(function () {
    foreach (array_merge(glob($GLOBALS['pit_root'] . '/*/*') ?: array(), glob($GLOBALS['pit_root'] . '/*') ?: array()) as $path) {
        is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
    }
    rmdir($GLOBALS['pit_root']);
    $_SESSION = $this->savedSession;
});

test('a downloaded package goes to a new owner-only temporary file that is removed afterwards', function () {
    package_get_details();

    $seen = $GLOBALS['pit_seen'];

    expect(dirname($seen['path']))->toBe($GLOBALS['pit_root'])
        ->and(basename($seen['path']))->toStartWith('kadupul-package-')
        ->and($seen['mode'])->toBe(0600)
        ->and($seen['nlink'])->toBe(1)
        ->and($seen['link'])->toBeFalse()
        ->and($seen['contents'])->toBe('downloaded package')
        ->and(file_exists($seen['path']))->toBeFalse();
});

test('a prepared path under the old per-user name is not written through', function () {
    $outside = $GLOBALS['pit_root'] . '/outside';
    file_put_contents($outside, 'unchanged');
    mkdir($GLOBALS['pit_root'] . '/package1', 0777);
    symlink($outside, $GLOBALS['pit_root'] . '/package1/cisco_router.xml.gz');

    package_get_details();

    expect(file_get_contents($outside))->toBe('unchanged');
});
