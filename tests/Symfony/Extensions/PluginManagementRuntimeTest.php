<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\PluginManagementRuntime;

use Kadupul\Extensions\Infrastructure\Legacy\PluginManagementRuntime;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The worker runtime's branches that the native worker test cannot reach on a
// single main poller: remote collectors, plugin directories without INFO or
// setup, integrated plugins, raised errors and malformed legacy results.
// lib/plugins.php and the database helpers are recording stand-ins under a
// temporary base path; each test runs alone because they are global functions.

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->base = sys_get_temp_dir() . '/plugin-runtime-' . bin2hex(random_bytes(8));
    mkdir($this->base . '/lib', 0700, true);
    mkdir($this->base . '/plugins', 0700);
    file_put_contents($this->base . '/lib/plugins.php', <<<'PHP'
            <?php
            function plugin_fixture_call(string $name, array $arguments): mixed
            {
                $GLOBALS['plugin_fixture']['calls'][] = [$name, ...$arguments];
                $result = $GLOBALS['plugin_fixture']['results'][$name] ?? null;

                return $result instanceof \Closure ? $result(...$arguments) : $result;
            }
            function plugin_clean_old_plugin_info() { return plugin_fixture_call(__FUNCTION__, []); }
            function validate_store_request_vars($filters, $prefix) { return plugin_fixture_call(__FUNCTION__, [$prefix]); }
            function api_plugin_remote_capabilities($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function plugin_load_info_file($file) { return plugin_fixture_call(__FUNCTION__, [basename(dirname($file))]); }
            function plugin_load_info_defaults($file, $info, $dir = '') { return plugin_fixture_call(__FUNCTION__, [basename(dirname($file))]); }
            function api_plugin_can_install($plugin, &$message = '') { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function plugin_is_compatible($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_install($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_uninstall($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_enable($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_disable($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_moveup($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            function api_plugin_movedown($plugin) { return plugin_fixture_call(__FUNCTION__, [$plugin]); }
            PHP);
    $GLOBALS['plugin_fixture'] = ['calls' => [], 'results' => [], 'realm' => true, 'request' => [],
        'rows' => [], 'local_rows' => [], 'recorded' => [], 'status' => null];
    $GLOBALS['config'] = ['base_path' => $this->base, 'poller_id' => 1];
    $GLOBALS['plugins_integrated'] = ['snmpagent'];
    $GLOBALS['local_db_cnn_id'] = 'local';
    $_SESSION = [];
    if (!function_exists('is_realm_allowed')) {
        eval(<<<'PHP'
                function is_realm_allowed($realm) { return $realm === 101 && $GLOBALS['plugin_fixture']['realm']; }
                function set_request_var($name, $value) { $GLOBALS['plugin_fixture']['request'][$name] = $value; }
                function get_request_var($name) { return $GLOBALS['plugin_fixture']['request'][$name] ?? ''; }
                function read_config_option($name) { return '40'; }
                function raise_message($id, $message, $level) { $_SESSION['sess_messages'][$id] = ['message' => $message, 'level' => $level]; }
                function db_fetch_assoc($sql, $log = true, $connection = false)
                {
                    return $connection === 'local' ? $GLOBALS['plugin_fixture']['local_rows'] : $GLOBALS['plugin_fixture']['rows'];
                }
                function db_fetch_assoc_prepared($sql, $parameters) { return array_map(static fn($directory) => ['directory' => $directory], array_intersect($GLOBALS['plugin_fixture']['recorded'], $parameters)); }
                function db_fetch_cell_prepared($sql, $parameters) { return $GLOBALS['plugin_fixture']['status']; }
                function db_execute_prepared($sql, $parameters, $log = true, $connection = false) { $GLOBALS['plugin_fixture']['calls'][] = ['db_execute_prepared', $parameters, $connection]; return true; }
                PHP);
    }
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    };
    $remove($this->base);
});

test('a collector list reads local status and marks directories without setup or info', function (): void {
    isolated(function (): void {
        $GLOBALS['config']['poller_id'] = 2;
        plugin('noinfo');
        plugin('badinfo', info: "garbage\n");
        plugin('spare', info: "name = spare\n");
        plugin('blankname', info: "name =\n");
        plugin('unreadable', info: "garbage\n");
        $GLOBALS['plugin_fixture']['rows'] = [
            ['id' => '1', 'directory' => 'gone', 'name' => 'Gone', 'status' => '1', 'author' => 'A', 'webpage' => '', 'version' => '1.0'],
            ['id' => '2', 'directory' => 'noinfo', 'name' => 'No Info', 'status' => '1', 'author' => 'A', 'webpage' => '', 'version' => '1.0'],
            ['id' => '3', 'directory' => 'badinfo', 'name' => 'Bad', 'status' => '4', 'author' => 'A', 'webpage' => '', 'version' => '1.0'],
            ['id' => '4', 'directory' => 'blankname', 'name' => 'Blank', 'status' => '1', 'author' => 'A', 'webpage' => '', 'version' => '1.0'],
        ];
        $GLOBALS['plugin_fixture']['local_rows'] = [['directory' => 'badinfo', 'status' => '1'], ['directory' => 'unrecorded', 'status' => '1']];
        $GLOBALS['plugin_fixture']['results'] = [
            'api_plugin_remote_capabilities' => 'online_view:1 remote_collect:1',
            'plugin_load_info_file' => static fn(string $plugin): array|false => match ($plugin) {
                'spare' => ['name' => 'spare', 'longname' => 'Spare', 'status' => 0, 'author' => 'B', 'homepage' => '', 'version' => '2.0', 'requires' => ''],
                'blankname' => ['name' => '', 'requires' => ''],
                default => false,
            },
            // lib/plugins.php names the defaults after the directory.
            'plugin_load_info_defaults' => static fn(string $plugin): array => ['name' => ucfirst($plugin), 'requires' => 'defaults'],
            'api_plugin_can_install' => true,
        ];

        $catalog = (new PluginManagementRuntime())->catalog(['rows' => '10'], true);

        expect($GLOBALS['plugin_fixture']['request'])->toBe(['clear' => '1', 'rows' => '10'])
            ->and($catalog['collector'])->toBeTrue()
            ->and($catalog['default_rows'])->toBe(40);
        $rows = array_column($catalog['rows'], null, 'directory');
        expect([$rows['gone']['status'], $rows['gone']['infoname'], $rows['gone']['has_setup']])->toBe([-5, 'Gone', false], 'A recorded directory that is gone is missing.')
            ->and([$rows['noinfo']['status'], $rows['noinfo']['infoname'], $rows['noinfo']['has_setup'], $rows['noinfo']['has_info']])->toBe([1, 'Noinfo', true, false], 'A directory without INFO reads as the defaults.')
            ->and([$rows['blankname']['status'], $rows['blankname']['infoname'], $rows['blankname']['has_setup'], $rows['blankname']['has_info']])->toBe([-5, 'Blankname', true, true], 'An INFO without a name reads as missing.')
            ->and([$rows['noinfo']['infoname'], $rows['noinfo']['requires']])->toBe(['Noinfo', 'defaults'], 'Only a directory without INFO reads as the defaults.')
            ->and([$rows['badinfo']['status'], $rows['badinfo']['remote_status'], $rows['badinfo']['capabilities'], $rows['badinfo']['infoname'], $rows['badinfo']['requires']])->toBe([-5, 1, 'online_view:1 remote_collect:1', 'Badinfo', ''], 'An INFO file that does not parse reads as missing.')
            ->and([$rows['spare']['id'], $rows['spare']['status'], $rows['spare']['install_blocker']])->toBe([5, 0, null]);
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('unrecorded', $rows, 'A collector-only record is not listed.');
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('unreadable', $rows, 'An unrecorded directory whose INFO does not parse is not listed.');
        expect($GLOBALS['plugin_fixture']['calls'])->toContain(['plugin_load_info_defaults', 'noinfo'])
            ->not->toContain(['plugin_load_info_defaults', 'badinfo']);
    });
});

test('an empty plugin table lists only directories found', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['rows'] = false;

        $catalog = (new PluginManagementRuntime())->catalog([], false);

        expect($catalog['rows'])->toBe([])
            ->and($catalog['collector'])->toBeFalse();
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('clear', $GLOBALS['plugin_fixture']['request']);
    });
});

test('a malformed plugin table result is unexpected', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['rows'] = 'not rows';

        $this->expectException(\RuntimeException::class);
        (new PluginManagementRuntime())->catalog([], false);
    });
});

