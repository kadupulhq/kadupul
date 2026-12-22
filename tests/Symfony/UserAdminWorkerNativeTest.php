<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ConcurrentWorker.php';
require_once __DIR__ . '/IdentityWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rules of User Management, asserted on the worker that applies them. */
final class UserAdminWorkerNativeTest extends TestCase
{
    use IdentityWorkerCandidate;
    use ConcurrentWorker;

    private const string WORKER = 'bin/legacy-user-admin.php';
    private const string MARKER = 'KADUPUL_USER_ADMIN_RESULT';
    private const string SCHEMA = 'kadupul_user_admin_';
    private const string TABLE = 'user_auth';
    private const string STRONG = 'Str0ng-pass';

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function save(int $id, array $data): array
    {
        $row = $this->record($id);

        return $this->change('save_general', $id, ['data' => $data + [
            'username' => $row['username'] ?? 'created', 'full_name' => $row['full_name'] ?? '', 'email_address' => '', 'realm' => (int) ($row['realm'] ?? 0),
            'password' => '', 'password_confirm' => '', 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
        ]]);
    }

    /** @return array<string, mixed> */
    private function savePassword(int $id, string $password, ?int $realm = null): array
    {
        return $this->save($id, ['password' => $password, 'password_confirm' => $password] + ($realm === null ? [] : ['realm' => $realm]));
    }

    private function setting(string $name, string $value): void
    {
        $this->db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
    }

    private static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function testAPasswordMustMeetTheRules(): void
    {
        $before = $this->state();
        foreach (['Ab1', 'Abcdefghij', 'abcdefgh1'] as $password) {
            $answer = $this->savePassword(42, $password);
            self::assertSame(['rejected', 'password'], [$answer['status'], $answer['field']], $password);
        }
        $mismatch = $this->save(42, ['password' => self::STRONG, 'password_confirm' => self::STRONG . 'x']);
        self::assertSame(['rejected', 'password_confirm'], [$mismatch['status'], $mismatch['field']]);
        self::assertSame($before, $this->state());

        self::assertSame('ok', $this->savePassword(42, self::STRONG)['status']);
        self::assertTrue(password_verify(self::STRONG, (string) $this->record(42)['password']));
    }

    public function testABlankPasswordKeepsTheStoredOne(): void
    {
        $stored = $this->record(42)['password'];
        self::assertSame('ok', $this->save(42, ['full_name' => 'Alice Renamed'])['status']);
        self::assertSame([$stored, 'Alice Renamed'], [$this->record(42)['password'], $this->record(42)['full_name']]);
    }

    public function testAnEarlierPasswordIsRefusedAndTheReplacedOneIsRemembered(): void
    {
        $this->setting('secpass_history', '2');
        $older = self::hash('Older1pass');
        $this->db->prepare('UPDATE user_auth SET password_history = ? WHERE id = 42')->execute([self::hash('Oldest1pass') . '|' . $older]);
        $current = (string) $this->record(42)['password'];
        foreach (['on', ''] as $enabled) {
            $this->db->exec("UPDATE user_auth SET enabled = '" . $enabled . "' WHERE id = 42");
            foreach ([self::OLD_PASSWORD, 'Older1pass'] as $password) {
                $answer = $this->savePassword(42, $password);
                self::assertSame(['rejected', 'password'], [$answer['status'], $answer['field']], $password);
            }
        }
        self::assertSame($current, $this->record(42)['password']);

        self::assertSame('ok', $this->savePassword(42, self::STRONG)['status']);
        self::assertSame($older . '|' . $current, $this->record(42)['password_history']);
    }

    public function testOnlyTheLocalRealmHoldsAPasswordToTheRules(): void
    {
        self::assertSame('ok', $this->savePassword(42, 'short', 3)['status']);
        self::assertSame('3', $this->record(42)['realm']);

        // The weak password cannot be carried into the Local realm, or be set there.
        foreach (['', 'short'] as $password) {
            $answer = $this->savePassword(42, $password, 0);
            self::assertSame(['rejected', 'password'], [$answer['status'], $answer['field']], $password);
            self::assertSame('3', $this->record(42)['realm']);
        }

        self::assertSame('ok', $this->savePassword(42, self::STRONG, 0)['status']);
        self::assertSame('0', $this->record(42)['realm']);
        self::assertTrue(password_verify(self::STRONG, (string) $this->record(42)['password']));
    }

