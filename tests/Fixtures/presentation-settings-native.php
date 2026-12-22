<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
[, $root,$directory,$case] = $argv;
require_once $root . '/tests/Helpers/PresentationSettingsEvidence.php';
$cases = array('general-selected','general-empty','general-multi-scalar','path-valid','path-invalid','auth-password-retain','auth-password-change','auth-password-mismatch', 'font-installed', 'font-uninstalled', 'font-empty', 'font-unavailable', 'font-malformed', 'font-theme-hidden');
if (!in_array($case, $cases, true) || !is_dir($directory)) {
    throw new RuntimeException('Unknown native settings save scenario');
}
// Bootstrap the legacy runtime without rendering a page; the observer then
// runs the settings worker body against an owned database.
$scenarios = require $root . '/tests/Fixtures/legacy-form-golden-scenarios.php';
$scenario = array('form' => array('config' => array(), 'fields' => array()), 'request' => array('header' => 'false'),
    'db' => $scenarios['pages']['user_group_admin-edit']['db']);
$bytes = json_encode($scenario, JSON_THROW_ON_ERROR);
if (file_put_contents($directory . '/scenario.json', $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Cannot retain settings bootstrap');
}
define('PRESENTATION_PAGE_NATIVE', true);
$GLOBALS['nativePresentationObserver'] = static function (array $rendered) use ($root, $directory, $case): void {
    if (LegacyFormGoldenFiles::$transformedIncludes !== 0 || $rendered['diagnostics'] !== array()) {
        throw new RuntimeException('Settings bootstrap must execute original source cleanly');
    }
    $validateWorkers = static function () use ($root): void {
        $registered = array_flip(PresentationSettingsEvidence::sources());
        foreach (get_included_files() as $file) {
            if (str_starts_with($file, $root . '/')) {
                $relative = substr($file, strlen($root) + 1);
                if (!str_starts_with($relative, 'include/vendor/') && !str_starts_with($relative, 'tests/vendor/') && !isset($registered[$relative])) {
                    throw new RuntimeException('Unregistered settings worker: ' . $relative);
                }
            }
        }
    };
    $validateWorkers();
    $db = PresentationMutationEvidence::database($root, $directory);
    PresentationMutationEvidence::createCanonicalTables($db, $root, array_values(array_diff(PresentationSettingsEvidence::tables(), PresentationMutationEvidence::tables())));
    // The Authentication tab lists template accounts from user_auth.
    PresentationMutationEvidence::createCanonicalTables($db, $root, array('user_auth'));
    $db->createFunction('UNIX_TIMESTAMP', static fn(?string $value = null): int => $value === null ? time() : (strtotime($value) ?: 0));
    $insert = static function (string $table, array $row) use ($db): void {
        $cols = array_keys($row);
        $db->prepare('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
    };
    $insert('version', array('cacti' => '1.2.40'));
    $insert('settings', array('name' => 'unrelated_setting','value' => 'Retain exactly'));
    $insert('settings', array('name' => 'ldap_specific_password','value' => 'fixture-old-value'));
    foreach (array('cactiApplVersion','cactiApplPollerEnabled') as $name) {
        $insert('snmpagent_cache', array('oid' => $name,'name' => $name,'mib' => 'CACTI-MIB','value' => 'old')) ;
    }
    $fontCase = str_starts_with($case, 'font-');
    $priorPath = getenv('PATH');
    if ($fontCase) {
        $insert('settings', array('name' => 'title_font', 'value' => 'Old Uninstalled'));
        $insert('settings', array('name' => 'title_size', 'value' => '14'));
        foreach (array('path_cactilog' => $directory . '/cacti.log', 'log_destination' => '1', 'log_verbosity' => '5') as $name => $value) $insert('settings', array('name' => $name, 'value' => $value));
        if (!mkdir($directory . '/fontconfig', 0700)) throw new RuntimeException('Cannot create owned fontconfig port');
        if ($case !== 'font-unavailable') {
            $fontSource = $root . '/tests/Fixtures/presentation-fontconfig-list.sh';
            $fontExecutable = $directory . '/fontconfig/fc-list';
            if (!copy($fontSource, $fontExecutable) || !chmod($fontExecutable, 0700) || hash_file('sha256', $fontSource) !== hash_file('sha256', $fontExecutable)) {
                throw new RuntimeException('Owned fontconfig producer was not an identical admitted source');
            }
        }
        putenv('PATH=' . $directory . '/fontconfig');
    }
    $before = PresentationSettingsEvidence::snapshot($db);
    $tab = $fontCase ? 'visual' : (str_starts_with($case, 'path-') ? 'path' : (str_starts_with($case, 'auth-') ? 'authentication' : 'general'));
    $request = array();
    $expected = array('unrelated_setting' => 'Retain exactly','ldap_specific_password' => 'fixture-old-value');
    if ($fontCase) {
        $font = match ($case) {
            'font-uninstalled' => 'Missing Native Family', 'font-malformed' => '/not/a/font.ttf',
            'font-empty' => '', 'font-theme-hidden' => 'Old Uninstalled', default => 'Native Serif Bold',
        };
        $request += array('font_method' => $case === 'font-theme-hidden' ? '1' : '0', 'title_font' => $font,
            'title_size' => $case === 'font-uninstalled' || $case === 'font-malformed' ? '4' : '12.5');
        $expected['title_font'] = in_array($case, array('font-uninstalled', 'font-malformed'), true) ? 'Old Uninstalled' : $font;
        $expected['title_size'] = in_array($case, array('font-uninstalled', 'font-malformed'), true) ? '14' : '12.5';
    } elseif ($tab === 'general') {
        // global.php lists these as header-less scripts; the form harness leaves that list empty.
        $GLOBALS['settings']['general']['selective_debug']['array'] += array('poller.php' => 'poller.php', 'cmd.php' => 'cmd.php');
        $request += array('log_pstats' => 'on', 'data_source_trace' => 'on','selective_debug' => array('poller.php','cmd.php'),'selective_device_debug' => '100,101','log_verbosity' => '3');
        if ($case === 'general-empty') {
            $request = array();
        }
        if ($case === 'general-multi-scalar') {
            $request['selective_debug'] = 'poller.php';
        }
        $expected += array('log_pstats' => $case === 'general-empty' ? '' : 'on','log_pwarn' => '', 'data_source_trace' => $case === 'general-empty' ? '' : 'on','log_perror' => '','selective_debug' => $case === 'general-empty' ? '' : ($case === 'general-multi-scalar' ? 'poller.php' : 'poller.php,cmd.php'),'selective_plugin_debug' => '');
        if ($case !== 'general-empty') {
            $expected['selective_device_debug'] = '100,101';
            $expected['log_verbosity'] = '3';
        }
    } elseif ($tab === 'path') {
        foreach ($GLOBALS['settings']['path'] as $name => $field) {
            if ($field['method'] === 'filepath' || $field['method'] === 'dirpath') {
                $request[$name] = '';
            }
        }
        $request['path_php_binary'] = PHP_BINARY;
        $request['path_cactilog'] = $directory . '/owned.log';
        $request['path_stderrlog'] = $directory . '/owned-stderr.log';
        $request['rrd_archive'] = $directory;
        if ($case === 'path-invalid') {
            $request['path_php_binary'] = $directory . '/missing-binary';
            $request['path_cactilog'] = $directory . '/wrong.txt';
            $request['rrd_archive'] = $directory . '/missing-directory';
        }
        // A refused save is all-or-nothing, so the valid blank paths are not written either.
        if ($case === 'path-valid') {
            $expected['path_spine_config'] = '';
            $expected['path_php_binary'] = PHP_BINARY;
            $expected['path_cactilog'] = $directory . '/owned.log';
            $expected['rrd_archive'] = $directory;
        }
    } else {
        $request['ldap_specific_password'] = $case === 'auth-password-retain' ? '' : 'fixture-new-value';
        $request['ldap_specific_password_confirm'] = $case === 'auth-password-mismatch' ? 'fixture-mismatch' : $request['ldap_specific_password'];
        if ($case === 'auth-password-change') {
            $expected['ldap_specific_password'] = 'fixture-new-value';
        }
    }
    $key = $GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'];
    $prior = $GLOBALS['database_sessions'][$key];
    $GLOBALS['database_sessions'][$key] = $db;
    $priorLocal = $GLOBALS['local_db_cnn_id'] ?? null;
    $GLOBALS['local_db_cnn_id'] = $db;
    try {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new RuntimeException('Cannot restore owned native settings session');
        }
        unset($_SESSION['sess_config_array']);
        $_GET = array();
        $GLOBALS['_CACTI_REQUEST'] = array();
        $GLOBALS['disable_log_rotation'] = false;
        require_once $root . '/lib/settings_worker.php';
        ob_start();
        $outcome = settings_worker_run(array('operation' => 'save', 'tab' => $tab, 'fields' => $request));
        $html = ob_get_clean();
        $result = $outcome['result'] ?? null;
        if (!is_array($result)) {
            throw new RuntimeException('Settings worker returned no save result');
        }
        $validateWorkers();
        if ($fontCase) {
            if (graph_font_size('72.1', 'fallback') !== 72 || graph_font_size('4', 'fallback') !== 'fallback' || graph_font_size('12.5', 8) !== 12.5) {
                throw new RuntimeException('Native stored font size cap/fallback/type contract changed');
            }
            if (settings_value_passes_filter('title_size', '4', false) !== false || settings_value_passes_filter('title_size', '12.5', true) !== true || settings_value_passes_filter('no_such_font_setting', 'anything') !== true) {
                throw new RuntimeException('Actual shared font-setting filters lost metadata or unknown-setting behavior');
            }
            if ($case !== 'font-unavailable' && hash_file('sha256', $fontSource) !== hash_file('sha256', $fontExecutable)) {
                throw new RuntimeException('Owned fontconfig evidence changed during production process handoff');
            }
            $log = is_file($directory . '/cacti.log') ? file_get_contents($directory . '/cacti.log') : '';
            $unchecked = str_contains($log === false ? '' : $log, 'was saved without checking that it is installed');
            if (($case === 'font-unavailable') !== $unchecked) throw new RuntimeException('Fontconfig omission was not reported exactly at the actual unchecked boundary');
        }
        $after = PresentationSettingsEvidence::snapshot($db);
        $stored = array_column($after['settings'], 'value', 'name');
        foreach ($expected as $name => $value) {
            if (!array_key_exists($name, $stored) || $stored[$name] !== $value) {
                throw new RuntimeException('Settings persisted value/omission mismatch: ' . $name);
            }
        }
        $errorCase = in_array($case, array('path-invalid','auth-password-mismatch', 'font-uninstalled', 'font-malformed'), true);
        if ($errorCase !== ($result['status'] === 'invalid') || $errorCase === ($result['invalid'] === array())) {
            throw new RuntimeException('Settings save validation outcome mismatch: ' . $case . ' fields=' . json_encode($result['invalid']));
        }
        if (!$errorCase && $result['status'] !== 'saved') {
            throw new RuntimeException('Settings caller reported the wrong success/error outcome');
        }
        if ($case === 'path-invalid') {
            foreach (array('path_php_binary','path_cactilog','rrd_archive','path_spine_config') as $name) {
                if (isset($stored[$name])) {
                    throw new RuntimeException('Invalid path was persisted');
                }
            }
        }
        if ($after['poller'] !== array()) {
            throw new RuntimeException('Settings save unexpectedly allocated a remote collector');
        }
        foreach ($after['snmpagent_cache'] as $row) {
            // A refused save writes nothing, so the SNMP cache keeps its prior values.
            $expectedValue = $errorCase ? 'old' : ($row['name'] === 'cactiApplVersion' ? '1.2.40' : '1');
            if ($row['value'] !== $expectedValue) {
                throw new RuntimeException('Actual local SNMP settings handoff missing');
            }
        }
        if ($html !== '') {
            throw new RuntimeException('Settings save unexpectedly rendered a success page');
        }
        if (($GLOBALS['diagnostics'] ?? array()) !== array()) {
            throw new RuntimeException('Actual presentation caller emitted unexpected diagnostics: ' . implode('; ', $GLOBALS['diagnostics']));
        }
        $bytes = json_encode(array('case' => $case,'before' => $before,'after' => $after,'errors' => $result['invalid'],'messages' => $result['messages']), JSON_THROW_ON_ERROR);
        if (file_put_contents($directory . '/outcome.json', $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot retain settings outcome');
        }
        $GLOBALS['presentationSettingsMarkers'] = PresentationSettingsEvidence::markers($case);
    } finally {
        $GLOBALS['database_sessions'][$key] = $prior;
        $GLOBALS['local_db_cnn_id'] = $priorLocal;
        if ($fontCase) putenv($priorPath === false ? 'PATH' : 'PATH=' . $priorPath);
    }
};

if (getenv('PRESENTATION_SETTINGS_COVERAGE') === '1') {
    require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $testLoader = NativeChildCoverageEvidence::loadLibrary($root);
    $filter = new SebastianBergmann\CodeCoverage\Filter();
    foreach (array('lib/settings_worker.php', 'src/Platform/Domain/Settings/SettingsSubmission.php', 'src/Platform/Infrastructure/Legacy/SettingsRuntime.php', 'lib/database.php', 'lib/mib_cache.php', 'lib/functions.php', 'lib/graph_fonts.php', 'src/Graphing/Domain/Font/GraphFontResolver.php', 'src/Graphing/Infrastructure/Fontconfig/InstalledFontFamilies.php') as $source) {
        $filter->includeFile($root . '/' . $source);
    }
    $coverage = new SebastianBergmann\CodeCoverage\CodeCoverage((new SebastianBergmann\CodeCoverage\Driver\Selector())->forLineCoverage($filter), $filter);
    $snapshot = NativeChildCoverageEvidence::snapshot($root, 'tests/Fixtures/presentation-settings-native.php', $case, PresentationSettingsEvidence::sources());
    $coverage->start('persisted presentation ' . $case);
    register_shutdown_function(static function () use ($coverage, $snapshot, $root, $directory, $case, $testLoader): void {
        register_shutdown_function(static function () use ($coverage, $snapshot, $root, $directory, $case, $testLoader): void {
            if (($GLOBALS['presentationSettingsMarkers'] ?? array()) !== PresentationSettingsEvidence::markers($case)) {
                throw new RuntimeException('Persisted mutation assertions incomplete');
            }
            $testLoader->unregister();
            $testLoader->register(true);
            $coverage->stop();
            $report = $directory . '/settings.coverage';
            $bytes = serialize($coverage);
            if (file_put_contents($report, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Cannot retain persisted mutation coverage');
            }
            NativeChildCoverageEvidence::write($report, $root, $snapshot, PresentationSettingsEvidence::markers($case));
        });
    });
}
$argv = array(__FILE__, $root, $directory);
require $root . '/tests/Fixtures/legacy-form-golden.php';