test('collector status is written only to the collectors own table', function (): void {
    isolated(function (): void {
        $GLOBALS['config']['poller_id'] = 2;
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];
        $GLOBALS['plugin_fixture']['status'] = '1';

        $enabled = (new PluginManagementRuntime())->apply('remote_enable', 'thold');
        $disabled = (new PluginManagementRuntime())->apply('remote_disable', 'thold');

        expect([$enabled['outcome'], $disabled['outcome']])->toBe(['done', 'done'])
            ->and($GLOBALS['plugin_fixture']['calls'])->toBe([['db_execute_prepared', [1, 'thold'], 'local'], ['db_execute_prepared', [4, 'thold'], 'local']]);
    });
});

test('collector status on the main poller writes nothing', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $result = (new PluginManagementRuntime())->apply('remote_enable', 'thold');

        expect($result['outcome'])->toBe('not_collector')
            ->and($GLOBALS['plugin_fixture']['calls'])->toBe([]);
    });
});

test('an integrated plugin is not reordered', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['recorded'] = ['snmpagent'];

        expect((new PluginManagementRuntime())->apply('moveup', 'snmpagent')['outcome'])->toBe('integrated')
            ->and($GLOBALS['plugin_fixture']['calls'])->toBe([]);
    });
});

test('an error raised by an otherwise completed action is a failure', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];
        $GLOBALS['plugin_fixture']['status'] = 4;
        $_SESSION['sess_messages'] = ['earlier' => ['message' => 'Kept', 'level' => 1]];
        $GLOBALS['plugin_fixture']['results']['api_plugin_enable'] = static function (): void {
            raise_message('thold', 'Enable <b>failed</b>', 3);
        };

        $result = (new PluginManagementRuntime())->apply('enable', 'thold');

        expect([$result['outcome'], $result['plugin_status'], $result['messages']])->toBe(['failed', 4, [['level' => 3, 'text' => 'Enable failed']]])
            ->and($_SESSION['sess_messages'])->toBe(['earlier' => ['message' => 'Kept', 'level' => 1]], 'Earlier messages stay for the next legacy page.');
    });
});

test('an action outside the plugins page modes is rejected', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $this->expectException(\InvalidArgumentException::class);
        (new PluginManagementRuntime())->apply('installold', 'thold');
    });
});

test('a revoked realm loads no plugin code', function (): void {
    isolated(function (): void {
        $GLOBALS['plugin_fixture']['realm'] = false;
        expect(fn() => (new PluginManagementRuntime())->apply('enable', 'thold'))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('Plugin management was revoked.');
        }, message: 'Ran without realm 101.');
        expect(function_exists('api_plugin_enable'))->toBeFalse();
    });
});

test('an action without a session is unexpected', function (): void {
    isolated(function (): void {
        unset($_SESSION);
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $this->expectException(\RuntimeException::class);
        (new PluginManagementRuntime())->apply('enable', 'thold');
    });
});

function plugin(string $directory, ?string $info = null): void
{
    mkdir(test()->base . '/plugins/' . $directory, 0700);
    file_put_contents(test()->base . '/plugins/' . $directory . '/setup.php', '<?php');
    if ($info !== null) {
        file_put_contents(test()->base . '/plugins/' . $directory . '/INFO', $info);
    }
}
