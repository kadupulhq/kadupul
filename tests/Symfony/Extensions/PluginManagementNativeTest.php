<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

/**
 * Runs the real plugin list and action workers, the real console handoff,
 * include/auth.php and lib/plugins.php against an isolated schema loaded from
 * cacti.sql. Only include/global.php is the shared fixture that supplies the
 * installation configuration. The fixture plugins record the order in which
 * lib/plugins.php calls their setup.php functions.
 */
final class PluginManagementNativeTest extends TestCase
{
    private const int ACTOR = 42;

    private static ?bool $childPcovLoaded = null;
    private static bool $coverageRejectionsVerified = false;
    private ?\PDO $database = null;
    private string $schema = '';
    private string $directory = '';
    private string $dsn = '';
    private string $credential = '';
    /** The handed-off session of the previous worker, for cases that span requests. */
    private ?string $session = null;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || $dsn === '') {
            $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the plugin management workers.');
        }
        $root = dirname(__DIR__, 3);
        $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'plugin_worker_' . bin2hex(random_bytes(8));
        $this->database->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->database->exec('USE `' . $this->schema . '`');
        $this->database->exec("SET SESSION sql_mode = ''");
        $source = file_get_contents($root . '/cacti.sql');
        self::assertIsString($source);
        preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $tables);
        self::assertGreaterThan(50, count($tables[1]));
        foreach ($tables[1] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match), $table);
            $this->database->exec($match[0]);
        }

        $this->directory = (string) realpath(sys_get_temp_dir()) . '/plugin-native-worker-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/sessions', '/log', '/plugins'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['legacy-plugin-list.php', 'legacy-plugin-action.php', 'legacy-console-handoff.php', 'worker-io.php'] as $worker) {
            self::assertTrue(copy($root . '/bin/' . $worker, $this->directory . '/bin/' . $worker));
        }
        self::assertTrue(copy($root . '/include/auth.php', $this->directory . '/include/auth.php'));
        self::assertTrue(copy($root . '/include/cacti_version', $this->directory . '/include/cacti_version'));
        self::assertTrue(copy($root . '/tests/Fixtures/browser-realm-denial-global.php', $this->directory . '/include/global.php'));
        foreach (['include/themes', 'lib', 'mibs', 'locales', 'src'] as $link) {
            self::assertTrue(symlink($root . '/' . $link, $this->directory . '/' . $link));
        }
        self::assertNotFalse(file_put_contents($this->directory . '/log/cacti.log', ''));
        $this->plugin('fixtureplug', '', true);
        // Depends on a plugin that is not installed, so the install is refused.
        $this->plugin('blockedplug', 'absentdep:1.0', true);
        // Has no install function, so api_plugin_install() fails after recording it.
        $this->plugin('noinstall', '', false);
        // Declares a newer core than this one.
        $this->plugin('newerplug', '', true, '99.0.0');
        // A second ordinary plugin, for load order.
        $this->plugin('secondplug', '', true);
        // Install functions that throw, or end the process.
        $this->plugin('throwplug', '', true, install: "throw new RuntimeException('fixture install failed');");
        $this->plugin('exitplug', '', true, install: 'exit;');

        $this->credential = hash('sha256', 'local-plugin-fixture-password-hash');
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (42, 'operator', 'local-plugin-fixture-password-hash', 'on', 0, '', 'on')");
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 101)');
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['auth_method' => '1', 'guest_user' => '0', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
            'num_rows_table' => '25', 'max_display_rows' => '100', 'log_destination' => '1', 'log_verbosity' => '2', 'i18n_language_support' => '0',
            'storage_location' => '0', 'path_rrdtool' => '', 'path_snmpget' => '', 'path_spine' => ''] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        $version = file_get_contents($root . '/include/cacti_version');
        self::assertIsString($version);
        $this->database->prepare('INSERT INTO version (cacti) VALUES (?)')->execute([trim($version)]);
        $this->dsn = preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $this->schema;
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->schema !== '') {
            $this->database->exec('DROP DATABASE `' . $this->schema . '`');
        }
        if ($this->directory !== '') {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->directory);
        }
    }

    public function testAdministratorInstallsEnablesDisablesAndUninstallsThroughLibPlugins(): void
    {
        $list = $this->list();
        self::assertSame(['blockedplug', 'exitplug', 'fixtureplug', 'newerplug', 'noinstall', 'secondplug', 'throwplug'], $this->directories($list));
        $newer = $this->row($list, 'newerplug');
        self::assertSame([-1, 'Requires: Kadupul >= 99.0.0'], [$newer['status'], $newer['compatibility']]);
        $blocked = $this->row($list, 'blockedplug');
        self::assertSame(0, $blocked['status']);
        self::assertStringContainsString('Absentdep', (string) $blocked['install_blocker']);
        self::assertNull($this->row($list, 'fixtureplug')['install_blocker']);
        self::assertSame([], $this->calls(), 'Listing loads INFO files only; no setup.php function runs.');

        $installed = $this->act('install', 'fixtureplug');
        self::assertSame(['status' => 'ok', 'actor' => self::ACTOR, 'outcome' => 'done', 'plugin_status' => 4, 'show_installed' => false, 'messages' => []], $installed);
        self::assertSame(['fixtureplug:version', 'fixtureplug:install', 'fixtureplug:check_config'], $this->calls());
        self::assertSame([['top_header_tabs', 'fixtureplug_tabs', 0]], $this->hooks('fixtureplug'));

        $enabled = $this->act('enable', 'fixtureplug');
        self::assertSame(['done', 1], [$enabled['outcome'], $enabled['plugin_status']]);
        self::assertSame('fixtureplug:check_config', $this->calls()[3]);
        self::assertSame([['top_header_tabs', 'fixtureplug_tabs', 1]], $this->hooks('fixtureplug'));

        $disabled = $this->act('disable', 'fixtureplug');
        self::assertSame(['done', 4], [$disabled['outcome'], $disabled['plugin_status']]);
        // api_plugin_disable_hooks() marks the plugin's hooks with status 4.
        self::assertSame([['top_header_tabs', 'fixtureplug_tabs', 4]], $this->hooks('fixtureplug'));

        $uninstalled = $this->act('uninstall', 'fixtureplug');
        self::assertSame(['done', null], [$uninstalled['outcome'], $uninstalled['plugin_status']]);
        self::assertSame('fixtureplug:uninstall', array_slice($this->calls(), -1)[0]);
        self::assertSame([], $this->hooks('fixtureplug'));
    }

    public function testRefusedAndFailedInstallsReportWithoutHookCalls(): void
    {
        $refused = $this->act('install', 'blockedplug');
        self::assertSame('refused', $refused['outcome']);
        self::assertNull($refused['plugin_status'], 'A refused install records nothing.');
        self::assertCount(1, $refused['messages']);
        self::assertSame(3, $refused['messages'][0]['level']);
        self::assertStringContainsString('Absentdep', $refused['messages'][0]['text']);
        self::assertSame([], $this->calls(), 'A refused install runs no setup.php function.');

        $incompatible = $this->act('install', 'newerplug');
        self::assertSame(['refused', null], [$incompatible['outcome'], $incompatible['plugin_status']]);
        self::assertStringContainsString('Requires: Kadupul >= 99.0.0', $incompatible['messages'][0]['text']);
        self::assertSame([], $this->calls(), 'An incompatible plugin\'s setup.php never runs.');
        self::assertSame(0, (int) $this->database?->query('SELECT COUNT(*) FROM plugin_config')->fetchColumn(), 'Refusals write nothing.');

        $failed = $this->act('install', 'noinstall');
        self::assertSame('failed', $failed['outcome'], 'api_plugin_install() returned false.');
        self::assertSame(0, $failed['plugin_status'], 'api_plugin_install() recorded the plugin before it found no install function.');
        self::assertCount(1, $failed['messages']);
        self::assertSame(3, $failed['messages'][0]['level']);
        self::assertStringContainsString("plugin_noinstall_install()", $failed['messages'][0]['text']);
        self::assertSame(['noinstall:version'], $this->calls());

        $unknown = $this->act('enable', 'fixtureplug');
        self::assertSame(['unknown', null, []], [$unknown['outcome'], $unknown['plugin_status'], $unknown['messages']]);
        self::assertSame(['noinstall:version'], $this->calls(), 'An action on an unrecorded plugin runs nothing.');
    }

    public function testRevokedRealmStopsBothWorkersBeforeAnyPluginCode(): void
    {
        $this->database->exec('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 101');
        foreach ([$this->worker('legacy-plugin-list.php', ['filters' => [], 'clear' => false]), $this->worker('legacy-plugin-action.php', ['action' => 'install', 'directory' => 'fixtureplug'])] as $child) {
            // The realm was revoked after the parent admitted the actor; the
            // worker answers with the typed denial the parent renders as 403.
            self::assertSame(0, $child->getExitCode(), $child->getErrorOutput());
            self::assertSame(['status' => 'ok', 'actor' => self::ACTOR, 'outcome' => 'denied'], json_decode($child->getOutput(), true, 8, JSON_THROW_ON_ERROR));
        }
        self::assertSame([], $this->calls());
        self::assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM plugin_config')->fetchColumn());
    }

    public function testAPermissionChangeIsAppliedInsteadOfEndingTheWorkers(): void
    {
        $this->worker('legacy-plugin-list.php', ['filters' => [], 'clear' => false]);
        // An administrator changes the account's permissions while it is signed in.
        $this->database->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = ' . self::ACTOR);
        $listed = $this->worker('legacy-plugin-list.php', ['filters' => [], 'clear' => false], reuseSession: true);
        self::assertSame(0, $listed->getExitCode(), $listed->getErrorOutput() . $listed->getOutput());
        self::assertContains('fixtureplug', array_column(json_decode($listed->getOutput(), true, 16, JSON_THROW_ON_ERROR)['rows'], 'directory'));
        $this->database->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = ' . self::ACTOR);
        $installed = $this->worker('legacy-plugin-action.php', ['action' => 'install', 'directory' => 'fixtureplug'], reuseSession: true);
        self::assertSame(0, $installed->getExitCode(), $installed->getErrorOutput() . $installed->getOutput());
        self::assertSame('done', json_decode($installed->getOutput(), true, 16, JSON_THROW_ON_ERROR)['outcome']);

        // A revocation in the same session is applied too, before any plugin code runs.
        $this->database->exec('DELETE FROM user_auth_realm WHERE user_id = ' . self::ACTOR . ' AND realm_id = 101');
        $this->database->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = ' . self::ACTOR);
        $calls = $this->calls();
        $revoked = $this->worker('legacy-plugin-action.php', ['action' => 'uninstall', 'directory' => 'fixtureplug'], reuseSession: true);
        self::assertSame(['status' => 'ok', 'actor' => self::ACTOR, 'outcome' => 'denied'], json_decode($revoked->getOutput(), true, 8, JSON_THROW_ON_ERROR));
        self::assertSame($calls, $this->calls());
    }

    public function testLoadOrderMovesThroughLibPlugins(): void
    {
        $this->act('install', 'fixtureplug');
        $this->act('install', 'secondplug');
        self::assertSame(['fixtureplug', 'secondplug'], $this->loadOrder());
        // The list shows recorded plugins in load order, then unrecorded directories.
        self::assertSame(['fixtureplug', 'secondplug'], array_slice(array_column($this->list()['rows'], 'directory'), 0, 2));

        self::assertSame('done', $this->act('moveup', 'secondplug')['outcome']);
        self::assertSame(['secondplug', 'fixtureplug'], $this->loadOrder());
        self::assertSame(['secondplug', 'fixtureplug'], array_slice(array_column($this->list()['rows'], 'directory'), 0, 2));
        self::assertSame('done', $this->act('movedown', 'secondplug')['outcome']);
        self::assertSame(['fixtureplug', 'secondplug'], $this->loadOrder());
        self::assertSame('unknown', $this->act('moveup', 'throwplug')['outcome'], 'An unrecorded plugin is not moved.');
        self::assertSame(['fixtureplug', 'secondplug'], $this->loadOrder());
    }

    public function testInstallThatThrowsOrExitsIsNeverReportedAsDone(): void
    {
        $thrown = $this->worker('legacy-plugin-action.php', ['action' => 'install', 'directory' => 'throwplug']);
        self::assertSame(1, $thrown->getExitCode());
        self::assertSame('{"status":"failed"}', $thrown->getOutput());
        self::assertSame(['throwplug:version', 'throwplug:install'], $this->calls());
        // api_plugin_install() recorded the plugin before its install function
        // threw, so the parent can only report the outcome as unknown.
        self::assertSame(['throwplug'], $this->loadOrder());

        $exited = $this->worker('legacy-plugin-action.php', ['action' => 'install', 'directory' => 'exitplug']);
        // exit inside plugin code ends the worker without a result envelope,
        // which the parent reports as an unknown outcome.
        self::assertSame('', $exited->getOutput(), 'An exit leaves no result envelope.');
        self::assertSame(['throwplug:version', 'throwplug:install', 'exitplug:version', 'exitplug:install'], $this->calls());
    }

    /** @return list<string> plugin_config directories in load order */
    private function loadOrder(): array
    {
        $rows = $this->database?->query('SELECT directory FROM plugin_config ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertIsArray($rows);

        return array_values(array_map(strval(...), $rows));
    }

    public function testWorkerRejectsADirectoryOutsideTheActionGrammar(): void
    {
        $child = $this->worker('legacy-plugin-action.php', ['action' => 'install', 'directory' => '../fixtureplug']);
        self::assertSame(1, $child->getExitCode());
        self::assertSame('{"status":"failed"}', $child->getOutput());
        self::assertSame([], $this->calls());
    }

    private function plugin(string $name, string $requires, bool $hasInstall, string $compat = '1.0', string $install = ''): void
    {
        $folder = $this->directory . '/plugins/' . $name;
        self::assertTrue(mkdir($folder, 0700));
        self::assertNotFalse(file_put_contents($folder . '/INFO', "[info]\nname = {$name}\nlongname = Fixture {$name}\nversion = 1.0\ncompat = {$compat}\nauthor = Fixture\nhomepage = https://example.invalid/\nrequires = \"{$requires}\"\ncapabilities = \"\"\n"));
        $log = var_export($this->directory . '/calls.log', true);
        $setup = "<?php\nfunction {$name}_record(\$call) { file_put_contents({$log}, '{$name}:' . \$call . \"\\n\", FILE_APPEND); }\n"
            . "function plugin_{$name}_version() { {$name}_record('version'); return parse_ini_file(__DIR__ . '/INFO', true)['info']; }\n"
            . "function plugin_{$name}_check_config() { {$name}_record('check_config'); return true; }\n"
            . "function plugin_{$name}_uninstall() { {$name}_record('uninstall'); }\n"
            . "function {$name}_tabs() {}\n";
        if ($hasInstall) {
            $setup .= "function plugin_{$name}_install() { {$name}_record('install'); {$install} api_plugin_register_hook('{$name}', 'top_header_tabs', '{$name}_tabs', 'setup.php'); }\n";
        }
        self::assertNotFalse(file_put_contents($folder . '/setup.php', $setup));
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $child = $this->worker('legacy-plugin-list.php', ['filters' => ['sort_column' => 'id'], 'clear' => false]);
        self::assertSame(0, $child->getExitCode(), $child->getErrorOutput() . $child->getOutput());
        $result = json_decode($child->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('ok', $result['status']);
        self::assertFalse($result['collector']);
        self::assertSame(25, $result['default_rows']);
        self::assertSame('id', $result['filters']['sort_column']);

        return $result;
    }

    /**
     * @param array<string, mixed> $list
     * @return list<string>
     */
    private function directories(array $list): array
    {
        $names = array_column($list['rows'], 'directory');
        sort($names);

        return $names;
    }

    /**
     * @param array<string, mixed> $list
     * @return array<string, mixed>
     */
    private function row(array $list, string $directory): array
    {
        foreach ($list['rows'] as $row) {
            if ($row['directory'] === $directory) {
                return $row;
            }
        }
        self::fail('Missing plugin row ' . $directory);
    }

    /** @return array<string, mixed> */
    private function act(string $action, string $directory): array
    {
        $child = $this->worker('legacy-plugin-action.php', ['action' => $action, 'directory' => $directory]);
        self::assertSame(0, $child->getExitCode(), $child->getErrorOutput() . $child->getOutput());
        $result = json_decode($child->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame(['ok', self::ACTOR], [$result['status'], $result['actor']]);

        return $result;
    }

    /** @return list<string> */
    private function calls(): array
    {
        $file = $this->directory . '/calls.log';

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private function hooks(string $plugin): array
    {
        $statement = $this->database?->prepare('SELECT hook, `function`, status FROM plugin_hooks WHERE name = ? ORDER BY id');
        self::assertNotNull($statement);
        $statement->execute([$plugin]);

        return array_map(static fn(array $row): array => [$row['hook'], $row['function'], (int) $row['status']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function importCoverage(string $worker, string $scenario): void
    {
        require_once dirname(__DIR__, 2) . '/Helpers/NativeChildCoverageEvidence.php';
        require_once __DIR__ . '/PluginManagementCoverageRegistration.php';
        $root = dirname(__DIR__, 3);
        $reports = glob($this->directory . '/coverage/*.coverage');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        $r = PluginManagementCoverageRegistration::class;
        $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, $r::PRODUCER, $scenario, $r::SOURCES, $r::MARKERS, [$worker]);
        if (!self::$coverageRejectionsVerified) {
            self::assertSame(count($r::SOURCES) + count($r::MARKERS) + 10, \NativeChildCoverageEvidence::verifyRejections(
                $reports[0],
                $root,
                $r::PRODUCER,
                $scenario,
                $r::SOURCES,
                $r::MARKERS,
                [$worker],
                'include/auth.php'
            ));
            self::$coverageRejectionsVerified = true;
        }
        CodeCoverage::instance()->codeCoverage()->merge($coverage);
        self::assertTrue(unlink($reports[0] . '.json'));
        self::assertTrue(unlink($reports[0]));
    }

    /** @param array<string, mixed> $entry */
    private function worker(string $script, array $entry, bool $reuseSession = false): Process
    {
        $environment = [
            'KADUPUL_BROWSER_DENIAL_SOURCE_ROOT' => dirname(__DIR__, 3),
            'KADUPUL_BROWSER_DENIAL_WORKER_DSN' => $this->dsn,
            'KADUPUL_BROWSER_DENIAL_SESSION_BACKEND' => 'files',
        ];
        if (!$reuseSession || $this->session === null) {
            $seed = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/browser-realm-denial-session.php'], null, $environment, json_encode([
                'root' => $this->directory, 'actor' => self::ACTOR, 'credential' => $this->credential, 'database' => false], JSON_THROW_ON_ERROR));
            $seed->mustRun();
            $this->session = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
        }
        $session = $this->session;
        $packet = ['actor' => self::ACTOR, 'credential' => $this->credential, 'session_id' => $session, 'session_path' => $this->directory . '/sessions',
            'page_path' => '/fixture/about.php', 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
            'cookies' => ['BrowserRealmDenialFixture' => $session], 'query' => []] + $entry;
        $options = ['-d', 'auto_prepend_file='];
        $scenario = hash('sha256', json_encode([$script, $packet], JSON_THROW_ON_ERROR));
        $measured = CodeCoverage::instance()->isActive();
        if ($measured) {
            if (!is_dir($this->directory . '/coverage')) {
                self::assertTrue(mkdir($this->directory . '/coverage', 0700));
            }
            $options = ['-d', 'extension=pcov.so', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/Fixtures/plugin-management-coverage.php'];
            if (self::$childPcovLoaded === null) {
                $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
                $probe->run();
                self::assertContains($probe->getExitCode(), [0, 1]);
                self::$childPcovLoaded = $probe->isSuccessful();
            }
            if (self::$childPcovLoaded) {
                array_splice($options, 0, 2);
            }
            $environment += ['KADUPUL_PLUGIN_COVERAGE_FIXTURE' => $this->directory, 'KADUPUL_PLUGIN_COVERAGE_SCENARIO' => $scenario];
        }
        $child = new Process([PHP_BINARY, ...$options, $this->directory . '/bin/' . $script], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 60);
        $child->run();
        if ($measured) {
            $this->importCoverage('bin/' . $script, $scenario);
        }

        return $child;
    }
}
