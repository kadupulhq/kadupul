<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'main', '../session'));
        self::assertSame('2', $this->viewMode());

        // A session belongs only to a write on the main database.
        $own = $this->sessionOf(1);
        self::assertSame(['status' => 'failed'], $this->command($worker, 1, $action, $payload, 'web', self::SESSION));
        self::assertSame($own, $this->storedSession());
        self::assertSame('2', $this->viewMode());

        self::assertSame(['status' => 'ok'], $this->command($worker, 1, $action, $payload, 'main', self::SESSION));
        self::assertSame($saved, $this->viewMode());
        self::assertStringContainsString('sess_user_id|i:1;', $this->storedSession());
        self::assertStringNotContainsString('sess_user_language', $this->storedSession());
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

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function command(string $worker, int $actor, string $action, array $payload, string $database = 'main', ?string $session = null): array
    {
        $process = $this->runLegacyScript($worker, json_encode([
            'actor' => $actor,
            'action' => $action,
            'database' => $database,
            'payload' => $payload,
            ...($session === null ? [] : ['session_id' => $session, 'session_path' => $this->directory . '/sessions']),
        ], JSON_THROW_ON_ERROR));
        self::assertSame(1, preg_match('/\A' . self::MARKERS[$worker] . '=(\{.*\})\n\z/D', $process->getOutput(), $match), $process->getOutput() . $process->getErrorOutput());
        $result = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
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
