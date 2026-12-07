<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The domain editor no longer shows the stored LDAP search password, so a
 * blank submission must keep it rather than overwrite it. The real
 * user_domains.php form_save() runs in a child process with the database
 * and request helpers replaced at their boundary.
 */

function ldap_search_password_save(bool $existing, string $submitted): array
{
    $root = dirname(__DIR__, 4);
    $program = <<<'CHILD'
        $root = $argv[1];
        $scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        require $root . '/tests/Helpers/PhpSource.php';
        $source = file_get_contents($root . '/user_domains.php');
        if (!is_string($source)) { throw new RuntimeException('user_domains.php is unreadable'); }
        $_REQUEST = array('save_component_domain_ldap' => '1', 'domain_id' => '4', 'type' => '1', 'user_id' => '0', 'domain_name' => 'directory', 'enabled' => 'on',
            'server' => 'ldap.example.test', 'port' => '389', 'port_ssl' => '636', 'proto_version' => '3', 'encryption' => '0', 'referrals' => '0', 'mode' => '2',
            'group_member_type' => '1', 'dn' => '', 'group_dn' => '', 'group_attrib' => '', 'search_base' => '', 'search_filter' => '', 'specific_dn' => 'cn=search',
            'specific_password' => $scenario['submitted'], 'cn_full_name' => '', 'cn_email' => '');
        $GLOBALS['saves'] = array();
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
        eval(test_php_function_source($source, 'form_save')); // nosemgrep: php.lang.security.eval-use.eval-use
        form_save();
        print json_encode($GLOBALS['saves']['user_domains_ldap'] ?? null, JSON_THROW_ON_ERROR);
        CHILD;
    $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, json_encode(array('existing' => $existing, 'submitted' => $submitted))), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    expect(is_resource($process))->toBeTrue();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0)->and($stderr)->toBe('');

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

test('a new directory without a search password stores an empty one', function () {
    expect(ldap_search_password_save(false, '')['specific_password'])->toBe('');
});
