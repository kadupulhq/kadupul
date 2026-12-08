<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Infrastructure\Legacy\PluginManagementRuntime;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The worker runtime's branches that the native worker test cannot reach on a
 * single main poller: remote collectors, plugin directories without INFO or
 * setup, integrated plugins, raised errors and malformed legacy results.
 * lib/plugins.php and the database helpers are recording stand-ins under a
 * temporary base path; each test runs alone because they are global functions.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PluginManagementRuntimeTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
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
    }

    protected function tearDown(): void
    {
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
    }

    public function testACollectorListReadsLocalStatusAndMarksDirectoriesWithoutSetupOrInfo(): void
    {
        $GLOBALS['config']['poller_id'] = 2;
        $this->plugin('noinfo');
        $this->plugin('badinfo', info: "garbage\n");
        $this->plugin('spare', info: "name = spare\n");
        $this->plugin('blankname', info: "name =\n");
        $this->plugin('unreadable', info: "garbage\n");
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

        self::assertSame(['clear' => '1', 'rows' => '10'], $GLOBALS['plugin_fixture']['request']);
        self::assertTrue($catalog['collector']);
        self::assertSame(40, $catalog['default_rows']);
        $rows = array_column($catalog['rows'], null, 'directory');
        self::assertSame([-5, 'Gone', false], [$rows['gone']['status'], $rows['gone']['infoname'], $rows['gone']['has_setup']], 'A recorded directory that is gone is missing.');
        self::assertSame([1, 'Noinfo', true, false], [$rows['noinfo']['status'], $rows['noinfo']['infoname'], $rows['noinfo']['has_setup'], $rows['noinfo']['has_info']], 'A directory without INFO reads as the defaults.');
        self::assertSame([-5, 'Blankname', true, true], [$rows['blankname']['status'], $rows['blankname']['infoname'], $rows['blankname']['has_setup'], $rows['blankname']['has_info']], 'An INFO without a name reads as missing.');
        self::assertSame(['Noinfo', 'defaults'], [$rows['noinfo']['infoname'], $rows['noinfo']['requires']], 'Only a directory without INFO reads as the defaults.');
        self::assertSame([-5, 1, 'online_view:1 remote_collect:1', 'Badinfo', ''], [$rows['badinfo']['status'], $rows['badinfo']['remote_status'], $rows['badinfo']['capabilities'], $rows['badinfo']['infoname'], $rows['badinfo']['requires']], 'An INFO file that does not parse reads as missing.');
        self::assertSame([5, 0, null], [$rows['spare']['id'], $rows['spare']['status'], $rows['spare']['install_blocker']]);
        self::assertArrayNotHasKey('unrecorded', $rows, 'A collector-only record is not listed.');
        self::assertArrayNotHasKey('unreadable', $rows, 'An unrecorded directory whose INFO does not parse is not listed.');
        self::assertContains(['plugin_load_info_defaults', 'noinfo'], $GLOBALS['plugin_fixture']['calls']);
        self::assertNotContains(['plugin_load_info_defaults', 'badinfo'], $GLOBALS['plugin_fixture']['calls']);
    }

    public function testAnEmptyPluginTableListsOnlyDirectoriesFound(): void
    {
        $GLOBALS['plugin_fixture']['rows'] = false;

        $catalog = (new PluginManagementRuntime())->catalog([], false);

        self::assertSame([], $catalog['rows']);
        self::assertFalse($catalog['collector']);
        self::assertArrayNotHasKey('clear', $GLOBALS['plugin_fixture']['request']);
    }

    public function testAMalformedPluginTableResultIsUnexpected(): void
    {
        $GLOBALS['plugin_fixture']['rows'] = 'not rows';

        $this->expectException(\RuntimeException::class);
        (new PluginManagementRuntime())->catalog([], false);
    }

    public function testCollectorStatusIsWrittenOnlyToTheCollectorsOwnTable(): void
    {
        $GLOBALS['config']['poller_id'] = 2;
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];
        $GLOBALS['plugin_fixture']['status'] = '1';

        $enabled = (new PluginManagementRuntime())->apply('remote_enable', 'thold');
        $disabled = (new PluginManagementRuntime())->apply('remote_disable', 'thold');

        self::assertSame(['done', 'done'], [$enabled['outcome'], $disabled['outcome']]);
        self::assertSame([['db_execute_prepared', [1, 'thold'], 'local'], ['db_execute_prepared', [4, 'thold'], 'local']], $GLOBALS['plugin_fixture']['calls']);
    }

    public function testCollectorStatusOnTheMainPollerWritesNothing(): void
    {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $result = (new PluginManagementRuntime())->apply('remote_enable', 'thold');

        self::assertSame('not_collector', $result['outcome']);
        self::assertSame([], $GLOBALS['plugin_fixture']['calls']);
    }

    public function testAnIntegratedPluginIsNotReordered(): void
    {
        $GLOBALS['plugin_fixture']['recorded'] = ['snmpagent'];

        self::assertSame('integrated', (new PluginManagementRuntime())->apply('moveup', 'snmpagent')['outcome']);
        self::assertSame([], $GLOBALS['plugin_fixture']['calls']);
    }

    public function testAnErrorRaisedByAnOtherwiseCompletedActionIsAFailure(): void
    {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];
        $GLOBALS['plugin_fixture']['status'] = 4;
        $_SESSION['sess_messages'] = ['earlier' => ['message' => 'Kept', 'level' => 1]];
        $GLOBALS['plugin_fixture']['results']['api_plugin_enable'] = static function (): void {
            raise_message('thold', 'Enable <b>failed</b>', 3);
        };

        $result = (new PluginManagementRuntime())->apply('enable', 'thold');

        self::assertSame(['failed', 4, [['level' => 3, 'text' => 'Enable failed']]], [$result['outcome'], $result['plugin_status'], $result['messages']]);
        self::assertSame(['earlier' => ['message' => 'Kept', 'level' => 1]], $_SESSION['sess_messages'], 'Earlier messages stay for the next legacy page.');
    }

    public function testAnActionOutsideThePluginsPageModesIsRejected(): void
    {
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $this->expectException(\InvalidArgumentException::class);
        (new PluginManagementRuntime())->apply('installold', 'thold');
    }

    public function testARevokedRealmLoadsNoPluginCode(): void
    {
        $GLOBALS['plugin_fixture']['realm'] = false;
        try {
            (new PluginManagementRuntime())->apply('enable', 'thold');
            self::fail('Ran without realm 101.');
        } catch (\RuntimeException $error) {
            self::assertSame('Plugin management was revoked.', $error->getMessage());
        }
        self::assertFalse(function_exists('api_plugin_enable'));
    }

    public function testAnActionWithoutASessionIsUnexpected(): void
    {
        unset($_SESSION);
        $GLOBALS['plugin_fixture']['recorded'] = ['thold'];

        $this->expectException(\RuntimeException::class);
        (new PluginManagementRuntime())->apply('enable', 'thold');
    }

    private function plugin(string $directory, ?string $info = null): void
    {
        mkdir($this->base . '/plugins/' . $directory, 0700);
        file_put_contents($this->base . '/plugins/' . $directory . '/setup.php', '<?php');
        if ($info !== null) {
            file_put_contents($this->base . '/plugins/' . $directory . '/INFO', $info);
        }
    }
}
