<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ConcurrentWorker.php';
require_once __DIR__ . '/NativeLegacyInstallation.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Who the user, user group and account profile workers refuse, against a real
 * schema. Each refusal is next to the same command from an admitted actor, and
 * a refused write must leave the record and the browser session as they were.
 */
final class IdentityWorkersNativeTest extends TestCase
{
    use NativeLegacyInstallation;
    use ConcurrentWorker;

    private const string SESSION = 'identityWorkerSession0123456789';

    private const array MARKERS = [
        'legacy-user-admin.php' => 'KADUPUL_USER_ADMIN_RESULT',
        'legacy-user-group-admin.php' => 'KADUPUL_USER_GROUP_RESULT',
        'legacy-account-profile.php' => 'KADUPUL_ACCOUNT_PROFILE_RESULT',
    ];

    /** Actors by id, with the realms each one holds itself. */
    private const array ACTORS = [
        1 => ['administrator', 'on', '', [1, 8, 20]],
        2 => ['disabled', '', '', [1, 8, 20]],
        3 => ['locked', 'on', 'on', [1, 8, 20]],
        4 => ['no_realm', 'on', '', []],
        5 => ['user_admin_without_console', 'on', '', [1]],
        6 => ['user_admin_through_group', 'on', '', [8]],
        7 => ['profile_only', 'on', '', [20]],
        8 => ['guest', 'on', '', [1, 8, 20]],
    ];

