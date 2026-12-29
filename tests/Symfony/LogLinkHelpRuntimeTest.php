<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LogLinkHelpRuntime;

use Kadupul\Platform\Infrastructure\Legacy\HelpErrorRuntime;
use Kadupul\Platform\Infrastructure\Legacy\LogPurgeRuntime;
use Kadupul\Platform\Infrastructure\Legacy\LogViewRuntime;

use function Kadupul\Tests\isolated;

// The worker side of the log, link and help pages against the production
// lib/ helpers. Only the database, realm and mail boundaries are replaced, so
// each test runs alone: lib/ declares global functions.

beforeEach(function (): void {
    $this->root = dirname(__DIR__, 2);
    $this->directory = sys_get_temp_dir() . '/kadupul-runtime-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/log', 0700, true);
});

afterEach(function (): void {
    $remove = static function (string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    };
    $remove($this->directory);
});

/** @param list<int> $realms @param array<string, string> $options */
function boot(array $realms, array $options = [], ?array $link = null): void
{
    require_once test()->root . '/include/global_constants.php';
    $GLOBALS['runtime_fixture'] = ['realms' => $realms, 'link' => $link, 'mail' => [], 'claims' => [], 'set' => []];
    eval(<<<'PHP'
            function is_realm_allowed($realm, $reset = false)
            {
                return in_array($realm, $GLOBALS['runtime_fixture']['realms'], true);
            }

            function db_fetch_row_prepared($sql, $params = [], $log = true)
            {
                return $GLOBALS['runtime_fixture']['link'] ?? [];
            }

            function db_fetch_cell_prepared($sql, $params = [], $column = '', $log = true)
            {
                return str_contains($sql, 'username') ? 'operator' : '';
            }

            function db_fetch_assoc_prepared($sql, $params = [], $log = true)
            {
                return [];
            }

            function db_fetch_assoc($sql, $log = true)
            {
                return str_contains($sql, 'FROM host') ? [['id' => 7, 'description' => 'Rack A & B']] : [];
            }

            function db_fetch_cell($sql, $column = '', $log = true)
            {
                return '';
            }

            function db_execute_prepared($sql, $params = [], $log = true)
            {
                return true;
            }

            function api_plugin_is_enabled($plugin)
            {
                return false;
            }

            function api_plugin_hook_function($name, $data = '')
            {
                return $data;
            }

            function debounce_claim_notification($key, $window = 7200)
            {
                $GLOBALS['runtime_fixture']['claims'][] = $key;
                return !in_array($key, array_slice($GLOBALS['runtime_fixture']['claims'], 0, -1), true);
            }

            function admin_email($subject, $message)
            {
                $GLOBALS['runtime_fixture']['mail'][] = [$subject, $message];
            }

            function read_config_option($name, $force = false)
            {
                return $GLOBALS['config']['config_options_array'][$name] ?? '';
            }

            function set_config_option($name, $value, $remote = false)
            {
                $GLOBALS['runtime_fixture']['set'][$name] = $value;
                $GLOBALS['config']['config_options_array'][$name] = $value;
                return true;
            }

            function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '')
            {
                file_put_contents($GLOBALS['config']['config_options_array']['path_cactilog'], date('Y-m-d H:i:s') . ' - ' . $environ . ' ' . $string . "\n", FILE_APPEND);
                return true;
            }

            function get_username($user_id)
            {
                return 'operator';
            }

            function raise_message($message_id, $message = '', $message_level = 0)
            {
                // A test can stand for a purge that raised no outcome.
                if (!($GLOBALS['runtime_fixture']['silent'] ?? false)) {
                    $_SESSION['sess_messages'][$message_id] = $message_id;
                }
            }

            function force_session_data()
            {
            }

            function __(...$arguments)
            {
                return sprintf(...$arguments);
            }

            function __esc(...$arguments)
            {
                return htmlspecialchars(sprintf(...$arguments));
            }
            PHP);
    $GLOBALS['config'] = [
        'base_path' => test()->directory, 'url_path' => '/kadupul/', 'is_web' => false, 'poller_id' => 1,
        'config_options_array' => $options + [
            'path_cactilog' => test()->directory . '/log/cacti.log', 'path_stderrlog' => '', 'log_verbosity' => '2',
            'num_rows_log' => '500', 'max_display_rows' => '1000', 'log_refresh_interval' => '60', 'clog_exclude' => '',
            'selective_debug' => '', 'selective_plugin_debug' => '', 'log_destination' => '1',
        ],
    ];
    $_SESSION = ['sess_user_id' => 42];
    // The production helpers the runtimes call; their database and session
    // neighbours above are replaced.
    require_once test()->root . '/tests/Helpers/PhpSource.php';
    foreach (['lib/functions.php' => ['tail_file', 'determine_display_log_entry', 'cacti_path_is_within', 'cacti_normalize_windows_path', 'cacti_sizeof', 'get_current_page', 'check_changed', 'kill_session_var', 'is_base64_encoded'],
        'lib/html.php' => ['html_escape', 'html_escape_charset']] as $file => $functions) {
        $source = file_get_contents(test()->root . '/' . $file);
        expect($source)->toBeString();
        foreach ($functions as $function) {
            eval(test_php_function_source($source, $function));
        }
    }
    require_once test()->root . '/lib/html_utility.php';
}

