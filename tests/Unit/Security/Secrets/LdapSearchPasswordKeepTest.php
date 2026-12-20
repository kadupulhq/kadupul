<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The domain editor no longer shows the stored LDAP search password, so a
 * blank submission must keep it rather than overwrite it; only the explicit
 * clear control removes it. The real
 * user_domains.php runs its save action in a child process with the
 * database and request helpers replaced at their boundary.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';

function ldap_search_password_save(bool $existing, string $submitted, bool $clear = false): array
{
    $root = dirname(__DIR__, 4);
    /* The page's own includes resolve in a scratch directory with empty stand-ins. */
    $directory = sys_get_temp_dir() . '/ldap-search-password-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    mkdir($directory . '/lib', 0700);
    foreach (array('include/auth.php', 'lib/poller.php', 'lib/utility.php') as $file) {
        file_put_contents($directory . '/' . $file, '<?php');
    }
    $program = <<<'CHILD'
        $root = $argv[1];
        $scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        $_REQUEST = array('action' => 'save', 'save_component_domain_ldap' => '1', 'domain_id' => '4', 'type' => '1', 'user_id' => '0', 'domain_name' => 'directory', 'enabled' => 'on',
            'server' => 'ldap.example.test', 'port' => '389', 'port_ssl' => '636', 'proto_version' => '3', 'encryption' => '0', 'referrals' => '0', 'mode' => '2',
            'group_member_type' => '1', 'dn' => '', 'group_dn' => '', 'group_attrib' => '', 'search_base' => '', 'search_filter' => '', 'specific_dn' => 'cn=search',
            'specific_password' => $scenario['submitted'], 'cn_full_name' => '', 'cn_email' => '');
        if ($scenario['clear']) { $_REQUEST['specific_password_clear'] = 'on'; }
        $GLOBALS['saves'] = array();
        function __($text, ...$arguments) { return $text; }
        function cacti_require_post_actions($actions) {}
        function set_default_action($default = '') {}
        function get_request_var($name) { return $_REQUEST[$name] ?? ''; }
        function isset_request_var($name) { return isset($_REQUEST[$name]); }
        function get_nfilter_request_var($name, $default = '') { return $_REQUEST[$name] ?? $default; }
        function get_filter_request_var($name) { return $_REQUEST[$name] ?? ''; }
        function form_input_validate($value, ...$arguments) { return $value; }
        function is_error_message() { return false; }
        function raise_message($id) {}
        function db_execute_prepared(...$arguments) { return true; }
        function db_fetch_cell_prepared($sql, $params = array()) {
            if ($sql !== 'SELECT COUNT(*) FROM user_domains_ldap WHERE domain_id = ?' || $params !== array(4)) { throw new RuntimeException('Unexpected query'); }
            return $GLOBALS['scenario']['existing'] ? '1' : '0';
        }
        function sql_save($save, $table, ...$arguments) { $GLOBALS['saves'][$table] = $save; return 4; }
        register_shutdown_function(static function () {
            if (isset($GLOBALS['saves']['user_domains_ldap'])) {
                $GLOBALS['nativeChildCoverageMarkers'][] = 'ldap-search-password-save';
            }
            print json_encode($GLOBALS['saves']['user_domains_ldap'] ?? null, JSON_THROW_ON_ERROR);
        });
        $GLOBALS['scenario'] = $scenario;
        require $root . '/lib/user_domains.php';
        api_user_domain_form_save();
        CHILD;
    $scenario = array('existing' => $existing, 'submitted' => $submitted, 'clear' => $clear);
    $registration = child_coverage_registration(__FILE__, 'ldap-search-password', $scenario, array('ldap-search-password-save'), array('lib/user_domains.php'), array('lib/user_domains.php'));
    $registration['collectorPrelude'] = 'define("LDAP_SEARCH_PASSWORD_NATIVE_TEST_COVERAGE", true);';

    try {
        $process = proc_open(child_coverage_command(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, json_encode($scenario)), $coverage_dir, $registration), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory);
        expect(is_resource($process))->toBeTrue();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)->and($stderr)->toBe('');
        child_coverage_collect($coverage_dir);
    } finally {
        foreach (array('include/auth.php', 'lib/poller.php', 'lib/utility.php') as $file) {
            unlink($directory . '/' . $file);
        }
        rmdir($directory . '/include');
        rmdir($directory . '/lib');
        rmdir($directory);
    }

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

test('a blank search password keeps the stored one', function () {
    $save = ldap_search_password_save(true, '');

    expect($save)->toHaveKey('specific_dn')
        ->and($save)->not->toHaveKey('specific_password');
});

test('a new search password replaces the stored one', function () {
    expect(ldap_search_password_save(true, 'replacement')['specific_password'])->toBe('replacement');
});

test('an explicit clear request removes the stored search password', function () {
    $save = ldap_search_password_save(true, '', true);

    expect($save)->toHaveKey('specific_password')
        ->and($save['specific_password'])->toBe('');
});

test('a clear request wins over a typed search password', function () {
    expect(ldap_search_password_save(true, 'typed', true)['specific_password'])->toBe('');
});

test('a new directory without a search password stores an empty one', function () {
    expect(ldap_search_password_save(false, '')['specific_password'])->toBe('');
});
