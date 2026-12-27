<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace PollerResourceSelection;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

const POLLER_VERBOSITY_MEDIUM = 3;

function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false)
{
    return 2;
}
function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false)
{
    return 0;
}
function db_fetch_assoc($sql, $log = true, $db_conn = false)
{
    return $GLOBALS['selectionCache'];
}
function db_execute_prepared($sql, $params = [], ...$options)
{
    $GLOBALS['selectionPurged'][] = $params[0];
    return true;
}
function read_config_option($config_name, $force = false)
{
    return '';
}
function set_config_option($config_name, $value, $remote = false) {}
function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '')
{
    $GLOBALS['selectionLogs'][] = $string;
}
function sql_save($array_items, $table_name, $key_cols = 'id', $autoinc = true, $db_conn = false)
{
    $GLOBALS['selectionSaved'][] = $array_items['path'];
}
function cacti_sizeof($array)
{
    return is_array($array) ? count($array) : 0;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php');
foreach (['should_ignore_from_replication', 'update_resource_cache', 'cache_in_path', 'md5sum_path', 'update_db_from_path'] as $function) {
    eval('namespace ' . __NAMESPACE__ . ';' . test_php_function_source($source, $function));
}

test('resource scans skip development files and purge cached copies while keeping runtime files', function () {
    global $config;
    $previous = $config;
    $temp = sys_get_temp_dir() . '/selection-' . bin2hex(random_bytes(8));
    $base = $temp . '/tests/install';
    $dirs = ['.githooks', 'scripts', 'resource', 'lib', 'include', 'install', 'formats', 'locales', 'images', 'mibs', 'cli',
        'plugins', 'plugins/sample', 'plugins/sample/tests', 'plugins/sample/lib', 'plugins/sample/lib/tests', 'plugins/sample/.github'];
    $skip = ['deptrac.yaml', 'infection.json5', 'tsconfig.json', 'mise.toml', '.semgrepignore', '.symfony.insight.yaml',
        'sonar-project.properties', '.dockerignore', '.node-version', '.snyk', '.editorconfig', '.php-cs-fixer.php', 'phpunit.xml', 'phpunit-symfony.xml', 'phpstan.neon',
        '.githooks/pre-commit', '.gitignore', '.htaccess.dist', 'lib/.mdlrc', 'plugins/sample/.mdl_style.rb', 'plugins/sample/.github/ci.yml',
        'plugins/sample/tests/Case.php', 'plugins/sample/lib/tests/Case.php'];
    $keep = ['.github', 'lib/.github', 'plugins/sample/INFO', 'plugins/sample/lib/contests.php', 'scripts/test.php', 'resource/query.xml'];
    $config = ['base_path' => $base, 'scripts_path' => $base . '/scripts', 'resource_path' => $base . '/resource/', 'cacti_server_os' => 'unix'];
    $GLOBALS['selectionCache'] = array_map(fn($file) => ['path' => $file], array_merge($skip, $keep));
    $GLOBALS['selectionLogs'] = $GLOBALS['selectionSaved'] = $GLOBALS['selectionPurged'] = [];
    $cwd = getcwd();
    mkdir($base, 0700, true);
    try {
        chdir($base);
        foreach ($dirs as $dir) {
            mkdir($dir, 0700);
        }
        foreach (array_merge($skip, $keep) as $file) {
            file_put_contents($file, "[info]\nname=sample\n");
        }
        update_resource_cache();
        expect(array_intersect($skip, $GLOBALS['selectionSaved']))->toBe([])
            ->and(array_diff($keep, $GLOBALS['selectionSaved']))->toBe([])
            ->and($GLOBALS['selectionPurged'])->toBe($skip);
        $GLOBALS['selectionLogs'] = [];
        cache_in_path($base . '/plugins/sample/tests/absent.php', 'plugins', false);
        expect($GLOBALS['selectionLogs'])->toBe([]);
        foreach ($skip as $file) {
            expect(should_ignore_from_replication($file))->toBeTrue();
        }
    } finally {
        chdir($cwd);
        $config = $previous;
        unset($GLOBALS['selectionLogs'], $GLOBALS['selectionSaved'], $GLOBALS['selectionPurged'], $GLOBALS['selectionCache']);
        foreach (array_merge($skip, $keep) as $file) {
            if (is_file($base . '/' . $file)) {
                unlink($base . '/' . $file);
            }
        }
        foreach (array_reverse($dirs) as $dir) {
            rmdir($base . '/' . $dir);
        }
        rmdir($base);
        rmdir($temp . '/tests');
        rmdir($temp);
    }
});