test('log purge needs log administration and reports each outcome', function (): void {
    isolated(function (): void {
        boot([19]);
        try {
            (new LogPurgeRuntime())->purge('cacti.log');
            $this->fail('Log Viewing alone must not purge.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Log administration was revoked.');
        }
        $GLOBALS['runtime_fixture']['realms'] = [18];
        file_put_contents($this->directory . '/log/cacti.log', "old line\n");
        file_put_contents($this->directory . '/log/cacti.log-20261201', "archived\n");
        $_SESSION['sess_messages'] = ['other_page' => 'kept', 'clog_purged' => 'stale'];

        expect((new LogPurgeRuntime())->purge('passwd'))->toBe(['outcome' => 'clog_invalid'])
            ->and((new LogPurgeRuntime())->purge('cacti.log-20250101'))->toBe(['outcome' => 'clog_missing'])
            ->and((new LogPurgeRuntime())->purge('cacti.log-20261201'))->toBe(['outcome' => 'clog_remove'])
            ->and($this->directory . '/log/cacti.log-20261201')->not->toBeFile()
            ->and((new LogPurgeRuntime())->purge('cacti.log'))->toBe(['outcome' => 'clog_purged']);
        $log = (string) file_get_contents($this->directory . '/log/cacti.log');
        expect($log)->not->toContain('old line')
            ->toContain('Log Cleared from Web Management Interface');
        // Messages another page raised survive; the stale purge message is restored, not reported.
        expect($_SESSION['sess_messages'])->toEqualCanonicalizing(['other_page' => 'kept', 'clog_purged' => 'stale']);

        // A purge that raised no outcome is not reported as any outcome, and
        // the stale message is still not taken for it.
        $GLOBALS['runtime_fixture']['silent'] = true;
        file_put_contents($this->directory . '/log/cacti.log-20261202', "archived\n");
        expect(fn() => (new LogPurgeRuntime())->purge('cacti.log-20261202'))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('The log purge outcome could not be confirmed.');
        }, message: 'A purge without an outcome must not be confirmed.');
        expect($_SESSION['sess_messages'])->toEqualCanonicalizing(['other_page' => 'kept', 'clog_purged' => 'stale']);
    });
});