    protected function setUp(): void
    {
        $this->installLegacy('identity_workers', [...array_keys(self::MARKERS), 'worker-identity.php', 'worker-main-database.php', 'worker-graph-access.php']);
        self::assertTrue(mkdir($this->directory . '/sessions', 0700));
        $user = $this->database->prepare('INSERT INTO user_auth (id, username, realm, enabled, locked) VALUES (?, ?, 0, ?, ?)');
        $realm = $this->database->prepare('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)');
        foreach (self::ACTORS as $id => [$name, $enabled, $locked, $realms]) {
            $user->execute([$id, $name, $enabled, $locked]);
            foreach ($realms as $realmId) {
                $realm->execute([$id, $realmId]);
            }
        }
        $this->database->exec("INSERT INTO user_auth_group (id, name, description, enabled) VALUES (1, 'Operators', '', 'on')");
        $this->database->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 6)');
        $this->database->exec('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 1), (1, 8)');
        $this->database->exec("UPDATE settings SET value = '8' WHERE name = 'guest_user'");
        $this->database->exec("INSERT INTO settings_user (user_id, name, value) VALUES (1, 'default_view_mode', '2')");
    }

    protected function tearDown(): void
    {
        $this->uninstallLegacy(['/sessions']);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function admittedActors(): iterable
    {
        yield 'users' => ['legacy-user-admin.php', [1, 8]];
        yield 'user groups' => ['legacy-user-group-admin.php', [1, 8]];
        yield 'account profile' => ['legacy-account-profile.php', [1, 7]];
    }

    /** @param list<int> $admitted */
    #[DataProvider('admittedActors')]
    public function testOnlyEntitledActorsAreAnswered(string $worker, array $admitted): void
    {
        foreach ([...array_keys(self::ACTORS), 99] as $actor) {
            foreach (['web', 'main'] as $database) {
                $result = $this->command($worker, $actor, 'find', ['id' => 1, 'tab' => 'general'], $database);
                self::assertSame(
                    in_array($actor, $admitted, true) ? 'ok' : 'failed',
                    $result['status'],
                    (self::ACTORS[$actor][0] ?? 'missing') . ' on the ' . $database . ' connection',
                );
                if ($result['status'] === 'failed') {
                    self::assertSame(['status' => 'failed'], $result);
                }
            }
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function sessionWrites(): iterable
    {
        yield 'user settings' => ['legacy-user-admin.php', 'save_settings', '1'];
        yield 'account profile' => ['legacy-account-profile.php', 'reset_setting', '1'];
    }

    #[DataProvider('sessionWrites')]
    public function testASessionWriteNeedsTheActorsOwnSession(string $worker, string $action, string $saved): void
    {
        $payload = $action === 'save_settings'
            ? ['id' => 1, 'settings' => ['default_view_mode' => $saved], 'expected_revision' => $this->revision('legacy-user-admin.php')]
            : ['tab' => 'general', 'name' => 'default_view_mode'];

        $foreign = $this->sessionOf(7);
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', self::SESSION));
        self::assertSame($foreign, $this->storedSession());
        self::assertSame('2', $this->viewMode());

        self::assertTrue(unlink($this->sessionFile()));
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', self::SESSION));
        self::assertContains(glob($this->directory . '/sessions/*'), [[], [$this->sessionFile()]], 'a session that is gone is not replaced by a new one');
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', '../session'));
        self::assertSame('2', $this->viewMode());

        // A session belongs only to a write on the main database.
        $own = $this->sessionOf(1);
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'web', self::SESSION));
        self::assertSame($own, $this->storedSession());
        self::assertSame('2', $this->viewMode());

        // PHP itself would open this one: it exists, belongs to the actor and has a valid but too short id.
        $short = substr(self::SESSION, 0, 21);
        self::assertTrue(copy($this->sessionFile(), $this->directory . '/sessions/sess_' . $short));
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', $short));
        self::assertSame('2', $this->viewMode());

        self::assertSame(['status' => 'ok'], $this->command($worker, 1, $action, $payload, 'main', self::SESSION));
        self::assertSame($saved, $this->viewMode());
        self::assertStringContainsString('sess_user_id|i:1;', $this->storedSession());
        self::assertStringNotContainsString('sess_user_language', $this->storedSession());
    }

    /** @return iterable<string, array{string, array<string, array<string, mixed>>}> */
    public static function actionsWithoutASession(): iterable
    {
        yield 'users' => ['legacy-user-admin.php', [
            'find' => ['id' => 1, 'tab' => 'general'],
            'save_realms' => ['id' => 1, 'realm_ids' => [1, 8]],
            'update_policy' => ['id' => 1, 'policy_column' => 'policy_trees', 'policy_value' => 2],
            'change_permissions' => ['id' => 1, 'perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => [1]],
            'select' => ['operation' => 'enable', 'ids' => [2]],
            'apply' => ['operation' => 'enable', 'revisions' => [2 => '']],
            'plugin_save' => ['id' => 1, 'query' => [], 'post' => ['action' => 'save', 'id' => '1']],
        ]];
        yield 'account profile' => ['legacy-account-profile.php', ['logout_everywhere' => ['credential' => null]]];
    }

    /**
     * The other actions have no use for the browser's session, so a command that names one is refused, even for the actor's own.
     *
     * @param array<string, array<string, mixed>> $actions
     */
    #[DataProvider('actionsWithoutASession')]
    public function testOtherActionsNeverOpenTheSession(string $worker, array $actions): void
    {
        $own = $this->sessionOf(1);
        foreach ($actions as $action => $payload) {
            if (in_array($action, ['save_realms', 'update_policy', 'change_permissions'], true)) {
                $payload['expected_revision'] = $this->revision($worker);
            } elseif ($action === 'apply') {
                $payload['revisions'][2] = $this->command($worker, 1, 'select', ['operation' => 'enable', 'ids' => [2]])['items'][0]['revision'];
            }
            self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', self::SESSION), $action);
            self::assertSame($own, $this->storedSession(), $action);
            self::assertSame('ok', $this->command($worker, 1, $action, $payload)['status'], $action);
        }
    }

    /** What a refused command did to the session is dropped, not written when the worker ends. */
    public function testARefusedWriteLeavesTheSessionAsItWas(): void
    {
        $own = $this->sessionOf(1);
        $payload = ['id' => 1, 'settings' => ['default_view_mode' => 'x'], 'expected_revision' => $this->revision('legacy-user-admin.php')];
        self::assertSame('rejected', $this->command('legacy-user-admin.php', 1, 'save_settings', $payload, 'main', self::SESSION)['status']);
        self::assertSame($own, $this->storedSession());
    }

    /** @return iterable<string, array{string}> */
    public static function lostSessionWrites(): iterable
    {
        yield 'refused by the database' => ["SIGNAL SQLSTATE '45000'"];
        yield 'not stored without an error' => ['SET NEW.data = OLD.data'];
    }

    /** With sessions in the database a write counts only once the row holds it, and a failed one is not tried again. */
    #[DataProvider('lostSessionWrites')]
    public function testADatabaseSessionMustBeStored(string $loss): void
    {
        $this->addConfiguration('$cacti_db_session = true;');
        $own = $this->sessionOf(1);
        $this->database->prepare("INSERT INTO sessions (id, remote_addr, access, data, user_id, user_agent) VALUES (?, '192.0.2.1', 1, ?, 1, 'Fixture')")->execute([self::SESSION, $own]);
        $stored = fn(): string => (string) $this->database->query('SELECT data FROM sessions')->fetchColumn();
        $payload = ['tab' => 'general', 'name' => 'default_view_mode'];
        $save = ['id' => 1, 'settings' => ['default_view_mode' => '3'], 'expected_revision' => $this->revision('legacy-user-admin.php')];

        $this->database->exec('CREATE TRIGGER lose_session BEFORE UPDATE ON sessions FOR EACH ROW BEGIN IF NOT (NEW.data <=> OLD.data) THEN ' . $loss . '; END IF; END');
        self::assertSame(['status' => 'failed'], $this->command('legacy-user-admin.php', 1, 'save_settings', $save, 'main', self::SESSION));
        self::assertSame(['status' => 'failed'], $this->command('legacy-account-profile.php', 1, 'reset_setting', $payload, 'main', self::SESSION));
        self::assertSame($own, $stored());

        $this->database->exec('DROP TRIGGER lose_session');
        self::assertSame(['status' => 'ok'], $this->command('legacy-account-profile.php', 1, 'reset_setting', $payload, 'main', self::SESSION));
        self::assertStringContainsString('sess_user_id|i:1;', $stored());
        self::assertStringNotContainsString('sess_user_language', $stored());
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    }

    /** A write inside a transaction that a plugin left open could still be rolled back, so it is not reported as done. */
    public function testADatabaseSessionInAnOpenTransactionIsNotConfirmed(): void
    {
        $this->database->prepare('INSERT INTO sessions (id, data, user_id) VALUES (?, ?, 1)')->execute([self::SESSION, $this->sessionOf(1)]);
        foreach (['' => true, 'db_begin_transaction();' => false] as $transaction => $confirmed) {
            self::assertSame($confirmed, $this->probe("(static function (): bool {
                \$session = \\Kadupul\\LegacyWorker\\resume_browser_session(['session_id' => '" . self::SESSION . "'], 1, true, 'Cacti', true, true);
                $transaction

                return \\Kadupul\\LegacyWorker\\end_browser_session(\$session, true, static function (): void {});
            })()"));
        }
    }

    /** While the main server is away its sessions cannot be read, and the collector's own copy must not stand in for them. */
    public function testADatabaseSessionNeedsTheMainServer(): void
    {
        $this->database->prepare("INSERT INTO sessions (id, data, user_id) VALUES (?, ?, 1)")->execute([self::SESSION, $this->sessionOf(1)]);
        foreach (['true' => true, 'false' => false] as $online => $open) {
            $session = $this->probe("\\Kadupul\\LegacyWorker\\resume_browser_session(['session_id' => '" . self::SESSION . "'], 1, true, 'Cacti', true, $online)");
            self::assertSame(['id' => self::SESSION, 'open' => $open, 'database' => $open], $session);
        }
    }

    /** A worker that cannot reach the main database must not go on with the connection it has. */
    public function testAFailedMainConnectionKeepsTheOldOneAndIsReported(): void
    {
        $connect = <<<'PHP'
            (static function (): array {
                [$rdatabase_type, $rdatabase_default, $rdatabase_hostname, $rdatabase_username, $rdatabase_password, $rdatabase_port] = ['mysql', 'missing', '127.0.0.1', 'nobody', '', '1'];
                $rdatabase_ssl = $rdatabase_ssl_key = $rdatabase_ssl_cert = $rdatabase_ssl_ca = false;
                $rdatabase_retries = 1;
                $database_default = 'collector';
                $config = ['poller_id' => POLLER, 'connection' => 'online'];
                $connected = require __DIR__ . '/worker-main-database.php';

                return [$connected, $database_default];
            })()
            PHP;
        self::assertSame([false, 'collector'], $this->probe(str_replace('POLLER', '2', $connect)));
        self::assertSame([true, 'collector'], $this->probe(str_replace('POLLER', '1', $connect)), 'the main server has no other database to reach');
    }

    /** auth_credential_generation binds the sessions of an account. No form shows it or changes it, even when a plugin defines a setting of that name. */
    public function testTheSessionBindingAndPasswordsAreNeitherShownNorSaved(): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/include/global_settings.php', <<<'PHP'

            $settings_user['general'] += [
                'auth_credential_generation' => ['method' => 'textbox', 'friendly_name' => 'Binding', 'max_length' => 64],
                'probe_secret' => ['method' => 'textbox_password', 'friendly_name' => 'Secret', 'max_length' => 64],
                'probe_hidden' => ['method' => 'hidden', 'friendly_name' => 'Hidden'],
                'probe_shown' => ['method' => 'textbox', 'friendly_name' => 'Shown', 'max_length' => 64],
                'probe_group' => ['method' => 'checkbox_group', 'friendly_name' => 'Group', 'items' => ['auth_credential_generation' => ['friendly_name' => 'Binding']]],
            ];
            PHP, FILE_APPEND));
        $rows = ['auth_credential_generation' => 'stored-binding', 'probe_hidden' => 'stored-hidden', 'probe_secret' => 'stored-secret', 'probe_shown' => 'stored-shown'];
        foreach ($rows as $name => $value) {
            $this->database->prepare('INSERT INTO settings_user (user_id, name, value) VALUES (1, ?, ?)')->execute([$name, $value]);
            $this->database->prepare('INSERT INTO settings_user_group (group_id, name, value) VALUES (1, ?, ?)')->execute([$name, $value]);
        }
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1");
        foreach (['legacy-user-admin.php' => 'settings', 'legacy-user-group-admin.php' => 'settings', 'legacy-account-profile.php' => 'general'] as $worker => $tab) {
            $answer = $this->command($worker, 1, 'find', ['id' => 1, 'tab' => $tab], $tab === 'general' ? 'main' : 'web');
            $fields = array_column(array_merge(...array_column($answer['sections'] ?? $answer['setting_sections'], 'fields')), 'value', 'name');
            self::assertSame('stored-shown', $fields['probe_shown'], $worker);
            self::assertArrayNotHasKey('auth_credential_generation', $fields, $worker);
            self::assertArrayNotHasKey('probe_hidden', $fields, $worker);
            if ($tab === 'settings') {
                self::assertArrayNotHasKey('probe_secret', $fields, $worker);
            }
        }
        $stored = $this->probe('\Kadupul\LegacyWorker\stored_user_settings(1)');
        self::assertSame('stored-shown', $stored['probe_shown']);
        self::assertArrayNotHasKey('auth_credential_generation', $stored);

        $write = ['id' => 1, 'settings' => array_fill_keys(array_keys($rows), 'on'), 'expected_revision' => $this->revision('legacy-user-group-admin.php')];
        self::assertSame(['status' => 'ok'], $this->command('legacy-user-group-admin.php', 1, 'save_settings', $write));
        $saved = $this->database->query("SELECT name, value FROM settings_user_group WHERE group_id = 1 AND name IN ('" . implode("', '", array_keys($rows)) . "') ORDER BY name");
        self::assertSame(['probe_shown' => 'on'] + $rows, ['probe_shown' => 'on'] + $saved->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** The profile leaves out the fonts while the system sets them, so a save keeps the stored choice. */
    public function testAProfileSaveKeepsTheFontsItsFormLeavesOut(): void
    {
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1; REPLACE INTO settings_user (user_id, name, value) VALUES (1, 'custom_fonts', 'on')");
        foreach (['1' => 'on', '0' => ''] as $method => $stored) {
            $this->database->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '$method')");
            $save = ['tab' => 'general', 'full_name' => 'Administrator', 'email_address' => '', 'settings' => ['default_view_mode' => '1']];
            self::assertSame(['status' => 'ok'], $this->command('legacy-account-profile.php', 1, 'save', $save));
            self::assertSame(['1', $stored], [$this->viewMode(), $this->database->query("SELECT value FROM settings_user WHERE user_id = 1 AND name = 'custom_fonts'")->fetchColumn()]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function sharedFiles(): iterable
    {
        yield 'identity steps' => ['worker-identity.php'];
        yield 'main database' => ['worker-main-database.php'];
    }

    /** The file answers before it loads anything, so the guard of the next file cannot stand in for its own. */
    #[DataProvider('sharedFiles')]
    public function testASharedFileIsNotServedToTheWeb(string $file): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/bin/worker-io.php', '<?php exit("loaded");'));
        [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp($file), 2);
        self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
        self::assertSame('', $body);
    }

    public function testOnlyTheGroupWorkerIgnoresASession(): void
    {
        $foreign = $this->sessionOf(7);
        foreach (self::MARKERS as $worker => $marker) {
            $result = $this->command($worker, 1, 'find', ['id' => 1, 'tab' => 'general'], 'main', self::SESSION);
            self::assertSame($worker === 'legacy-user-group-admin.php' ? 'ok' : 'failed', $result['status'], $marker);
            self::assertSame($foreign, $this->storedSession(), $marker);
        }
    }

    public function testARemoteCollectorWritesToTheMainDatabaseOrNotAtAll(): void
    {
        $collector = $this->schema . '_collector';
        $this->database->exec("CREATE DATABASE `$collector` CHARACTER SET utf8mb4");
        try {
            foreach ($this->database->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                $this->database->exec("CREATE TABLE `$collector`.`$table` LIKE `$table`");
                $this->database->exec("INSERT INTO `$collector`.`$table` SELECT * FROM `$table`");
            }
            $config = (string) file_get_contents($this->directory . '/include/config.php');
            foreach (['offline' => '1', 'online' => null] as $state => $port) {
                self::assertNotFalse(file_put_contents($this->directory . '/include/config.php', $config . '
                    foreach (["type", "default", "hostname", "username", "password", "port", "retries", "ssl", "ssl_key", "ssl_cert", "ssl_ca"] as $name) {
                        $GLOBALS["rdatabase_" . $name] = $GLOBALS["database_" . $name];
                    }
                    $database_default = ' . var_export($collector, true) . ';
                    $poller_id = 2;
                    ' . ($port === null ? '' : '$rdatabase_port = ' . var_export($port, true) . ';')));

                foreach (['legacy-user-admin.php' => 'user_auth', 'legacy-user-group-admin.php' => 'user_auth_group'] as $worker => $table) {
                    $write = ['id' => 1, 'policy_column' => 'policy_trees', 'policy_value' => 2, 'expected_revision' => $this->revision($worker)];
                    self::assertSame($state === 'online' ? 'ok' : 'failed', $this->command($worker, 1, 'update_policy', $write)['status'], $worker);
                    self::assertSame($state === 'online' ? 2 : 1, (int) $this->database->query("SELECT policy_trees FROM $table WHERE id = 1")->fetchColumn(), $worker);
                    self::assertSame(1, (int) $this->database->query("SELECT policy_trees FROM `$collector`.$table WHERE id = 1")->fetchColumn(), $worker);
                }
                $profile = $this->command('legacy-account-profile.php', 1, 'reset_setting', ['tab' => 'general', 'name' => 'default_view_mode']);
                self::assertSame($state === 'online' ? 'ok' : 'failed', $profile['status']);
                self::assertSame($state === 'online' ? '1' : '2', $this->viewMode());
            }
        } finally {
            $this->database->exec("DROP DATABASE `$collector`");
        }
    }

    public function testAGroupNeverShowsOrSavesUserManagement(): void
    {
        $realms = fn(string $worker): array => array_column(array_merge(...array_column(
            $this->command($worker, 1, 'find', ['id' => 1, 'tab' => 'realms'], 'web')['realm_sections'],
            'items',
        )), 'checked', 'id');
        self::assertTrue($realms('legacy-user-admin.php')[1]);
        self::assertArrayNotHasKey(1, $realms('legacy-user-group-admin.php'));
        self::assertTrue($realms('legacy-user-group-admin.php')[8]);

        $write = ['id' => 1, 'realm_ids' => [1, 7], 'expected_revision' => $this->revision('legacy-user-group-admin.php')];
        self::assertSame(['status' => 'ok'], $this->command('legacy-user-group-admin.php', 1, 'save_realms', $write));
        self::assertSame([7], array_map(intval(...), $this->database->query('SELECT realm_id FROM user_auth_group_realm WHERE group_id = 1')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** Hidden or not, a tab of a plugin needs the browser's session, which its forms are bound to. */
    public function testAPluginTabIsShownInTheActorsSession(): void
    {
        $this->installProfilePlugin();
        $find = ['tab' => 'probe'];
        self::assertSame(['status' => 'failed'], $this->command('legacy-account-profile.php', 1, 'find', $find));

        $this->sessionOf(1);
        $shown = $this->command('legacy-account-profile.php', 1, 'find', $find, 'main', self::SESSION);
        self::assertSame(['ok', 'probe', []], [$shown['status'], $shown['current_tab'], $shown['sections']]);
        self::assertSame(['general' => 'General', 'probe' => 'Probe', 'unnamed' => 'unnamed'], $shown['tabs'], 'a tab whose key is no word is left out');
        self::assertSame('<form>probe</form>', $shown['plugin_html']);
        self::assertNotSame('', (string) $shown['plugin_csrf_token']);
        self::assertStringContainsString('sess_user_language', $this->storedSession(), 'showing a tab drops nothing from the session');

        // A plugin that forgets to return the tabs, or one that is gone, leaves the general tab.
        foreach (['lost', 'gone'] as $tabs) {
            $this->setting('profileprobe_tabs', $tabs);
            $shown = $this->command('legacy-account-profile.php', 1, 'find', $find, 'main', self::SESSION);
            self::assertSame(['ok', 'general', ['general' => 'General'], null], [$shown['status'], $shown['current_tab'], $shown['tabs'], $shown['plugin_html']]);
        }
        self::assertSame([], $this->pluginCalls());
    }

    /** A write for the tab of a plugin is that plugin's own. Once the tab is gone it is refused, and must not reach the core settings instead. */
    public function testAWriteForAPluginTabNeverChangesTheCoreSettings(): void
    {
        $this->installProfilePlugin();
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1");
        $writes = [
            'reset_all' => [],
            'reset_setting' => ['name' => 'default_view_mode'],
            'update_setting' => ['name' => 'default_view_mode', 'value' => '3'],
            'save' => ['full_name' => 'Renamed', 'email_address' => '', 'settings' => ['default_view_mode' => '3']],
        ];
        foreach ($writes as $action => $payload) {
            self::assertSame(['status' => 'ok'], $this->command('legacy-account-profile.php', 1, $action, ['tab' => 'probe'] + $payload), $action);
            self::assertSame('2', $this->viewMode(), $action);
        }
        $calls = ['auth_profile_reset', 'auth_profile_reset_value default_view_mode', 'auth_profile_update_data probe', 'auth_profile_save'];
        self::assertSame($calls, $this->pluginCalls());
        self::assertSame('Renamed', $this->account(1)['full_name']);

        $this->setting('profileprobe_refuses', 'on');
        $refused = $this->command('legacy-account-profile.php', 1, 'save', ['tab' => 'probe'] + $writes['save']);
        self::assertSame(['rejected', 'probe_value'], [$refused['status'], $refused['field']]);

        $this->setting('profileprobe_tabs', 'gone');
        $before = [$this->account(1), $this->settingsOf(1), $this->pluginCalls()];
        foreach ($writes as $action => $payload) {
            foreach (['probe', ['general']] as $tab) {
                $refused = $this->command('legacy-account-profile.php', 1, $action, ['tab' => $tab, 'full_name' => 'Renamed again'] + $payload);
                self::assertSame(['status' => 'rejected', 'message' => 'Invalid profile tab.', 'field' => null, 'parameters' => []], $refused, $action);
            }
        }
        self::assertSame($before, [$this->account(1), $this->settingsOf(1), $this->pluginCalls()]);
    }

    public function testAResetClearsTheAccountsOwnSettingsButNotItsSessionBinding(): void
    {
        $this->database->exec("INSERT INTO settings_user (user_id, name, value) VALUES (1, 'auth_credential_generation', 'binding'), (1, 'title_size', '14'), (7, 'default_view_mode', '3')");
        foreach (['', 'auth_credential_generation'] as $name) {
            self::assertSame(['status' => 'ok'], $this->command('legacy-account-profile.php', 1, 'reset_setting', ['tab' => 'general', 'name' => $name]));
        }
        self::assertSame(['auth_credential_generation' => 'binding', 'default_view_mode' => '2', 'title_size' => '14'], $this->settingsOf(1));

        $this->sessionOf(1);
        self::assertSame(['status' => 'ok'], $this->command('legacy-account-profile.php', 1, 'reset_all', ['tab' => 'general'], 'main', self::SESSION));
        self::assertSame(['auth_credential_generation' => 'binding'], $this->settingsOf(1));
        self::assertSame(['default_view_mode' => '3'], $this->settingsOf(7));
        self::assertStringNotContainsString('sess_messages', $this->storedSession(), 'the page reports the reset itself');
    }

    /** The page saves on every keystroke, so a value that a setting refuses is left unsaved without an error. */
    public function testAnUpdateStoresAnAllowedValueAlone(): void
    {
        $update = fn(string $name, mixed $value): array => $this->command('legacy-account-profile.php', 1, 'update_setting', ['tab' => 'general', 'name' => $name, 'value' => $value]);
        self::assertSame(['status' => 'ok'], $update('default_view_mode', '3'));
        self::assertSame('2', $this->viewMode(), 'an account that keeps no settings of its own');

        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1; INSERT INTO settings_user (user_id, name, value) VALUES (1, 'auth_credential_generation', 'binding')");
        self::assertSame(['status' => 'ok'], $update('default_view_mode', 3));
        self::assertSame('3', $this->viewMode());
        $before = [$this->account(1), $this->settingsOf(1)];
        foreach (['default_view_mode' => '9', 'title_size' => 'large', 'auth_credential_generation' => 'other', 'no_such_setting' => '1', 'password' => 'x'] as $name => $value) {
            self::assertSame(['status' => 'ok'], $update($name, $value), $name);
        }
        self::assertSame($before, [$this->account(1), $this->settingsOf(1)]);

        $other = $this->account(7);
        self::assertSame(['status' => 'ok'], $update('full_name', 'Ada & Co'));
        self::assertSame(['status' => 'ok'], $update('email_address', 'ada@example.test'));
        self::assertSame(['Ada & Co', 'ada@example.test'], [$this->account(1)['full_name'], $this->account(1)['email_address']]);
        self::assertSame($other, $this->account(7));
    }

    /** One bad value refuses the whole form: nothing that was submitted with it is stored, in the account or in the session. */
    public function testARefusedFormStoresNoneOfItsValues(): void
    {
        $this->setting('font_method', '0');
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1");
        $own = $this->sessionOf(1);
        $before = [$this->account(1), $this->settingsOf(1)];
        $settings = ['default_view_mode' => '1', 'title_size' => 'large'];

        $profile = $this->command('legacy-account-profile.php', 1, 'save', ['tab' => 'general', 'full_name' => 'Renamed', 'email_address' => 'a@example.test', 'settings' => $settings], 'main', self::SESSION);
        self::assertSame(['rejected', 'title_size'], [$profile['status'], $profile['field']]);
        $user = $this->command('legacy-user-admin.php', 1, 'save_settings', ['id' => 1, 'settings' => $settings, 'expected_revision' => $this->revision('legacy-user-admin.php')], 'main', self::SESSION);
        self::assertSame('rejected', $user['status']);
        self::assertSame($before, [$this->account(1), $this->settingsOf(1)]);
        self::assertSame($own, $this->storedSession());
    }

    /** A setting that the database refuses fails the write, and takes the others with it. */
    public function testAWriteThatTheDatabaseStopsLeavesTheSettingsAsTheyWere(): void
    {
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1;
            INSERT INTO settings_user (user_id, name, value) VALUES (1, 'min_tree_width', '200'), (1, 'title_size', '14');
            INSERT INTO settings_user_group (group_id, name, value) VALUES (1, 'default_view_mode', '2')");
        $stored = fn(): array => [$this->account(1), $this->settingsOf(1), $this->database->query('SELECT * FROM settings_user_group ORDER BY name')->fetchAll(\PDO::FETCH_ASSOC)];
        $before = $stored();
        $form = ['settings' => ['default_view_mode' => '1', 'min_tree_width' => '250']];
        $writes = [
            ['legacy-account-profile.php', 'reset_setting', ['tab' => 'general', 'name' => 'min_tree_width']],
            ['legacy-account-profile.php', 'reset_all', ['tab' => 'general']],
            ['legacy-account-profile.php', 'update_setting', ['tab' => 'general', 'name' => 'min_tree_width', 'value' => '250']],
            ['legacy-account-profile.php', 'save', ['tab' => 'general', 'full_name' => 'Renamed', 'email_address' => ''] + $form],
            ['legacy-user-admin.php', 'save_settings', ['id' => 1, 'expected_revision' => $this->revision('legacy-user-admin.php')] + $form],
            ['legacy-user-group-admin.php', 'save_settings', ['id' => 1, 'expected_revision' => $this->revision('legacy-user-group-admin.php')] + $form],
        ];
        // The view mode of a form is stored before the setting that is refused, and a reset removes a setting before it stores the default.
        foreach (['settings_user', 'settings_user_group'] as $table) {
            foreach (["INSERT ON $table" => "NEW.name <> 'default_view_mode'", "DELETE ON $table" => "OLD.name = 'title_size'"] as $event => $refused) {
                $this->database->exec('CREATE TRIGGER refuse_' . strtolower(str_replace(' ', '_', $event)) . " BEFORE $event FOR EACH ROW
                    IF $refused THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
            }
        }
        foreach ($writes as [$worker, $action, $payload]) {
            self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload), $worker . ' ' . $action);
            self::assertSame($before, $stored(), $worker . ' ' . $action);
        }
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function settingsWrites(): iterable
    {
        yield 'own profile' => ['legacy-account-profile.php', 'save', ['tab' => 'general', 'settings' => ['default_view_mode' => '1']]];
        yield 'own setting' => ['legacy-account-profile.php', 'update_setting', ['tab' => 'general', 'name' => 'default_view_mode', 'value' => '1']];
        yield 'user form' => ['legacy-user-admin.php', 'save_settings', ['id' => 1, 'settings' => ['default_view_mode' => '1']]];
    }

    /** Whoever writes to an account takes its row first. A second one waits for it, and neither ends in a deadlock. */
    #[DataProvider('settingsWrites')]
    public function testTwoWritesToOneAccountWaitForEachOther(string $worker, string $action, array $payload): void
    {
        self::assertInstanceOf(\PDO::class, $this->database);
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1");
        $payload += $action === 'save_settings' ? ['expected_revision' => $this->revision($worker)] : [];
        $other = new \PDO($this->installationDsn(), getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $other->exec('UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = 1');
        $output = self::runIntoLock(
            new ApplicationWorker($this->directory, 'bin/' . $worker),
            ['actor' => 1, 'action' => $action, 'database' => 'main', 'payload' => $payload],
            [],
            $this->database,
            $this->schema,
            'SELECT id FROM user_auth WHERE%FOR UPDATE',
            static function () use ($other): void {
                $other->exec("REPLACE INTO settings_user (user_id, name, value) VALUES (1, 'default_view_mode', '3')");
                $other->commit();
            },
        );
        self::assertStringContainsString('"status":"ok"', $output);
        self::assertSame('1', $this->viewMode(), 'the later write stays');
    }

    /** The realms are stored by then. An account that kept its cached permissions would keep a realm that it lost. */
    public function testTheResetAfterARealmSaveIsTriedAgain(): void
    {
        $this->database->exec("INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 7);
            CREATE TRIGGER busy BEFORE UPDATE ON user_auth FOR EACH ROW
            IF NEW.reset_perms <> OLD.reset_perms AND COALESCE(@refused, 0) < 2 THEN
                SET @refused = COALESCE(@refused, 0) + 1;
                SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock of the fixture';
            END IF");
        foreach (['legacy-user-admin.php' => 1, 'legacy-user-group-admin.php' => 7] as $worker => $affected) {
            $epoch = $this->account($affected)['reset_perms'];
            self::assertSame(['status' => 'ok'], $this->command($worker, 1, 'save_realms', ['id' => 1, 'realm_ids' => [1, 8], 'expected_revision' => $this->revision($worker)]), $worker);
            self::assertNotSame($epoch, $this->account($affected)['reset_perms'], $worker);
        }
    }

    /** A view that the account may not open is no choice for its default, whatever is submitted. */
    public function testTheDefaultViewIsAViewTheAccountMayOpen(): void
    {
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on', show_tree = '', show_list = 'on', show_preview = 'on' WHERE id = 7");
        $choices = function (): ?array {
            $sections = $this->command('legacy-account-profile.php', 7, 'find', ['tab' => 'general'], 'web')['sections'];

            return array_column(array_merge(...array_column($sections, 'fields')), 'choices', 'name')['default_view_mode'] ?? null;
        };
        $save = fn(string $mode): string => $this->command('legacy-account-profile.php', 7, 'save', ['tab' => 'general', 'settings' => ['default_view_mode' => $mode]])['status'];
        self::assertSame([2 => 'List View', 3 => 'Preview View'], $choices());
        self::assertSame('ok', $save('2'));

        $this->database->exec("UPDATE user_auth SET show_list = '', show_preview = '' WHERE id = 7");
        self::assertNull($choices());
        self::assertSame('ok', $save('3'));
        self::assertSame('2', $this->settingsOf(7)['default_view_mode']);
    }

    public function testLogoutEverywhereNeedsTheBindingOfTheAccount(): void
    {
        $this->database->exec("UPDATE user_auth SET password = 'stored' WHERE id = 1; INSERT INTO sessions (id, data, user_id) VALUES ('one', '', 1), ('seven', '', 7);
            INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (1, 'host', NOW(), 't1'), (7, 'host', NOW(), 't7')");
        $holders = fn(): array => $this->database->query('SELECT user_id FROM sessions UNION ALL SELECT user_id FROM user_auth_cache')->fetchAll(\PDO::FETCH_COLUMN);
        $binding = $this->probe("auth_session_credential_generation(1, 'stored')");
        foreach ([null, 'x', str_repeat('0', 64)] as $credential) {
            self::assertSame(['status' => 'ok', 'revoked' => false], $this->command('legacy-account-profile.php', 1, 'logout_everywhere', ['credential' => $credential]));
        }
        self::assertCount(4, $holders());
        self::assertStringContainsString('Logout Everywhere could not be committed for user 1', $this->log());

        self::assertSame(['status' => 'ok', 'revoked' => true], $this->command('legacy-account-profile.php', 1, 'logout_everywhere', ['credential' => $binding]));
        self::assertSame([7, 7], array_map(intval(...), $holders()));
        self::assertStringContainsString('All sessions revoked for user 1', $this->log());
        self::assertSame(['status' => 'ok', 'revoked' => false], $this->command('legacy-account-profile.php', 1, 'logout_everywhere', ['credential' => $binding]), 'the binding was replaced');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedCommands(): iterable
    {
        $command = ['actor' => 1, 'action' => 'find', 'database' => 'web', 'payload' => ['id' => 1]];
        yield 'no JSON' => ['{'];
        yield 'too long' => [json_encode(['payload' => ['x' => str_repeat('x', 131_072)]] + $command)];
        yield 'no command' => ['7'];
        yield 'an anonymous actor' => [json_encode(['actor' => 0] + $command)];
        yield 'a text actor' => [json_encode(['actor' => '1'] + $command)];
        yield 'an unknown action' => [json_encode(['action' => 'drop'] + $command)];
        yield 'no payload' => [json_encode(['payload' => null] + $command)];
    }

    /** The command is refused before the worker loads the application, which is not there in this test. */
    #[DataProvider('malformedCommands')]
    public function testAMalformedCommandIsRefusedUnread(string $command): void
    {
        self::assertTrue(unlink($this->directory . '/include/global.php'));
        foreach (self::MARKERS as $worker => $marker) {
            $process = $this->runLegacyScript($worker, $command);
            self::assertSame([1, $marker . '={"status":"failed"}' . "\n", ''], [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()]);
        }
    }

    /** What a plugin or the configuration prints could be taken for the answer, so output that cannot be dropped fails the command. */
    public function testOutputThatCannotBeDroppedFailsTheCommand(): void
    {
        $this->addConfiguration('ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS ^ PHP_OUTPUT_HANDLER_REMOVABLE); print "printed\n";');
        foreach (self::MARKERS as $worker => $marker) {
            $process = $this->runLegacyScript($worker, json_encode(['actor' => 1, 'action' => 'find', 'payload' => ['id' => 1]], JSON_THROW_ON_ERROR));
            self::assertSame(1, $process->getExitCode());
            self::assertStringStartsWith('printed', $process->getOutput());
            self::assertStringEndsWith("\n" . $marker . '={"status":"failed"}' . "\n", $process->getOutput());
        }
    }

    /** The database handler stores the browser with the session: the one that the command names, or else the one before. The address stays that of the login. */
    public function testADatabaseSessionKeepsItsBrowser(): void
    {
        $this->addConfiguration('$cacti_db_session = true;');
        $this->database->prepare("INSERT INTO sessions (id, remote_addr, access, data, user_id, user_agent) VALUES (?, '192.0.2.1', 1, ?, 1, 'Fixture')")->execute([self::SESSION, $this->sessionOf(1)]);
        $browser = fn(): array => $this->database->query('SELECT remote_addr, user_agent FROM sessions')->fetch(\PDO::FETCH_NUM);
        $reset = fn(array $server): array => $this->command('legacy-account-profile.php', 1, 'reset_all', ['tab' => 'general'], 'main', self::SESSION, $server);
        self::assertSame(['status' => 'ok'], $reset([]));
        self::assertSame(['192.0.2.1', 'Fixture'], $browser());
        self::assertSame(['status' => 'ok'], $reset(['REMOTE_ADDR' => '192.0.2.2', 'HTTP_USER_AGENT' => 'Another']));
        self::assertSame(['192.0.2.1', 'Another'], $browser());

        $this->database->exec("DROP TABLE sessions; INSERT INTO settings_user (user_id, name, value) VALUES (1, 'default_view_mode', '2')");
        self::assertSame(['status' => 'failed'], $reset([]));
        self::assertSame('2', $this->viewMode());
    }

    /** Realms that belong to no role are offered on their own, and a form that could offer none would remove every realm that is granted. */
    public function testTheRealmFormOffersEveryRealmOrFails(): void
    {
        $arrays = (string) file_get_contents($this->directory . '/include/global_arrays.php');
        $append = fn(string $code): int|false => file_put_contents($this->directory . '/include/global_arrays.php', $arrays . "\n" . $code);
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 990); INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 990)');
        $workers = ['legacy-user-admin.php', 'legacy-user-group-admin.php'];

        self::assertNotFalse($append("\$user_auth_realms[990] = 'Probe realm'; \$user_auth_roles['No list'] = 'realm 990'; \$user_auth_roles['No realm'] = [991];"));
        foreach ($workers as $worker) {
            $sections = array_column($this->command($worker, 1, 'find', ['id' => 1, 'tab' => 'realms'], 'web')['realm_sections'], 'items', 'title');
            self::assertContains(['id' => 990, 'label' => 'Probe realm', 'checked' => true], $sections['Other Realms'], $worker);
            self::assertSame([], array_intersect(['No list', 'No realm'], array_keys($sections)), $worker);
        }
        self::assertNotFalse($append('$user_auth_roles = null;'));
        foreach ($workers as $worker) {
            self::assertSame(['status' => 'failed'], $this->command($worker, 1, 'find', ['id' => 1, 'tab' => 'realms'], 'web'), $worker);
        }
    }

    /** As on the old pages: who may see a graph, and which policy says so. Hide Disabled is a setting of an account, so it restricts no group. */
    public function testTheGraphPermissionsNameThePolicyThatDecides(): void
    {
        $this->setting('graph_auth_method', '1');
        $this->database->exec("UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2, graph_settings = 'on' WHERE id = 6;
            UPDATE user_auth_group SET name = 'R&D', policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = 1;
            INSERT INTO host (id, description, hostname, disabled) VALUES (21, 'Switch', 'switch.example.test', 'on'), (22, 'Server', 'server.example.test', '');
            INSERT INTO graph_templates (id, name) VALUES (31, 'Interface');
            INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (11, 31, 21), (12, 0, 22);
            INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title_cache) VALUES (0, 31, 'Template'), (12, 0, 'Memory'), (11, 31, 'Traffic');
            INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 11, 1), (1, 12, 3);
            INSERT INTO settings_user (user_id, name, value) VALUES (6, 'hide_disabled', '')");
        $items = fn(string $worker, int $id, array $filters = []): array => $this->command($worker, 1, 'find', ['id' => $id, 'tab' => 'permsg', 'filters' => $filters], 'web')['permission_items'];
        $memory = ['id' => 12, 'name' => 'Memory', 'detail' => ''];
        $traffic = ['id' => 11, 'name' => 'Traffic', 'detail' => 'Interface'];
        $group = 'Graph:(Group/R&D)';

        self::assertSame([
            $memory + ['associated' => false, 'effective' => 'Restricted', 'reason' => "Restricted By: $group, Graph+Device+Template:(Group/R&D)"],
            $traffic + ['associated' => true, 'effective' => 'Granted', 'reason' => "Granted By: $group"],
        ], $items('legacy-user-group-admin.php', 1));

        $own = 'Restricted By: Graph:(User), Graph+Device+Template:(User)';
        $refused = $memory + ['associated' => false, 'effective' => 'Restricted', 'reason' => "$own, $group, Graph+Device+Template:(Group/R&D)"];
        self::assertSame([$refused, $traffic + ['associated' => false, 'effective' => 'Granted', 'reason' => "Granted By: $group, $own"]], $items('legacy-user-admin.php', 6));

        // An account that never chose hides them.
        $this->database->exec('DELETE FROM settings_user WHERE user_id = 6');
        $hidden = $traffic + ['associated' => false, 'effective' => 'Restricted', 'reason' => "Restricted By: Device:(Hide Disabled), Granted By: $group, $own"];
        self::assertSame([$refused, $hidden], $items('legacy-user-admin.php', 6));
        self::assertSame([$hidden], $items('legacy-user-admin.php', 6, ['filter' => 'Traf']));
        self::assertSame([], $items('legacy-user-admin.php', 6, ['associated' => 'true']));
    }

    /** What a plugin adds to the settings may be of a kind the forms do not know. The rest of the form still works. */
    public function testASettingThatIsNoneIsLeftOutOfTheForms(): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/include/global_settings.php', <<<'PHP'

            $settings_user['general'] += ['probe_none' => 'no definition', 'probe_color' => ['method' => 'drop_color', 'friendly_name' => 'Color', 'default' => '0']];
            $settings_user += ['probe_section' => 'no section'];
            PHP, FILE_APPEND));
        $this->database->exec("UPDATE user_auth SET graph_settings = 'on' WHERE id = 1; INSERT INTO colors (id, name, hex) VALUES (1, 'Blue', '0000FF'), (2, '', '00FF00')");
        foreach (['legacy-user-admin.php' => 'settings', 'legacy-user-group-admin.php' => 'settings', 'legacy-account-profile.php' => 'general'] as $worker => $tab) {
            $answer = $this->command($worker, 1, 'find', ['id' => 1, 'tab' => $tab], 'web');
            $sections = array_column($answer['sections'] ?? $answer['setting_sections'], 'fields', 'key');
            self::assertArrayNotHasKey('probe_section', $sections, $worker);
            $choices = array_column($sections['general'], 'choices', 'name');
            self::assertArrayNotHasKey('probe_none', $choices, $worker);
            self::assertSame(['0' => 'None', '1' => 'Blue (#0000FF)', '2' => '#00FF00'], $choices['probe_color'], $worker);
        }

        $write = ['id' => 1, 'settings' => ['default_view_mode' => '1', 'probe_none' => 'x'], 'expected_revision' => $this->revision('legacy-user-group-admin.php')];
        self::assertSame(['status' => 'ok'], $this->command('legacy-user-group-admin.php', 1, 'save_settings', $write));
        $saved = $this->database->query('SELECT name, value FROM settings_user_group WHERE group_id = 1')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['1', false], [$saved['default_view_mode'], isset($saved['probe_none'])]);

        foreach (['legacy-account-profile.php' => 'save', 'legacy-user-admin.php' => 'save_settings'] as $worker => $action) {
            $this->database->exec('DELETE FROM settings_user');
            $write = ['id' => 1, 'tab' => 'general', 'settings' => ['default_view_mode' => '1', 'probe_none' => 'x']];
            $write['expected_revision'] = $this->revision('legacy-user-admin.php');
            self::assertSame(['status' => 'ok'], $this->command($worker, 1, $action, $write), $worker);
            $saved = $this->settingsOf(1);
            self::assertSame(['1', false], [$saved['default_view_mode'], isset($saved['probe_none'])], $worker);
        }
    }

    /** Without the configured realms an administrator can still choose the ones that Kadupul has itself. */
    public function testTheBuiltInAuthenticationRealmsStandInForMissingOnes(): void
    {
        $realms = fn(): array => $this->command('legacy-user-admin.php', 1, 'find', ['id' => 1, 'tab' => 'general'], 'web')['auth_realms'];
        $builtIn = [0 => 'Local', 2 => 'Web Basic', 3 => 'LDAP'];
        self::assertNotSame($builtIn, $realms());
        self::assertNotFalse(file_put_contents($this->directory . '/include/global_arrays.php', "\n\$auth_realms = ['none'  => 'Unusable'];", FILE_APPEND));
        self::assertSame($builtIn, $realms());
    }

    /**
     * A plugin with a profile tab of its own that notes every call for it. Its settings say
     * which tabs it returns (nothing after 'lost', none of its own once 'gone') and whether it refuses a save.
     */
    private function installProfilePlugin(): void
    {
        self::assertTrue(mkdir($this->directory . '/plugins/profileprobe', 0700, true));
        self::assertNotFalse(file_put_contents($this->directory . '/plugins/profileprobe/setup.php', <<<'PLUGIN'
            <?php
            function profileprobe_tabs(array $tabs): ?array
            {
                return match (read_config_option('profileprobe_tabs')) {
                    'lost' => null,
                    'gone' => $tabs,
                    default => $tabs + ['probe' => 'Probe', 'unnamed' => ['display' => ['no text']], 'no word' => 'Left out'],
                };
            }
            function profileprobe_show(string $tab): string
            {
                print '<form>' . $tab . '</form>';

                return $tab;
            }
            function profileprobe_note(string $call): void
            {
                db_execute_prepared('INSERT INTO probe_calls (name) VALUES (?)', [$call]);
            }
            function profileprobe_action(array $arguments): void
            {
                profileprobe_note($arguments[0]);
                if ($arguments[0] === 'auth_profile_save' && read_config_option('profileprobe_refuses') === 'on') {
                    $_SESSION['sess_error_fields']['probe_value'] = 'probe_value';
                }
            }
            function profileprobe_reset(string $name): string
            {
                profileprobe_note('auth_profile_reset_value ' . $name);

                return $name;
            }
            function profileprobe_update(string $tab): string
            {
                profileprobe_note('auth_profile_update_data ' . $tab);

                return $tab;
            }
            PLUGIN));
        $this->database->exec("CREATE TABLE probe_calls (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL);
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('profileprobe', 'Profile probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES
                ('profileprobe', 'auth_profile_tabs', 'setup.php', 'profileprobe_tabs', 1),
                ('profileprobe', 'auth_profile_run_action', 'setup.php', 'profileprobe_show', 1),
                ('profileprobe', 'auth_profile_reset', 'setup.php', 'profileprobe_action', 1),
                ('profileprobe', 'auth_profile_save', 'setup.php', 'profileprobe_action', 1),
                ('profileprobe', 'auth_profile_reset_value', 'setup.php', 'profileprobe_reset', 1),
                ('profileprobe', 'auth_profile_update_data', 'setup.php', 'profileprobe_update', 1)");
    }

    /** @return list<string> */
    private function pluginCalls(): array
    {
        return $this->database->query('SELECT name FROM probe_calls ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function setting(string $name, string $value): void
    {
        $this->database->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
    }

    /** @return array<string, mixed> */
    private function account(int $id): array
    {
        return $this->database->query('SELECT * FROM user_auth WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> */
    private function settingsOf(int $id): array
    {
        return $this->database->query('SELECT name, value FROM settings_user WHERE user_id = ' . $id . ' ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function log(): string
    {
        return (string) file_get_contents($this->directory . '/log/cacti.log');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $server what the command says about the browser
     * @return array<string, mixed>
     */
    private function command(string $worker, int $actor, string $action, array $payload, string $database = 'main', ?string $session = null, array $server = []): array
    {
        $process = $this->runLegacyScript($worker, json_encode([
            'actor' => $actor,
            'action' => $action,
            'database' => $database,
            'payload' => $payload,
            'server' => $server,
            ...($session === null ? [] : ['session_id' => $session, 'session_path' => $this->directory . '/sessions']),
        ], JSON_THROW_ON_ERROR));
        self::assertSame(1, preg_match('/\A' . self::MARKERS[$worker] . '=(\{.*\})\n\z/D', $process->getOutput(), $match), $process->getOutput() . $process->getErrorOutput());
        $result = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
    }

    private function addConfiguration(string $code): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/include/config.php', $code . "\n", FILE_APPEND));
    }

    /** The value of an expression inside a bootstrapped worker, for a step that no command reaches on its own. */
    private function probe(string $expression): mixed
    {
        self::assertNotFalse(file_put_contents($this->directory . '/bin/probe.php', <<<PHP
            <?php
            require __DIR__ . '/worker-identity.php';
            \$no_http_headers = true;
            ob_start();
            require __DIR__ . '/../include/global.php';
            \$value = $expression;
            ob_end_clean();
            echo 'PROBE=' . json_encode(\$value, JSON_THROW_ON_ERROR) . "\n";
            PHP));
        $process = $this->runProbe('probe.php');
        self::assertSame(1, preg_match('/^PROBE=(.*)$/m', $process->getOutput(), $match), $process->getOutput() . $process->getErrorOutput());

        return json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
    }

    private function revision(string $worker): string
    {
        return $this->command($worker, 1, 'select', ['operation' => 'enable', 'ids' => [1]], 'web')['items'][0]['revision'];
    }

    /** The administrator's stored view mode on the main database, 2 until a write resets it to the default of 1. */
    private function viewMode(): string
    {
        return (string) $this->database->query("SELECT value FROM settings_user WHERE user_id = 1 AND name = 'default_view_mode'")->fetchColumn();
    }

    private function sessionFile(): string
    {
        return $this->directory . '/sessions/sess_' . self::SESSION;
    }

    private function sessionOf(int $userId): string
    {
        $session = 'cacti_cwd|' . serialize($this->directory) . 'sess_user_id|' . serialize($userId) . 'sess_user_language|' . serialize('fr-FR');
        self::assertNotFalse(file_put_contents($this->sessionFile(), $session));

        return $session;
    }

    private function storedSession(): string
    {
        return (string) file_get_contents($this->sessionFile());
    }
}
