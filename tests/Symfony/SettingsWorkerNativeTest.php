<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

/**
 * Runs the real settings worker, the real console handoff, include/auth.php,
 * include/global_settings.php and lib/settings_worker.php against isolated
 * schemas loaded from cacti.sql. Only include/global.php is a fixture that
 * supplies the installation configuration. A fixture plugin adds a tab through
 * config_settings and records its global_settings_update calls, and two more
 * schemas stand in for a remote Data Collector's database.
 */
final class SettingsWorkerNativeTest extends TestCase
{
    private const int ACTOR = 42;
    private const int TEMPLATE = 50;

    private static ?bool $childPcovLoaded = null;
    private static bool $coverageRejectionsVerified = false;
    private ?\PDO $database = null;
    /** @var list<string> */
    private array $schemas = [];
    private string $schema = '';
    private string $directory = '';
    private string $dsn = '';
    private string $credential = '';
    private ?string $localDsn = null;
    /** The handed-off session of the previous worker, for cases that span requests. */
    private ?string $session = null;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || $dsn === '') {
            $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the settings worker.');
        }
        $root = dirname(__DIR__, 2);
        $this->database = new \PDO($dsn, self::user(), self::password(), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->database->exec("SET SESSION sql_mode = ''");
        // poller.dbdefault holds 20 characters, so the collector schemas keep short names.
        $prefix = 'sw_' . bin2hex(random_bytes(4));
        $this->schema = $prefix . '_main';
        $this->createSchema($this->schema, null);
        $this->createSchema($prefix . '_remote', ['settings']);
        $this->createSchema($prefix . '_local', ['settings']);
        // A collector database without a settings table makes replication fail inside the worker.
        $this->createSchema($prefix . '_broken', []);
        $this->database->exec('USE `' . $this->schema . '`');

        $this->directory = (string) realpath(sys_get_temp_dir()) . '/settings-native-worker-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/sessions', '/log', '/plugins', '/plugins/settingsplug'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['legacy-settings.php', 'legacy-console-handoff.php', 'worker-io.php'] as $worker) {
            self::assertTrue(copy($root . '/bin/' . $worker, $this->directory . '/bin/' . $worker));
        }
        self::assertTrue(copy($root . '/include/auth.php', $this->directory . '/include/auth.php'));
        self::assertTrue(copy($root . '/include/cacti_version', $this->directory . '/include/cacti_version'));
        self::assertTrue(copy($root . '/tests/Fixtures/browser-realm-denial-global.php', $this->directory . '/include/browser-realm-denial-global.php'));
        self::assertTrue(copy($root . '/tests/Fixtures/settings-worker-native-global.php', $this->directory . '/include/global.php'));
        foreach (['include/themes', 'lib', 'mibs', 'locales', 'src'] as $link) {
            self::assertTrue(symlink($root . '/' . $link, $this->directory . '/' . $link));
        }
        self::assertNotFalse(file_put_contents($this->directory . '/log/cacti.log', ''));
        $this->plugin();

        $this->credential = hash('sha256', 'local-settings-fixture-password-hash');
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (42, 'operator', 'local-settings-fixture-password-hash', 'on', 0, '', 'on')");
        // The template account supplies new users' settings.
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm) VALUES (50, 'template', '', 'on', 0)");
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 15)');
        $this->database->exec("INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (42, 'browser', NOW(), 'cached-login')");
        $this->database->exec("INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('settingsplug', 'Settings fixture', 1, 'Fixture', 'https://example.invalid/', '1.0')");
        $this->database->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES
            ('settingsplug', 'config_settings', 'setup.php', 'settingsplug_config_settings', 1),
            ('settingsplug', 'global_settings_update', 'setup.php', 'settingsplug_settings_update', 1)");
        $this->database->exec("INSERT INTO colors (id, name, hex, read_only) VALUES (1, 'Red', 'FF0000', ''), (2, 'Blue', '0000FF', '')");
        $this->database->exec("INSERT INTO graph_tree (id, name) VALUES (1, 'Fixture tree')");
        $this->database->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id) VALUES
            (7, 0, 1, 1, 0, 'Core <b>branch</b>', 0), (8, 0, 2, 1, 0, 'Edge', 0), (9, 0, 3, 1, 0, 'A device', 3)");
        // The Spikes tab offers graph templates with COUNTER or DERIVE data sources.
        $this->database->exec("INSERT INTO graph_templates (id, hash, name) VALUES (11, 'fixture-counter', 'Interface Traffic'), (12, 'fixture-gauge', 'Load Average')");
        $this->database->exec("INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name, data_source_type_id) VALUES (21, 'fixture-counter', 1, 'traffic_in', 2), (22, 'fixture-gauge', 2, 'load_1min', 1)");
        $this->database->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, local_graph_id, task_item_id) VALUES (31, 'fixture-counter', 11, 0, 21), (32, 'fixture-gauge', 12, 0, 22)");

        $this->dsn = self::schemaDsn($dsn, $this->schema);
        [$host, $port] = self::endpoint($dsn);
        // 127.1 reaches the same server under a name poller_connect_to_remote()
        // does not treat as this collector, so Collector 2 replicates for real.
        $remoteHost = in_array($host, ['127.0.0.1', 'localhost'], true) ? '127.1' : $host;
        $collectors = $this->database->prepare("INSERT INTO poller (id, name, hostname, dbhost, dbuser, dbpass, dbdefault, dbport, dbretries, disabled, last_status)
            VALUES (?, ?, 'collector.invalid', ?, ?, ?, ?, ?, 1, '', ?)");
        foreach ([
            [1, 'Main', 'localhost', $this->schema, 'NOW()'],
            [2, 'Replicated', $remoteHost, $prefix . '_remote', 'NOW()'],
            // Last heard from long ago, so the save skips it.
            [3, 'Silent', $remoteHost, $prefix . '_remote', '2000-01-01 00:00:00'],
            // Loopback names are this collector, so there is no connection.
            [4, 'Unreachable', '127.0.0.1', $prefix . '_remote', 'NOW()'],
            [5, 'Broken', $remoteHost, $prefix . '_broken', 'NOW()'],
        ] as [$id, $name, $dbhost, $dbdefault, $status]) {
            self::assertTrue($collectors->execute([$id, $name, $dbhost, self::user(), self::password(), $dbdefault, $port,
                $status === 'NOW()' ? $this->database->query('SELECT NOW()')->fetchColumn() : $status]));
        }
        $this->localDsn = self::schemaDsn($dsn, $prefix . '_local');

        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['auth_method' => '1', 'guest_user' => '0', 'admin_user' => '1', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
            'num_rows_table' => '25', 'max_display_rows' => '100', 'log_destination' => '1', 'log_verbosity' => '2', 'i18n_language_support' => '0',
            'storage_location' => '0', 'path_rrdtool' => '', 'path_snmpget' => '', 'path_spine' => '', 'poller_interval' => '300',
            'boost_redirect' => 'on', 'settingsplug_api_secret' => 'stored-plugin-secret', 'settings_how' => '2', 'settings_smtp_host' => '127.0.0.1',
            'settings_smtp_port' => '1', 'settings_smtp_username' => 'mailer', 'settings_smtp_password' => 'stored-smtp-secret', 'settings_ping_mail' => '0',
            'settings_smtp_timeout' => '1'] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        $version = file_get_contents($root . '/include/cacti_version');
        self::assertIsString($version);
        $this->database->prepare('INSERT INTO version (cacti) VALUES (?)')->execute([trim($version)]);
    }

    protected function tearDown(): void
    {
        foreach ($this->schemas as $schema) {
            $this->database?->exec('DROP DATABASE `' . $schema . '`');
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

    public function testThePageReadsEveryDeclaredChoiceSourceAndNoStoredSecret(): void
    {
        $plugin = $this->answer(['operation' => 'page', 'tab' => 'settingsplug']);
        self::assertSame('settingsplug', $plugin['page']['tab']);
        self::assertSame('Settings Fixture', $plugin['page']['tabs']['settingsplug']);
        $fields = array_column($plugin['page']['fields'], null, 'name');
        self::assertSame([['value' => '0', 'label' => 'None'], ['value' => '2', 'label' => '0000FF'], ['value' => '1', 'label' => 'FF0000']], $fields['settingsplug_color']['options']);
        // Only branches: a device row is not a place to put a graph.
        self::assertSame([['value' => '0', 'label' => '[root]'], ['value' => '7', 'label' => 'Core branch'], ['value' => '8', 'label' => 'Edge']], $fields['settingsplug_branch']['options']);
        self::assertSame([true, null, ''], [$fields['settingsplug_api_secret']['secret'], $fields['settingsplug_api_secret']['value'], $fields['settingsplug_api_secret']['stored']]);
        self::assertStringNotContainsString('stored-plugin-secret', json_encode($plugin, JSON_THROW_ON_ERROR));

        $spikes = $this->answer(['operation' => 'page', 'tab' => 'spikes']);
        $templates = array_column($spikes['page']['fields'], null, 'name')['spikekill_templates'];
        self::assertSame([['value' => '11', 'label' => 'Interface Traffic']], $templates['options']);

        // Four enabled collectors need Boost, so a stored "on" cannot be cleared.
        $boost = array_column($this->answer(['operation' => 'page', 'tab' => 'boost'])['page']['fields'], null, 'name');
        self::assertSame([true, 'on'], [$boost['boost_redirect']['locked'], $boost['boost_redirect']['value']]);

        // Without a tab the worker opens the first one.
        self::assertSame('general', $this->answer(['operation' => 'page', 'tab' => null])['page']['tab']);
        self::assertSame([], $this->calls());
    }

    public function testASaveCommitsRunsTheHooksAndReportsEachCollector(): void
    {
        $answer = $this->answer(['operation' => 'save', 'tab' => 'settingsplug', 'fields' => [
            'settingsplug_color' => '2', 'settingsplug_branch' => '8', 'settingsplug_api_secret' => '', 'settingsplug_api_secret_clear' => 'on',
        ]]);

        self::assertSame(['saved', false], [$answer['result']['status'], $answer['result']['followup']]);
        self::assertSame([
            ['level' => 'warning', 'text' => 'Settings save to Data Collector 3 skipped due to heartbeat.'],
            ['level' => 'error', 'text' => 'Settings save to Data Collector 4 Failed.'],
            ['level' => 'error', 'text' => 'Settings save to Data Collector 5 Failed.'],
            ['level' => 'info', 'text' => 'Save Successful. Settings replicated to Remote Data Collectors.'],
        ], $answer['result']['messages']);
        $saved = ['settingsplug_api_secret' => '', 'settingsplug_branch' => '8', 'settingsplug_color' => '2'];
        self::assertSame($saved, $this->settings($this->schema, 'settingsplug_%'));
        self::assertSame($saved, $this->settings($this->schemas[1], 'settingsplug_%'));
        // The hook ran once, saw the saved row, and read the tab as settings.php's request.
        self::assertSame(['global_settings_update:settingsplug:2'], $this->calls());
        // The stored tab comes back with the result, since a POST may not start a read worker.
        self::assertSame('2', array_column($answer['page']['fields'], null, 'name')['settingsplug_color']['value']);
    }

    public function testTheAuthenticationTabRetiresTheTemplateAndCachedLogins(): void
    {
        $answer = $this->answer(['operation' => 'save', 'tab' => 'authentication', 'fields' => ['auth_method' => '2', 'user_template' => (string) self::TEMPLATE]]);

        self::assertSame('saved', $answer['result']['status']);
        self::assertSame(['auth_method' => '2'], $this->settings($this->schema, 'auth_method'));
        self::assertSame('', $this->database?->query('SELECT enabled FROM user_auth WHERE id = 50')->fetchColumn());
        self::assertSame('on', $this->database?->query('SELECT enabled FROM user_auth WHERE id = 42')->fetchColumn());
        self::assertSame(0, (int) $this->database?->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn());
    }

    public function testAFailedWriteRollsBackTheWholeTabAndRunsNoHook(): void
    {
        $this->database?->exec("CREATE TRIGGER settings_fixture_refuse BEFORE UPDATE ON user_auth FOR EACH ROW
            BEGIN IF NEW.id = 50 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refusal'; END IF; END");
        $child = $this->worker(['operation' => 'save', 'tab' => 'authentication', 'fields' => ['auth_method' => '2', 'user_template' => (string) self::TEMPLATE]]);

        self::assertSame(1, $child->getExitCode());
        self::assertSame('{"status":"failed"}', $child->getOutput());
        // The settings rows went in first; the refused template update undid them.
        self::assertSame(['auth_method' => '1'], $this->settings($this->schema, 'auth_method'));
        self::assertSame('on', $this->database?->query('SELECT enabled FROM user_auth WHERE id = 50')->fetchColumn());
        self::assertSame(1, (int) $this->database?->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn());
        self::assertSame([], $this->calls());
    }

    public function testARemoteCollectorKeepsItsPathsInItsOwnDatabase(): void
    {
        $this->database?->exec("INSERT INTO `{$this->schemas[2]}`.settings (name, value) VALUES ('path_cactilog', '{$this->directory}/log/local.log')");
        $page = array_column($this->answer(['operation' => 'page', 'tab' => 'path'], $this->localDsn)['page']['fields'], null, 'name');
        self::assertSame($this->directory . '/log/local.log', $page['path_cactilog']['value']);
        self::assertSame('other', $page['path_rrdtool']['method'], 'RRDtool is not required on a remote collector.');

        $logs = ['path_cactilog' => $this->directory . '/log/remote.log', 'path_stderrlog' => $this->directory . '/log/remote_stderr.log'];
        // The worker probes paths on this collector's own file system.
        $refused = $this->answer(['operation' => 'save', 'tab' => 'path', 'fields' => $logs + ['rrd_archive' => $this->directory . '/absent',
            'path_php_binary' => $this->directory . '/absent/php']], $this->localDsn);
        self::assertSame(['invalid', ['path_php_binary', 'rrd_archive']], [$refused['result']['status'], $refused['result']['invalid']]);
        self::assertSame(['path_cactilog' => $this->directory . '/log/local.log'], $this->settings($this->schemas[2], 'path\_%log'));

        $answer = $this->answer(['operation' => 'save', 'tab' => 'path', 'fields' => $logs + ['rrd_archive' => $this->directory . '/log',
            'path_php_binary' => PHP_BINARY]], $this->localDsn);
        self::assertSame('saved', $answer['result']['status'], json_encode($answer['result'], JSON_THROW_ON_ERROR));
        self::assertSame([
            ['level' => 'info', 'text' => 'Path variables on this page were only saved locally.'],
            ['level' => 'info', 'text' => 'Save Successful.'],
        ], $answer['result']['messages']);
        self::assertSame($logs, $this->settings($this->schemas[2], 'path\_%log'));
        self::assertSame(['path_php_binary' => PHP_BINARY], $this->settings($this->schemas[2], 'path_php_binary'));
        // rrd_archive is not a path setting by name, so it is shared with the main database.
        self::assertSame(['rrd_archive' => $this->directory . '/log'], $this->settings($this->schema, 'rrd_archive'));
        self::assertSame(['path_cactilog' => $this->directory . '/log/cacti.log'], $this->settings($this->schema, 'path_cactilog'));
        self::assertSame([], $this->settings($this->schemas[1], 'path_%'), 'A collector does not replicate.');
    }

    public function testTheTestEmailReportsAsTextWithoutTheSmtpPassword(): void
    {
        $answer = $this->answer(['operation' => 'test_mail', 'tab' => null]);

        self::assertSame('Checking Configuration...', $answer['lines'][0]);
        self::assertContains('Method: SMTP', $answer['lines']);
        self::assertContains('Message Not Sent due to ping failure.', $answer['lines']);
        self::assertSame('mail', $answer['page']['tab']);
        self::assertStringNotContainsString('stored-smtp-secret', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function testAPermissionChangeIsAppliedInsteadOfEndingTheWorker(): void
    {
        self::assertSame('mail', $this->answer(['operation' => 'page', 'tab' => 'mail'])['page']['tab']);
        // An administrator changes the account's permissions while it is signed in.
        $this->database?->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = 42');
        self::assertSame('mail', $this->answer(['operation' => 'page', 'tab' => 'mail'], reuseSession: true)['page']['tab']);
        $saved = $this->answer(['operation' => 'save', 'tab' => 'settingsplug', 'fields' => ['settingsplug_color' => '1']], reuseSession: true);
        self::assertSame('saved', $saved['result']['status']);
        self::assertSame(['settingsplug_color' => '1'], $this->settings($this->schema, 'settingsplug_color'));

        // A revocation in the same session is applied too, before any write.
        $this->database?->exec('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 15');
        $this->database?->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = 42');
        $revoked = $this->worker(['operation' => 'save', 'tab' => 'settingsplug', 'fields' => ['settingsplug_color' => '2']], body: false, reuseSession: true);
        self::assertSame([1, '{"status":"failed"}'], [$revoked->getExitCode(), $revoked->getOutput()]);
        self::assertSame(['settingsplug_color' => '1'], $this->settings($this->schema, 'settingsplug_color'));
    }

    public function testRefusedCommandsWriteNothing(): void
    {
        self::assertSame(
            ['status' => 'not_found', 'messages' => [], 'invalid' => [], 'followup' => false],
            $this->answer(['operation' => 'save', 'tab' => 'removed', 'fields' => ['site_name' => 'x']])['result']
        );
        // A nested value is outside what a browser form can send.
        $nested = $this->worker(['operation' => 'save', 'tab' => 'general', 'fields' => ['site_name' => ['a' => 'b']]]);
        self::assertSame([1, '{"status":"failed"}'], [$nested->getExitCode(), $nested->getOutput()]);

        $this->database?->exec('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 15');
        $revoked = $this->worker(['operation' => 'save', 'tab' => 'settingsplug', 'fields' => ['settingsplug_color' => '2']], body: false);
        self::assertSame([1, '{"status":"failed"}'], [$revoked->getExitCode(), $revoked->getOutput()]);
        // include/auth.php refuses the session before the worker body loads.
        self::assertSame('bootstrap', json_decode($revoked->getErrorOutput(), true, 4, JSON_THROW_ON_ERROR)['phase']);
        self::assertSame([], $this->settings($this->schema, 'settingsplug_color'));
        self::assertSame([], $this->calls());
    }

    public function testTheExclusionExpressionIsSavedOnlyWhenItCanBeAppliedAsWritten(): void
    {
        // include/global_settings.php flags the setting; lib/html_utility.php decides what is usable.
        $refused = $this->answer(['operation' => 'save', 'tab' => 'visual', 'fields' => ['clog_exclude' => 'Admin|Login']]);
        self::assertSame(['invalid', ['clog_exclude']], [$refused['result']['status'], $refused['result']['invalid']]);
        self::assertContains(['level' => 'error', 'text' => 'Save Failed due to field input errors (Check red fields).'], $refused['result']['messages']);
        self::assertSame([], $this->settings($this->schema, 'clog_exclude'));
        self::assertSame([], $this->calls());

        $saved = $this->answer(['operation' => 'save', 'tab' => 'visual', 'fields' => ['clog_exclude' => '/(Admin|Login)/']]);
        self::assertSame('saved', $saved['result']['status'], json_encode($saved['result'], JSON_THROW_ON_ERROR));
        self::assertSame(['clog_exclude' => '/(Admin|Login)/'], $this->settings($this->schema, 'clog_exclude'));
    }

    /** @param list<string>|null $tables null for every cacti.sql table */
    private function createSchema(string $schema, ?array $tables): void
    {
        self::assertNotNull($this->database);
        $this->database->exec('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4');
        $this->schemas[] = $schema;
        $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertIsString($source);
        preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $found);
        self::assertGreaterThan(50, count($found[1]));
        foreach ($tables ?? $found[1] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match), $table);
            $this->database->exec('USE `' . $schema . '`');
            $this->database->exec($match[0]);
        }
    }

    private function plugin(): void
    {
        $log = var_export($this->directory . '/calls.log', true);
        self::assertNotFalse(file_put_contents($this->directory . '/plugins/settingsplug/INFO', "[info]\nname = settingsplug\nlongname = Settings fixture\nversion = 1.0\ncompat = 1.0\nauthor = Fixture\nhomepage = https://example.invalid/\n"));
        self::assertNotFalse(file_put_contents($this->directory . '/plugins/settingsplug/setup.php', "<?php\n"
            . "function settingsplug_config_settings() {\n"
            . "    global \$tabs, \$settings;\n"
            . "    \$tabs['settingsplug'] = 'Settings <b>Fixture</b>';\n"
            . "    \$settings['settingsplug'] = [\n"
            . "        'settingsplug_color' => ['friendly_name' => 'Color', 'method' => 'drop_color', 'default' => '0'],\n"
            . "        'settingsplug_branch' => ['friendly_name' => 'Branch', 'method' => 'drop_tree', 'tree_id' => 1, 'default' => '0'],\n"
            . "        'settingsplug_api_secret' => ['friendly_name' => 'API secret', 'method' => 'textbox', 'max_length' => 64],\n"
            . "    ];\n"
            . "}\n"
            . "function settingsplug_settings_update() {\n"
            . "    // The hook reads the saved row and the submitted tab, as it did under settings.php.\n"
            . "    \$stored = db_fetch_cell(\"SELECT value FROM settings WHERE name = 'settingsplug_color'\");\n"
            . "    file_put_contents({$log}, 'global_settings_update:' . \$_POST['tab'] . ':' . \$stored . \"\\n\", FILE_APPEND);\n"
            . "}\n"));
    }

    /** @return list<string> */
    private function calls(): array
    {
        $file = $this->directory . '/calls.log';

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    /** @return array<string, string> */
    private function settings(string $schema, string $pattern): array
    {
        $statement = $this->database?->prepare('SELECT name, value FROM `' . $schema . '`.settings WHERE name LIKE ? ORDER BY name');
        self::assertNotNull($statement);
        $statement->execute([$pattern]);

        return $statement->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function answer(array $command, ?string $localDsn = null, bool $reuseSession = false): array
    {
        $child = $this->worker($command, $localDsn, reuseSession: $reuseSession);
        self::assertSame(0, $child->getExitCode(), $child->getErrorOutput() . $child->getOutput());
        $answer = json_decode($child->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertSame(['ok', self::ACTOR], [$answer['status'], $answer['actor']]);

        return $answer;
    }

    /**
     * @param array<string, mixed> $command
     * @param bool $body whether the run reaches lib/settings_worker.php
     * @param bool $reuseSession whether to resume the previous worker's session instead of signing in again
     */
    private function worker(array $command, ?string $localDsn = null, bool $body = true, bool $reuseSession = false): Process
    {
        $environment = [
            'KADUPUL_BROWSER_DENIAL_SOURCE_ROOT' => dirname(__DIR__, 2),
            'KADUPUL_BROWSER_DENIAL_WORKER_DSN' => $this->dsn,
            'KADUPUL_BROWSER_DENIAL_SESSION_BACKEND' => 'files',
            'KADUPUL_SETTINGS_LOCAL_DSN' => $localDsn ?? '',
        ];
        if (!$reuseSession || $this->session === null) {
            $seed = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'], null, $environment, json_encode([
                'root' => $this->directory, 'actor' => self::ACTOR, 'credential' => $this->credential, 'database' => false], JSON_THROW_ON_ERROR));
            $seed->mustRun();
            $this->session = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
        }
        $session = $this->session;
        $packet = ['actor' => self::ACTOR, 'credential' => $this->credential, 'session_id' => $session, 'session_path' => $this->directory . '/sessions',
            'page_path' => '/fixture/settings.php', 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
            'cookies' => ['BrowserRealmDenialFixture' => $session], 'query' => []] + $command + ['fields' => new \stdClass()];
        $options = ['-d', 'auto_prepend_file='];
        $scenario = hash('sha256', json_encode([$packet, $localDsn !== null], JSON_THROW_ON_ERROR));
        $measured = CodeCoverage::instance()->isActive();
        if ($measured) {
            if (!is_dir($this->directory . '/coverage')) {
                self::assertTrue(mkdir($this->directory . '/coverage', 0700));
            }
            $options = ['-d', 'extension=pcov.so', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__) . '/Fixtures/settings-worker-coverage.php'];
            if (self::$childPcovLoaded === null) {
                $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
                $probe->run();
                self::assertContains($probe->getExitCode(), [0, 1]);
                self::$childPcovLoaded = $probe->isSuccessful();
            }
            if (self::$childPcovLoaded) {
                array_splice($options, 0, 2);
            }
            $environment += ['KADUPUL_SETTINGS_COVERAGE_FIXTURE' => $this->directory, 'KADUPUL_SETTINGS_COVERAGE_SCENARIO' => $scenario];
        }
        $child = new Process([PHP_BINARY, ...$options, $this->directory . '/bin/legacy-settings.php'], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 60);
        $child->run();
        if ($measured) {
            $this->importCoverage($scenario, $body);
        }

        return $child;
    }

    private function importCoverage(string $scenario, bool $body): void
    {
        require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
        require_once __DIR__ . '/SettingsWorkerCoverageRegistration.php';
        $root = dirname(__DIR__, 2);
        $reports = glob($this->directory . '/coverage/*.coverage');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        $r = SettingsWorkerCoverageRegistration::class;
        $hits = $body ? [...$r::WORKERS, 'lib/settings_worker.php'] : $r::WORKERS;
        $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, $r::PRODUCER, $scenario, $r::SOURCES, $r::MARKERS, $hits);
        if (!self::$coverageRejectionsVerified) {
            self::assertSame(count($r::SOURCES) + count($r::MARKERS) + 10, \NativeChildCoverageEvidence::verifyRejections(
                $reports[0],
                $root,
                $r::PRODUCER,
                $scenario,
                $r::SOURCES,
                $r::MARKERS,
                $hits,
                'include/auth.php'
            ));
            self::$coverageRejectionsVerified = true;
        }
        CodeCoverage::instance()->codeCoverage()->merge($coverage);
        self::assertTrue(unlink($reports[0] . '.json'));
        self::assertTrue(unlink($reports[0]));
    }

    private static function user(): string
    {
        return getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root';
    }

    private static function password(): string
    {
        return getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '';
    }

    private static function schemaDsn(string $dsn, string $schema): string
    {
        return (string) preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $schema;
    }

    /** @return array{string, int} */
    private static function endpoint(string $dsn): array
    {
        $host = preg_match('/host=([^;]+)/', $dsn, $match) === 1 ? $match[1] : '127.0.0.1';
        $port = preg_match('/port=([0-9]+)/', $dsn, $match) === 1 ? (int) $match[1] : 3306;

        return [$host, $port];
    }
}