test('log view checks the realm and applies the exclusion to viewers only', function (): void {
    isolated(function (): void {
        file_put_contents($this->directory . '/log/cacti.log', "2026-12-01 STATS: secret-host polled\n2026-12-01 ERROR: Device[7] failed\n");
        boot([], ['clog_exclude' => '/secret/']);
        foreach ([true, false] as $administrator) {
            expect(fn() => (new LogViewRuntime())->view($administrator, [], false))->toThrow(function (\RuntimeException $error): void {
                expect($error->getMessage())->toBe('Log access was revoked.');
            }, message: 'A viewer without a log realm must be refused.');
        }
        $GLOBALS['runtime_fixture']['realms'] = [19];
        expect(fn() => (new LogViewRuntime())->view(true, [], false))->toThrow(\RuntimeException::class, message: 'Log Viewing must not open the administrator view.');
        $viewer = (new LogViewRuntime())->view(false, ['reverse' => '2'], false);
        expect($viewer['scope'])->toBe('filtered');
        // The excluded line is gone; the device reference became an edit link.
        expect($viewer['rows'])->toHaveCount(1)
            ->and($viewer['rows'][0][0])->toBe('clogError')
            ->and($viewer['rows'][0][1])->toContain("host.php?action=edit&amp;id=7")
            ->and(implode('', array_column($viewer['rows'], 1)))->not->toContain('secret-host')
            ->and($viewer['limited'])->toBeFalse();

        $GLOBALS['runtime_fixture']['realms'] = [18];
        $administrator = (new LogViewRuntime())->view(true, ['reverse' => '2'], true);
        expect($administrator['scope'])->toBe('admin')
            ->and($administrator['rows'])->toHaveCount(2);

        $device = (new LogViewRuntime())->view(true, ['rfilter' => 'rack a & b'], false);
        expect($device['rows'])->toHaveCount(1)
            ->and($device['rows'][0][1])->toContain('failed');

        // A valid search pattern reaches tail_file() and is returned as typed.
        $searched = (new LogViewRuntime())->view(true, ['reverse' => '2', 'rfilter' => 'Device\\[7\\]'], false);
        expect($searched['regex_error'])->toBeNull()
            ->and($searched['filters']['rfilter'])->toBe('Device\\[7\\]')
            ->and($searched['rows'])->toHaveCount(1)
            ->and($searched['rows'][0][1])->toContain('failed');
    });
});

test('a broken exclusion withholds lines and is reported once per hour', function (): void {
    isolated(function (): void {
        file_put_contents($this->directory . '/log/cacti.log', "2026-12-01 STATS: polled\n");
        boot([19], ['clog_exclude' => '/(unclosed/']);
        $first = (new LogViewRuntime())->view(false, [], false);
        expect($first['rows'])->toBe([])
            ->and($first['limited'])->toBeTrue();
        $reported = $GLOBALS['runtime_fixture']['set']['clog_exclude_invalid_reported'] ?? '';
        expect($reported)->toMatch('/\A[0-9a-f]{64}:\d+\z/');
        $before = substr_count((string) file_get_contents($this->directory . '/log/cacti.log'), 'is Invalid');
        expect($before)->toBe(1);
        (new LogViewRuntime())->view(false, [], false);
        expect(substr_count((string) file_get_contents($this->directory . '/log/cacti.log'), 'is Invalid'))->toBe(1);

        // A long pattern that compiles is not reported.
        $GLOBALS['config']['config_options_array']['clog_exclude'] = '/' . str_repeat('a', 60) . ';/';
        unset($GLOBALS['config']['config_options_array']['clog_exclude_invalid_reported']);
        $GLOBALS['runtime_fixture']['set'] = [];
        (new LogViewRuntime())->view(false, [], false);
        expect($GLOBALS['runtime_fixture']['set'])->toBe([]);
    });
});

test('help errors are debounced and mailed escaped', function (): void {
    isolated(function (): void {
        touch($this->directory . '/host.php');
        boot([]);
        expect((new HelpErrorRuntime())->report('host.php?x=<b>', 500, $this->directory))->toBe(['reported' => true])
            ->and((new HelpErrorRuntime())->report('host.php', 500, $this->directory))->toBe(['reported' => false])
            ->and($GLOBALS['runtime_fixture']['mail'])->toHaveCount(1)
            ->and($GLOBALS['runtime_fixture']['mail'][0][1])->toContain('host.php?x=&lt;b&gt;')
            ->and($GLOBALS['runtime_fixture']['claims'])->toBe(['page_error_user_42', 'page_error_host.php']);

        // A request value that names no installed script shares one debounce key.
        $_SESSION = ['sess_user_id' => 43];
        (new HelpErrorRuntime())->report('<script>.php', 404, $this->directory);
        expect(array_slice($GLOBALS['runtime_fixture']['claims'], 2))->toBe(['page_error_user_43', 'page_error_unknown']);
    });
});