    public function testATemplateAccountStaysInTheLocalRealmAndItsRules(): void
    {
        $answer = $this->savePassword(3, 'short', 3);
        self::assertSame(['rejected', 'password'], [$answer['status'], $answer['field']]);
        self::assertSame('ok', $this->savePassword(3, self::STRONG, 3)['status']);
        self::assertSame(['0', ''], [$this->record(3)['realm'], $this->record(3)['enabled']]);
    }

    public function testThePrimaryAdministratorKeepsItsRealm(): void
    {
        foreach ([2, 3] as $realm) {
            $this->db->exec("UPDATE user_auth SET password = '', realm = " . $realm . ' WHERE id = 1');
            self::assertSame('ok', $this->save(1, ['realm' => 0, 'full_name' => 'Renamed ' . $realm])['status']);
            self::assertSame([(string) $realm, 'Renamed ' . $realm, 'on'], [$this->record(1)['realm'], $this->record(1)['full_name'], $this->record(1)['enabled']]);
        }
        self::assertSame('ok', $this->savePassword(1, 'short')['status']);
        self::assertSame('3', $this->record(1)['realm']);
    }

    /** The realm of a removed domain: an account may stay in it, but none may move to it. */
    public function testAnAccountIsSavedWhenItsRealmIsNoLongerOffered(): void
    {
        $this->setting('user_template', '43');
        $this->db->exec('UPDATE user_auth SET realm = 1001 WHERE id IN (1, 42, 43)');
        $data = static fn(string $name, string $password = ''): array => ['data' => [
            'username' => $name, 'full_name' => 'Renamed', 'password' => $password, 'password_confirm' => $password, 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
        ]];
        foreach ([1, 42] as $id) {
            self::assertSame('ok', $this->change('save_general', $id, $data((string) $this->record($id)['username']))['status']);
            self::assertSame(['1001', 'Renamed'], [$this->record($id)['realm'], $this->record($id)['full_name']]);
        }
        self::assertSame('ok', $this->save(42, ['realm' => 1001])['status']);

        // A template account is always local, which needs a password that meets the local rules.
        $answer = $this->change('save_general', 43, $data('bob'));
        self::assertSame(['rejected', 'password'], [$answer['status'], $answer['field']]);
        self::assertSame('1001', $this->record(43)['realm']);
        self::assertSame('ok', $this->change('save_general', 43, $data('bob', self::STRONG))['status']);
        self::assertSame(['0', 'Renamed'], [$this->record(43)['realm'], $this->record(43)['full_name']]);

        foreach ([[42, 1002], [0, 1001]] as [$id, $realm]) {
            $answer = $this->ask('save_general', ['id' => $id, 'expected_revision' => $id === 0 ? null : $this->revision($id)]
                + ['data' => ['realm' => $realm] + $data('another', self::STRONG)['data']]);
            self::assertSame(['rejected', 'realm'], [$answer['status'], $answer['field']]);
        }
    }

    public function testAUserNameIsUniqueWithinItsRealm(): void
    {
        $answer = $this->save(42, ['username' => 'bob']);
        self::assertSame(['rejected', 'username'], [$answer['status'], $answer['field']]);
        self::assertSame('alice', $this->record(42)['username']);
        $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id = 43');
        self::assertSame('ok', $this->save(42, ['username' => 'bob'])['status']);
    }

    public function testASaveResetsTheUserAndEndsRememberedLoginsWithThePassword(): void
    {
        self::assertSame('ok', $this->savePassword(42, self::STRONG)['status']);
        $this->assertReset([42]);
        self::assertSame(['42'], $this->column("SELECT value FROM probe_hooks WHERE hook = 'save'"));
    }

    /** @return array<string, list<string>> accounts that still hold a login of each kind */
    private function logins(): array
    {
        $logins = [];
        foreach (['user_auth_cache', 'user_auth_row_cache', 'sessions'] as $table) {
            $logins[$table] = $this->column("SELECT user_id FROM $table WHERE user_id IN (42, 43) ORDER BY user_id");
        }

        return $logins;
    }

