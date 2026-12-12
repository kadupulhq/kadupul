<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The Primary Admin setting is concatenated into the Guest User and User
 * Template dropdown queries as an id list. The shipped
 * include/global_settings.php runs in a child process with the database
 * stubbed, so the assertions are made on the SQL text it would execute. The
 * save side runs the settings runtime against those same settings.
 */

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function admin_account_prelude(array $scenario): string
{
    $root = dirname(__DIR__, 3);

    return '$scenario = ' . var_export($scenario, true) . ";\n\$root = " . var_export($root, true) . ";\n" . <<<'PHP'
$GLOBALS['scenario'] = $scenario;
$config = array('base_path' => $root, 'library_path' => $root . '/lib', 'include_path' => $root . '/include', 'cacti_server_os' => 'unix', 'is_web' => false, 'poller_id' => 1, 'url_path' => '/');

$_SESSION = $scenario['session'];
$GLOBALS['queries'] = array();
$GLOBALS['writes'] = array();
$GLOBALS['messages'] = array();

// global_settings.php reads option arrays that global_arrays.php would define.
set_error_handler(function ($errno, $errstr) {
    return strpos($errstr, 'Undefined variable $') === 0;
}, E_WARNING);

function __($text, ...$args)
{
    return $args ? vsprintf($text, $args) : $text;
}

function __x($context, $text, ...$args)
{
    return __($text, ...$args);
}

function __n($singular, $plural, $number)
{
    return $number == 1 ? $singular : $plural;
}

function __esc($text, ...$args)
{
    return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
}

function db_table_exists($table)
{
    return false;
}

function db_fetch_cell($sql)
{
    $GLOBALS['queries'][] = $sql;

    return $GLOBALS['scenario']['admin_user'];
}

function db_qstr($value)
{
    return "'" . addslashes((string) $value) . "'";
}

function read_config_option($name, $force = false)
{
    return $name == 'poller_interval' ? 300 : '';
}

function is_realm_allowed($realm)
{
    return true;
}

function api_plugin_hook($name)
{
}

function api_plugin_hook_function($name, $args = '')
{
    return $args;
}

function get_installed_locales()
{
    return array('en-US' => 'English');
}

function get_new_user_default_language()
{
    return 'en-US';
}

require $root . '/include/global_constants.php';

$user_auth_realm_filenames = array();
$no_http_header_files = array();

require $root . '/include/global_settings.php';

restore_error_handler();
PHP;
}

/** Decode the JSON a child printed, or fail with what it wrote. */
function admin_account_child(string $code): array
{
    $run = test_php_run(array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED), '-r', $code));
    $decoded = json_decode($run['out'], true);

    if (!is_array($decoded)) {
        throw new RuntimeException('child process failed: ' . $run['out'] . $run['err']);
    }

    return $decoded;
}

/**
 * @param string|false $admin_user the stored settings value, false when the row is absent
 */
function admin_account_run($admin_user, array $session): array
{
    return admin_account_child(admin_account_prelude(array('admin_user' => $admin_user, 'session' => $session)) . <<<'PHP'

print json_encode(array(
    'guest' => $settings['authentication']['guest_user']['sql'],
    'template' => $settings['authentication']['user_template']['sql'],
    'session' => $_SESSION['admin_account'] ?? null,
    'queries' => $GLOBALS['queries'],
));
PHP);
}

/**
 * Save the Authentication tab through the settings runtime the Symfony
 * settings page uses, over the shipped include/global_settings.php.
 */
function admin_account_save(string $posted): array
{
    $scenario = array('admin_user' => '1', 'session' => array(), 'posted' => array('admin_user' => $posted));

    return admin_account_child(admin_account_prelude($scenario) . "\nrequire " . var_export(dirname(__DIR__, 3) . '/include/vendor/autoload.php', true) . ";\n" . <<<'PHP'
$backend = new class implements \Kadupul\Platform\Infrastructure\Legacy\SettingsBackend {
    public array $writes = array();
    public function stored(string $name, bool $local): ?string { return $name === 'admin_user' ? '1' : null; }
    // The Primary Admin choices: one local account besides No User.
    public function rows(string $sql): array { return str_contains($sql, 'FROM user_auth') ? array(array('id' => '7', 'name' => 'admin')) : array(); }
    public function languages(): array { return array(); }
    public function colors(): array { return array(); }
    public function treeBranches(int $treeId): array { return array(); }
    public function usableRegex(string $expression): bool { return true; }
    public function collectors(): int { return 1; }
    public function save(\Kadupul\Platform\Domain\Settings\SettingsChange $change): void { $this->writes = array_column($change->writes, 'value', 'name'); }
    public function afterSave(): void {}
    public function replicate(array $rows): array { return array(); }
    public function forgetCachedSettings(): void {}
    public function phrases(string $tabLabel): array { return array(); }
    public function translate(string $message, int|string ...$arguments): string { return $message; }
};
$paths = new class implements \Kadupul\Platform\Domain\Settings\SettingsPaths {
    public function isDirectory(string $path): bool { return false; }
    public function exists(string $path): bool { return false; }
};
$result = (new \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime($backend, 1))->save($settings, 'authentication', $scenario['posted'], $paths, static fn(): array => array());

print json_encode(array(
    'writes' => $backend->writes,
    'messages' => array_map(static fn(array $message): int|false => array_search($message['text'], \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime::MESSAGES, true), $result['messages']),
    'errors' => array_combine($result['invalid'], $result['invalid']),
));
PHP);
}