    private function openLogins(): void
    {
        $this->db->exec("INSERT INTO user_auth_row_cache (user_id, class, hash, total_rows) VALUES (42, 'c', 'h', 1), (43, 'c', 'h', 1);
            INSERT INTO sessions (id, remote_addr, access, data, user_id, user_agent, start_time) VALUES ('s42', '', 1, '', 42, '', NOW()), ('s43', '', 1, '', 43, '', NOW())");
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>, list<string>}> submitted, set by a plugin, login kinds that end */
    public static function endedLogins(): iterable
    {
        $all = ['user_auth_cache', 'user_auth_row_cache', 'sessions'];
        yield 'an ordinary save' => [[], [], []];
        yield 'disabled' => [['enabled' => false], [], $all];
        yield 'locked' => [['locked' => true], [], $all];
        yield 'must change the password' => [['must_change_password' => true], [], $all];
        yield 'disabled by a plugin' => [[], ['enabled' => ''], $all];
        yield 'reset by a plugin' => [[], ['must_change_password' => 'on'], $all];
        yield 'new password' => [['password' => self::STRONG, 'password_confirm' => self::STRONG], [], ['user_auth_cache']];
        yield 'refused password' => [['enabled' => false, 'password' => 'weak', 'password_confirm' => 'weak'], [], []];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $plugin
     * @param list<string> $ended
     */
    #[DataProvider('endedLogins')]
    public function testASaveEndsTheLoginsOfAnAccountThatMayNoLongerUseThem(array $data, array $plugin, array $ended): void
    {
        $this->openLogins();
        $this->setting('identityprobe_changes', json_encode($plugin, JSON_THROW_ON_ERROR));
        self::assertSame(($data['password'] ?? '') === 'weak' ? 'rejected' : 'ok', $this->save(42, $data)['status']);
        $expected = array_fill_keys(['user_auth_cache', 'user_auth_row_cache', 'sessions'], ['42', '43']);
        foreach ($ended as $table) {
            $expected[$table] = ['43'];
        }
        self::assertSame($expected, $this->logins());
    }

    public function testASaveTheDatabaseRefusesEndsNoLogin(): void
    {
        $this->openLogins();
        $before = $this->logins();
        $revision = $this->revision(42);
        $this->db->exec("CREATE TRIGGER refuse_save BEFORE UPDATE ON user_auth FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'");
        foreach ([['enabled' => false], ['password' => self::STRONG, 'password_confirm' => self::STRONG], ['must_change_password' => true]] as $data) {
            $answer = $this->ask('save_general', ['id' => 42, 'expected_revision' => $revision, 'data' => $data + [
                'username' => 'alice', 'realm' => 0, 'password' => '', 'password_confirm' => '', 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
            ]]);
            self::assertSame('failed', $answer['status']);
            self::assertSame($before, $this->logins());
        }
    }

    public function testDisablingASelectionEndsItsLogins(): void
    {
        $this->openLogins();
        self::assertSame('ok', $this->applyTo('disable', [42])['status']);
        self::assertSame(array_fill_keys(['user_auth_cache', 'user_auth_row_cache', 'sessions'], ['43']), $this->logins());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function passwordTargets(): iterable
    {
        yield 'own password' => [7, true];
        yield 'password of another account' => [42, false];
    }

    #[DataProvider('passwordTargets')]
    public function testTheAdministratorKeepsTheSessionTheyWorkIn(int $target, bool $rebound): void
    {
        $path = self::$directory . '/sessions-' . $target;
        mkdir($path, 0700);
        $id = str_repeat('a', 32);
        $binding = str_repeat('b', 64);
        file_put_contents($path . '/sess_' . $id, 'sess_user_id|i:7;sess_user_credential|s:64:"' . $binding . '";');
        $row = $this->record($target);
        $answer = $this->ask('save_general', ['id' => $target, 'expected_revision' => $this->revision($target), 'data' => [
            'username' => $row['username'], 'realm' => 0, 'password' => self::STRONG, 'password_confirm' => self::STRONG, 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
        ]], 7, ['session_id' => $id, 'session_path' => $path]);

        self::assertSame('ok', $answer['status']);
        $session = (string) file_get_contents($path . '/sess_' . $id);
        self::assertStringContainsString('sess_user_id|i:7;', $session);
        self::assertSame(1, preg_match('/sess_user_credential\|s:64:"([a-f0-9]{64})"/', $session, $match));
        self::assertSame($rebound, $match[1] !== $binding);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function protectedAccounts(): iterable
    {
        yield 'delete the primary administrator' => ['delete', 1, 'primary administrator'];
        yield 'delete the acting account' => ['delete', 7, 'current login'];
        yield 'disable the primary administrator' => ['disable', 1, 'primary administrator'];
        yield 'disable the acting account' => ['disable', 7, 'current login'];
        yield 'overwrite the primary administrator' => ['batch-copy', 1, 'primary administrator'];
        yield 'overwrite the acting account' => ['batch-copy', 7, 'current login'];
        yield 'delete the guest account' => ['delete', 3, 'template or guest'];
        yield 'delete the template account' => ['delete', 43, 'template or guest'];
    }

    /** A protected account stays as it is and is named, and the rest of the selection is changed. On its own it is refused. */
    #[DataProvider('protectedAccounts')]
    public function testABulkActionSparesProtectedAccounts(string $operation, int $protected, string $reason): void
    {
        $this->setting('user_template', $operation === 'delete' ? '43' : '0');
        $this->db->exec("UPDATE user_auth SET show_tree = '' WHERE id = 43");
        $options = ['options' => ['template_user' => 43]];
        $before = $this->state();
        $refused = $this->applyTo($operation, [$protected], $options);
        self::assertSame('rejected', $refused['status']);
        self::assertStringContainsString($reason, $refused['message']);
        self::assertSame($before, $this->state());

        $kept = $this->record($protected);
        $answer = $this->applyTo($operation, [$protected, 42], $options);
        self::assertSame(['ok', [['id' => $protected, 'name' => $kept['username'], 'message' => $refused['message']]]], [$answer['status'], $answer['skipped']]);
        self::assertSame($kept, $this->record($protected));
        $changed = $this->record(42);
        self::assertSame(['delete' => null, 'disable' => '', 'batch-copy' => ''][$operation], $changed[$operation === 'disable' ? 'enabled' : 'show_tree'] ?? null);
    }

    public function testABulkActionChangesOrdinaryAccounts(): void
    {
        self::assertSame('ok', $this->applyTo('disable', [42])['status']);
        self::assertSame(['', 'on'], [$this->record(42)['enabled'], $this->record(43)['enabled']]);
        $this->assertReset([42]);
        self::assertSame('ok', $this->applyTo('enable', [42])['status']);
        self::assertSame('on', $this->record(42)['enabled']);

        $this->db->exec("UPDATE user_auth SET show_tree = '' WHERE id = 43");
        self::assertSame('ok', $this->applyTo('batch-copy', [42], ['options' => ['template_user' => 43]])['status']);
        self::assertSame(['alice', ''], [$this->record(42)['username'], $this->record(42)['show_tree']]);

        self::assertSame('ok', $this->applyTo('delete', [42])['status']);
        self::assertSame([], $this->record(42));
        self::assertSame(['42'], $this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"));
    }

    public function testABatchCopyNeedsALocalTemplate(): void
    {
        $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id = 43');
        $before = $this->state();
        foreach ([43, 999, 0] as $template) {
            $answer = $this->applyTo('batch-copy', [42], ['options' => ['template_user' => $template]]);
            self::assertSame(['rejected', 'template_user'], [$answer['status'], $answer['field']]);
        }
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string, int}> kind, stored type (0 is a membership) */
    public static function kinds(): iterable
    {
        yield 'groups' => ['groups', 0];
        yield 'graphs' => ['graphs', 1];
        yield 'trees' => ['trees', 2];
        yield 'devices' => ['devices', 3];
        yield 'templates' => ['templates', 4];
    }

    #[DataProvider('kinds')]
    public function testAPermissionChangeWritesOneTypeAndResetsOnlyThatUser(string $kind, int $type): void
    {
        $rows = $type === 0
            ? "SELECT CONCAT(user_id, ':', group_id) FROM user_auth_group_members ORDER BY user_id, group_id"
            : "SELECT CONCAT(user_id, ':', item_id, ':', type) FROM user_auth_perms ORDER BY user_id, item_id, type";
        $before = $this->column($rows);
        [$add, $remove] = $type === 0 ? [6, 5] : [10, 9];
        $added = '42:' . $add . ($type === 0 ? '' : ':' . $type);
        $removed = '42:' . $remove . ($type === 0 ? '' : ':' . $type);

        self::assertSame('ok', $this->change('change_permissions', 42, ['perm_kind' => $kind, 'operation' => 'add', 'item_ids' => [$add]])['status']);
        self::assertSame([$added], array_values(array_diff($this->column($rows), $before)));
        $this->assertReset([42]);
        self::assertSame('ok', $this->change('change_permissions', 42, ['perm_kind' => $kind, 'operation' => 'remove', 'item_ids' => [$remove]])['status']);
        $expected = array_values(array_diff([...$before, $added], [$removed]));
        self::assertEqualsCanonicalizing($expected, $this->column($rows));
        $this->assertReset([42]);
    }

    public function testRemovingAnAbsentPermissionResetsNobody(): void
    {
        self::assertSame('ok', $this->change('change_permissions', 42, ['perm_kind' => 'graphs', 'operation' => 'remove', 'item_ids' => [999]])['status']);
        $this->assertReset([]);
    }

    /** A group created later with that id would otherwise give the user its access. */
    public function testAMissingGroupStopsTheWholeMembershipChange(): void
    {
        $before = $this->state();
        foreach ([[999], [6, 999]] as $groups) {
            $this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => $groups]);
            self::assertSame($before, $this->state());
        }
    }

    public function testRemovingAMembershipOfAMissingGroupClearsTheRow(): void
    {
        $this->db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (999, 42)');
        self::assertSame('ok', $this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'remove', 'item_ids' => [999]])['status']);
        self::assertSame(['5'], $this->column('SELECT group_id FROM user_auth_group_members WHERE user_id = 42'));
        $this->assertReset([42]);
    }

    public function testAPolicyChangeResetsTheUser(): void
    {
        foreach (['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'] as $column) {
            self::assertSame('ok', $this->change('update_policy', 42, ['policy_column' => $column, 'policy_value' => 2])['status']);
            self::assertSame(['2', '1'], [$this->record(42)[$column], $this->record(43)[$column]]);
        }
        $this->assertReset([42]);
        self::assertSame('rejected', $this->change('update_policy', 42, ['policy_column' => 'realm', 'policy_value' => 2])['status']);
    }

    public function testRealmsAreReplacedAndTheActingAccountKeepsUserManagement(): void
    {
        self::assertSame('ok', $this->change('save_realms', 42, ['realm_ids' => [8, 12]])['status']);
        self::assertSame(['8', '12'], $this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 42 ORDER BY realm_id'));
        self::assertSame(['7'], $this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 43'));
        self::assertSame('100', $this->record(43)['reset_perms']);
        self::assertNotSame('100', $this->record(42)['reset_perms']);

        $checked = [];
        foreach ($this->ask('find', ['id' => 42, 'tab' => 'realms'])['realm_sections'] as $section) {
            foreach ($section['items'] as $item) {
                if ($item['checked']) {
                    $checked[] = $item['id'];
                }
            }
        }
        sort($checked);
        self::assertSame([8, 12], array_values(array_unique($checked)));

        self::assertSame('rejected', $this->change('save_realms', 7, ['realm_ids' => [8]])['status']);
        self::assertSame(['1', '8'], $this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 7 ORDER BY realm_id'));
    }

    public function testInvalidSettingsAreReportedAndNotStored(): void
    {
        $answer = $this->change('save_settings', 42, ['settings' => ['default_view_mode' => 'not-a-number']]);
        self::assertSame('rejected', $answer['status']);
        self::assertSame([], $this->column("SELECT value FROM settings_user WHERE user_id = 42 AND name = 'default_view_mode'"));

        self::assertSame('ok', $this->change('save_settings', 42, ['settings' => ['default_view_mode' => '2']])['status']);
        self::assertSame(['2'], $this->column("SELECT value FROM settings_user WHERE user_id = 42 AND name = 'default_view_mode'"));
    }

    /** @return array<string, array<string, mixed>> one valid payload for every change of one user */
    private static function changes(): array
    {
        return [
            'save_general' => ['data' => ['username' => 'renamed', 'realm' => 0, 'enabled' => true, 'password_change' => true, 'login_opts' => 1]],
            'save_realms' => ['realm_ids' => [8, 12]],
            'save_settings' => ['settings' => ['default_view_mode' => '2']],
            'update_policy' => ['policy_column' => 'policy_trees', 'policy_value' => 2],
            'change_permissions' => ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => [6]],
        ];
    }

    public function testAMissingUserIsNotFoundByAnyChange(): void
    {
        $before = $this->state();
        foreach (self::changes() as $action => $payload) {
            self::assertSame('not_found', $this->ask($action, ['id' => 99, 'expected_revision' => str_repeat('a', 64)] + $payload)['status'], $action);
        }
        self::assertSame('not_found', $this->ask('apply', ['operation' => 'enable', 'revisions' => [99 => str_repeat('a', 64)]])['status']);
        self::assertSame($before, $this->state());
    }

    public function testOnlyADirectUserManagerMayAsk(): void
    {
        $before = $this->state();
        $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 7 AND realm_id = 1;
            INSERT INTO user_auth_group_members (group_id, user_id) VALUES (6, 7); INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (6, 1)');
        self::assertSame('failed', $this->ask('find', ['id' => 42])['status'], 'a group does not grant User Management');
        $this->db->exec("DELETE FROM user_auth_group_members WHERE user_id = 7; DELETE FROM user_auth_group_realm WHERE group_id = 6;
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (7, 1); UPDATE user_auth SET locked = 'on' WHERE id = 7");
        self::assertSame('failed', $this->ask('find', ['id' => 42])['status'], 'a locked account');
        $this->db->exec("UPDATE user_auth SET locked = '' WHERE id = 7");
        self::assertSame('ok', $this->ask('find', ['id' => 42])['status']);
        self::assertSame($before, $this->state());
    }

    /** A plugin refuses a save by raising an error field, as the old page allowed. */
    public function testAPluginCanRefuseASave(): void
    {
        $this->setting('identityprobe_refuses', 'on');
        $before = $this->state();
        self::assertSame('rejected', $this->save(42, ['full_name' => 'Alice Renamed'])['status']);
        self::assertSame($before, $this->state());
    }

    public function testARefusedMembershipChangeIsNotReportedAsDone(): void
    {
        $before = $this->state();
        self::assertSame('failed', $this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => [6, 999]])['status']);
        self::assertSame($before, $this->state());
    }

    public function testAnAccountSavedWithoutARealmKeepsTheStoredOne(): void
    {
        $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id IN (42, 43)');
        $data = ['username' => 'alice', 'password' => self::STRONG, 'password_confirm' => self::STRONG, 'enabled' => true, 'password_change' => true, 'login_opts' => 1];
        self::assertSame('ok', $this->change('save_general', 42, ['data' => $data])['status']);
        self::assertSame('3', $this->record(42)['realm']);
        $answer = $this->change('save_general', 42, ['data' => ['username' => 'bob'] + $data]);
        self::assertSame(['rejected', 'username'], [$answer['status'], $answer['field']]);
    }

    public function testTheFormOfANewUserOffersTheDefaultsOfAnAccount(): void
    {
        $before = $this->state();
        $new = $this->ask('find', ['id' => 0, 'tab' => 'realms']);
        $stored = $this->ask('find', ['id' => 42]);
        self::assertSame(array_keys($stored), array_keys($new), 'the page reads the same answer for both');
        self::assertSame($stored['auth_realms'], $new['auth_realms']);
        self::assertSame(['general', '', '', 0, [], []], [$new['current_tab'], $new['username'], $new['revision'], $new['realm'], $new['realm_sections'], $new['setting_sections']]);
        self::assertSame([true, false, false, false], [$new['enabled'], $new['locked'], $new['has_password'], $new['must_change_password']]);
        self::assertSame('not_found', $this->ask('find', ['id' => 99])['status']);
        self::assertSame($before, $this->state());

        $data = ['username' => 'carol', 'password' => self::STRONG, 'password_confirm' => self::STRONG] + $new;
        $saved = $this->ask('save_general', ['id' => 0, 'data' => $data])['saved_id'];
        self::assertSame(['carol', '0', 'on', 'on', 'on', '1'], array_map(fn(string $column): ?string => $this->record($saved)[$column], ['username', 'realm', 'enabled', 'password_change', 'graph_settings', 'login_opts']));
    }

    public function testARefusedAccountFormNamesItsFieldAndStoresNothing(): void
    {
        $before = $this->state();
        foreach ([
            [42, 'password_change', ['must_change_password' => true, 'password_change' => false]],
            [42, 'login_opts', ['login_opts' => 4]],
            [7, 'enabled', ['enabled' => false]],
        ] as [$id, $field, $data]) {
            $answer = $this->save($id, ['full_name' => 'Renamed'] + $data);
            self::assertSame(['rejected', $field], [$answer['status'], $answer['field']]);
        }
        self::assertSame($before, $this->state());
        self::assertSame([], $this->column('SELECT hook FROM probe_hooks'));
    }

    /** A save of something else must not end the lock, which too many failed logins may have set. */
    public function testTheLockOfThePrimaryAdministratorStaysUntilItIsCleared(): void
    {
        $lock = fn(int $id): array => [$this->record($id)['locked'], $this->record($id)['failed_attempts']];
        $this->db->exec("UPDATE user_auth SET locked = 'on', failed_attempts = 5 WHERE id = 1");
        self::assertSame('ok', $this->save(1, ['full_name' => 'Renamed', 'locked' => true])['status']);
        self::assertSame(['on', '5'], $lock(1));
        self::assertSame('ok', $this->save(1, ['locked' => false])['status']);
        self::assertSame(['', '0'], $lock(1));

        // Nobody sets one for it, or for the own account.
        foreach ([1, 7] as $id) {
            self::assertSame('ok', $this->save($id, ['locked' => true])['status']);
            self::assertSame(['', '0'], $lock($id));
        }
    }

    public function testASelectionOrOperationThatIsNoneIsRefused(): void
    {
        $revision = $this->revision(42);
        $before = $this->state();
        foreach ([['42'], [42, 0], [[42]]] as $ids) {
            self::assertSame(['rejected', 'Invalid User selection.'], array_slice(array_values($this->ask('select', ['operation' => 'delete', 'ids' => $ids])), 0, 2));
        }
        self::assertSame('not_found', $this->ask('select', ['operation' => 'delete', 'ids' => [42, 99]])['status']);
        foreach ([['x' => $revision], [42 => $revision, 0 => $revision], [42 => null]] as $revisions) {
            self::assertSame(['rejected', 'Invalid User selection.'], array_slice(array_values($this->ask('apply', ['operation' => 'delete', 'revisions' => $revisions])), 0, 2));
        }
        self::assertSame('Select a single User to copy.', $this->ask('apply', ['operation' => 'copy', 'revisions' => []])['message']);
        self::assertSame('Unsupported User operation.', $this->ask('apply', ['operation' => 'remove', 'revisions' => [42 => $revision]])['message']);
        self::assertSame($before, $this->state());
    }

    public function testACopyNeedsAValidNameAndRealmOfItsOwn(): void
    {
        $before = $this->state();
        foreach ([
            ['new_username', ['new_username' => ' ']],
            ['new_username', ['new_username' => 'carol<b>']],
            ['new_username', ['new_username' => str_repeat('a', 51)]],
            ['new_username', ['new_username' => 'bob']],
            ['new_fullname', ['new_fullname' => str_repeat('é', 101)]],
            ['new_realm', ['new_realm' => 1002]],
        ] as [$field, $options]) {
            $answer = $this->applyTo('copy', [42], ['options' => $options + ['new_username' => 'carol', 'new_fullname' => 'Carol', 'new_realm' => 0]]);
            self::assertSame(['rejected', $field], [$answer['status'], $answer['field']]);
        }
        self::assertSame($before, $this->state());

        $options = ['new_username' => 'bob', 'new_fullname' => str_repeat('é', 100), 'new_realm' => 3];
        self::assertSame('ok', $this->applyTo('copy', [42], ['options' => $options])['status']);
        self::assertSame([str_repeat('é', 100)], $this->column("SELECT full_name FROM user_auth WHERE username = 'bob' AND realm = 3"));
    }

    public function testAPolicyThatTheDatabaseRefusesIsNotReportedAsSaved(): void
    {
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER refuse_policy BEFORE UPDATE ON user_auth FOR EACH ROW
            IF NEW.policy_trees = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        self::assertSame(['status' => 'failed'], $this->change('update_policy', 42, ['policy_column' => 'policy_trees', 'policy_value' => 2]));
        self::assertSame($before, $this->state());
    }

    /** The fonts of a user or group stay editable; the old form drew them with the font method. */
    public function testFontNamesAreOffered(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '0')");
        $names = [];
        foreach ($this->ask('find', ['id' => 42, 'tab' => 'settings'])['setting_sections'] as $section) {
            $names = [...$names, ...array_column($section['fields'], 'name')];
        }
        self::assertSame(['title_font', 'legend_font', 'axis_font', 'unit_font'], array_values(array_intersect($names, ['title_font', 'legend_font', 'axis_font', 'unit_font'])));
        self::assertSame('ok', $this->change('save_settings', 42, ['settings' => ['title_font' => '', 'title_size' => '10']])['status']);
        $refused = $this->change('save_settings', 42, ['settings' => ['title_font' => "bad\\font'name"]]);
        self::assertSame('rejected', $refused['status']);
    }

    /** Plugins hear of a copy once it is committed too: it counts as done, and only a copy the database refused does not. */
    public function testAListenerThatFailsAfterACopyLeavesItDone(): void
    {
        $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('identityprobe', 'copy_user', 'setup.php', 'identityprobe_copied', 1);
            REPLACE INTO settings (name, value) VALUES ('identityprobe_breaks', 'on');
            INSERT INTO user_auth (id, username, password, realm, enabled) VALUES (50, 'template', '', 0, 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (50, 9)");
        $realms = fn(): array => $this->column('SELECT CONCAT(user_id, ":", realm_id) FROM user_auth_realm WHERE user_id IN (42, 43) ORDER BY user_id, realm_id');

        self::assertSame('ok', $this->applyTo('batch-copy', [42, 43], ['options' => ['template_user' => 50]])['status']);
        self::assertSame(['42:9', '43:9'], $realms());
        self::assertSame(['42', '43'], $this->column("SELECT value FROM probe_hooks WHERE hook = 'copied'"));

        self::assertSame('ok', $this->applyTo('copy', [50], ['options' => ['new_username' => 'carol', 'new_fullname' => 'Carol', 'new_realm' => 0]])['status']);
        self::assertSame(['9'], $this->column("SELECT realm_id FROM user_auth_realm JOIN user_auth ON user_auth.id = user_id WHERE username = 'carol'"));

        $this->db->exec("UPDATE user_auth_realm SET realm_id = 8 WHERE user_id = 50;
            CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_realm FOR EACH ROW
            IF NEW.user_id = 43 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        $answer = $this->applyTo('batch-copy', [42, 43], ['options' => ['template_user' => 50]]);
        self::assertSame(['failed', [42]], [$answer['status'], $answer['changed']]);
        self::assertSame(['42:8', '43:9'], $realms());
    }

    /** Another session's change of the same account is no sign that a refused copy was stored. */
    public function testARefusedCopyIsNotTakenForDoneWhenTheAccountChangesMeanwhile(): void
    {
        $this->db->exec("INSERT INTO user_auth (id, username, password, realm, enabled) VALUES (50, 'template', '', 0, 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (50, 9);
            CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_realm FOR EACH ROW
            IF NEW.user_id = 43 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        $payload = ['operation' => 'batch-copy', 'revisions' => [43 => $this->revision(43)], 'options' => ['template_user' => 50]];
        self::assertInstanceOf(\PDO::class, self::$administrator);
        $this->db->beginTransaction();
        $this->db->exec('UPDATE user_auth SET reset_perms = 105 WHERE id = 43');
        $output = self::runIntoLock(
            new ApplicationWorker(self::$candidate, self::WORKER),
            ['actor' => 7, 'action' => 'apply', 'database' => 'main', 'payload' => $payload],
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema],
            self::$administrator,
            $this->schema,
            '%FOR UPDATE%',
            $this->db->commit(...),
        );

        self::assertStringContainsString('"status":"failed"', $output);
        self::assertSame(['7'], $this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 43'));
    }

    public function testTheGraphListExplainsWhatGivesAccess(): void
    {
        $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (9, 0, 0, 0, ''), (10, 0, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, title, title_cache) VALUES (9, 9, 'Alpha', 'Alpha'), (10, 10, 'Beta', 'Beta');
            DELETE FROM user_auth_group_members WHERE user_id = 42;
            UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = 42;
            REPLACE INTO settings (name, value) VALUES ('graph_auth_method', '1')");
        $items = $this->permissionTab(42, 'permsg')['permission_items'];
        self::assertSame(['Granted', 'Restricted'], array_column($items, 'effective'));
        self::assertStringStartsWith('Granted By: Graph:(User)', $items[0]['reason']);
        self::assertSame([], $this->permissionTab(42, 'permsg', ['filter' => 'no such graph'])['permission_items']);

        require_once __DIR__ . '/../../bin/worker-graph-access.php';
        self::assertSame(['effective' => 'Unknown', 'reason' => ''], \Kadupul\LegacyWorker\graph_access_text('Unknown'));
    }
}