/** The id list inside NOT IN, or the whole statement when it does not match. */
function admin_account_list(string $sql): string
{
    $prefix = 'SELECT id AS id, username AS name FROM user_auth WHERE realm = 0 AND id NOT IN (';
    $suffix = ') ORDER BY username';

    if (strpos($sql, $prefix) !== 0 || substr($sql, -strlen($suffix)) !== $suffix) {
        return $sql;
    }

    return substr($sql, strlen($prefix), -strlen($suffix));
}

dataset('injected admin_user values', array(
    'union' => array('1) UNION SELECT password FROM user_auth WHERE id IN (1'),
    'or' => array('1 OR 1=1'),
    'quote' => array("'"),
    'hex' => array('0x41'),
    'exponent' => array('1e3'),
    'space' => array(' 7'),
    'newline' => array("7\n"),
    'negative' => array('-5'),
    'empty' => array(''),
    'zero' => array('0'),
    'absent row' => array(false),
));

test('the first request of a session lists only integer ids', function ($admin_user) {
    $result = admin_account_run($admin_user, array('sess_user_id' => 3));

    expect(admin_account_list($result['guest']))->toBe('3')
        ->and(admin_account_list($result['template']))->toBe('3')
        ->and($result['session'])->toBe('3');
})->with('injected admin_user values');

test('a later request with a quoted session value from an earlier release is rebuilt', function ($admin_user) {
    $old = "'" . addslashes((string) $admin_user) . "', 3";

    $result = admin_account_run($admin_user, array('sess_user_id' => 3, 'admin_account' => $old));

    expect(admin_account_list($result['guest']))->toBe('3')
        ->and(admin_account_list($result['template']))->toBe('3')
        ->and($result['session'])->toBe('3');
})->with('injected admin_user values');

test('a stored number too large for an id stays a digit list', function () {
    $result = admin_account_run('99999999999999999999', array('sess_user_id' => 3));

    expect(admin_account_list($result['guest']))->toMatch('/^[0-9]+(, [0-9]+)*$/D')
        ->and(admin_account_list($result['guest']))->toEndWith(', 3');
});

test('a valid Primary Admin and the session user are both excluded', function () {
    $first = admin_account_run('7', array('sess_user_id' => 3));

    expect(admin_account_list($first['guest']))->toBe('7, 3')
        ->and(admin_account_list($first['template']))->toBe('7, 3')
        ->and($first['session'])->toBe('7, 3');

    $later = admin_account_run('99', array('sess_user_id' => 3, 'admin_account' => '7, 3'));

    expect(admin_account_list($later['guest']))->toBe('7, 3')
        ->and($later['queries'])->toBe(array());

    $upgraded = admin_account_run('7', array('sess_user_id' => 3, 'admin_account' => "'7', 3"));

    expect(admin_account_list($upgraded['guest']))->toBe('7, 3')
        ->and($upgraded['session'])->toBe('7, 3');
});

test('a tampered session value never reaches the query', function () {
    $result = admin_account_run('7', array('sess_user_id' => 3, 'admin_account' => '3) OR (1'));

    expect(admin_account_list($result['guest']))->toBe('7, 3');
});

test('without a session the lists keep the 0 default and read nothing', function () {
    $result = admin_account_run('1) OR (1', array());

    expect(admin_account_list($result['guest']))->toBe('0')
        ->and($result['queries'])->toBe(array())
        ->and($result['session'])->toBeNull();
});

test('a non-integer Primary Admin is not saved', function ($posted) {
    $result = admin_account_save($posted);

    expect($result['writes'])->not->toHaveKey('admin_user')
        ->and($result['errors'])->toHaveKey('admin_user')
        ->and($result['messages'])->toContain(3);
})->with(array(
    'union' => array('1) UNION SELECT password FROM user_auth WHERE id IN (1'),
    'or' => array('1 OR 1=1'),
    'quote' => array("'"),
    'hex' => array('0x41'),
    'exponent' => array('1e3'),
    'space' => array(' 7'),
    'newline' => array("7\n"),
    'negative' => array('-5'),
    'huge' => array('99999999999999999999'),
));

test('a listed user id and No User still save', function ($posted) {
    $result = admin_account_save($posted);

    expect($result['writes'])->toHaveKey('admin_user')
        ->and($result['writes']['admin_user'])->toBe($posted)
        ->and($result['errors'])->toBe(array())
        ->and($result['messages'])->toBe(array(1));
})->with(array(
    'id' => array('7'),
    'no user' => array('0'),
));

// The page offers only the listed accounts, so an id it never listed is refused too.
test('an empty value or an unlisted id is not saved', function ($posted) {
    $result = admin_account_save($posted);

    expect($result['writes'])->toBe(array())
        ->and($result['errors'])->toBe(array('admin_user' => 'admin_user'))
        ->and($result['messages'])->toBe(array(35, 3));
})->with(array(
    'empty' => array(''),
    'unlisted id' => array('8'),
));
