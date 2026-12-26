<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ConcurrentWorker.php';
require_once __DIR__ . '/IdentityWorkerCandidate.php';

use PHPUnit\Framework\TestCase;

/** The rules of User Management, asserted on the worker that applies them. */
abstract class UserAdminWorkerNativeFixture extends TestCase
{
    use IdentityWorkerCandidate;

    use ConcurrentWorker;

    protected const string WORKER = 'bin/legacy-user-admin.php';

    protected const string MARKER = 'KADUPUL_USER_ADMIN_RESULT';

    protected const string SCHEMA = 'kadupul_user_admin_';

    protected const string TABLE = 'user_auth';

    protected const string STRONG = 'Str0ng-pass';

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function save(int $id, array $data): array
    {
        $row = $this->record($id);

        return $this->change('save_general', $id, ['data' => $data + [
            'username' => $row['username'] ?? 'created', 'full_name' => $row['full_name'] ?? '', 'email_address' => '', 'realm' => (int) ($row['realm'] ?? 0),
            'password' => '', 'password_confirm' => '', 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
        ]]);
    }

    /** @return array<string, mixed> */
    protected function savePassword(int $id, string $password, ?int $realm = null): array
    {
        return $this->save($id, ['password' => $password, 'password_confirm' => $password] + ($realm === null ? [] : ['realm' => $realm]));
    }

    protected function setting(string $name, string $value): void
    {
        $this->db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
    }

    protected static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    /** @return array<string, list<string>> accounts that still hold a login of each kind */
    protected function logins(): array
    {
        $logins = [];
        foreach (['user_auth_cache', 'user_auth_row_cache', 'sessions'] as $table) {
            $logins[$table] = $this->column("SELECT user_id FROM $table WHERE user_id IN (42, 43) ORDER BY user_id");
        }

        return $logins;
    }

    protected function openLogins(): void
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

    /** @return iterable<string, array{int, bool}> */
    public static function passwordTargets(): iterable
    {
        yield 'own password' => [7, true];
        yield 'password of another account' => [42, false];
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

    /** @return iterable<string, array{string, int}> kind, stored type (0 is a membership) */
    public static function kinds(): iterable
    {
        yield 'groups' => ['groups', 0];
        yield 'graphs' => ['graphs', 1];
        yield 'trees' => ['trees', 2];
        yield 'devices' => ['devices', 3];
        yield 'templates' => ['templates', 4];
    }

    /** @return array<string, array<string, mixed>> one valid payload for every change of one user */
    protected static function changes(): array
    {
        return [
            'save_general' => ['data' => ['username' => 'renamed', 'realm' => 0, 'enabled' => true, 'password_change' => true, 'login_opts' => 1]],
            'save_realms' => ['realm_ids' => [8, 12]],
            'save_settings' => ['settings' => ['default_view_mode' => '2']],
            'update_policy' => ['policy_column' => 'policy_trees', 'policy_value' => 2],
            'change_permissions' => ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => [6]],
        ];
    }
}

pest()->extend(UserAdminWorkerNativeFixture::class);

registerIdentityWorkerCandidate(UserAdminWorkerNativeFixture::class);

dataset('ended logins', UserAdminWorkerNativeFixture::endedLogins(...));

dataset('password targets', UserAdminWorkerNativeFixture::passwordTargets(...));

dataset('protected accounts', UserAdminWorkerNativeFixture::protectedAccounts(...));

dataset('kinds', UserAdminWorkerNativeFixture::kinds(...));

test('a password must meet the rules', function (): void {
    $before = $this->state();
    foreach (['Ab1', 'Abcdefghij', 'abcdefgh1'] as $password) {
        $answer = $this->savePassword(42, $password);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', 'password'], $password);
    }
    $mismatch = $this->save(42, ['password' => self::STRONG, 'password_confirm' => self::STRONG . 'x']);
    expect([$mismatch['status'], $mismatch['field']])->toBe(['rejected', 'password_confirm']);
    expect($this->state())->toBe($before);

    expect($this->savePassword(42, self::STRONG)['status'])->toBe('ok');
    expect(password_verify(self::STRONG, (string) $this->record(42)['password']))->toBeTrue();
});

test('a blank password keeps the stored one', function (): void {
    $stored = $this->record(42)['password'];
    expect($this->save(42, ['full_name' => 'Alice Renamed'])['status'])->toBe('ok');
    expect([$this->record(42)['password'], $this->record(42)['full_name']])->toBe([$stored, 'Alice Renamed']);
});

test('an earlier password is refused and the replaced one is remembered', function (): void {
    $this->setting('secpass_history', '2');
    $older = self::hash('Older1pass');
    $this->db->prepare('UPDATE user_auth SET password_history = ? WHERE id = 42')->execute([self::hash('Oldest1pass') . '|' . $older]);
    $current = (string) $this->record(42)['password'];
    foreach (['on', ''] as $enabled) {
        $this->db->exec("UPDATE user_auth SET enabled = '" . $enabled . "' WHERE id = 42");
        foreach ([self::OLD_PASSWORD, 'Older1pass'] as $password) {
            $answer = $this->savePassword(42, $password);
            expect([$answer['status'], $answer['field']])->toBe(['rejected', 'password'], $password);
        }
    }
    expect($this->record(42)['password'])->toBe($current);

    expect($this->savePassword(42, self::STRONG)['status'])->toBe('ok');
    expect($this->record(42)['password_history'])->toBe($older . '|' . $current);
});

test('only the local realm holds a password to the rules', function (): void {
    expect($this->savePassword(42, 'short', 3)['status'])->toBe('ok');
    expect($this->record(42)['realm'])->toBe('3');

    // The weak password cannot be carried into the Local realm, or be set there.
    foreach (['', 'short'] as $password) {
        $answer = $this->savePassword(42, $password, 0);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', 'password'], $password);
        expect($this->record(42)['realm'])->toBe('3');
    }

    expect($this->savePassword(42, self::STRONG, 0)['status'])->toBe('ok');
    expect($this->record(42)['realm'])->toBe('0');
    expect(password_verify(self::STRONG, (string) $this->record(42)['password']))->toBeTrue();
});

test('a template account stays in the local realm and its rules', function (): void {
    $answer = $this->savePassword(3, 'short', 3);
    expect([$answer['status'], $answer['field']])->toBe(['rejected', 'password']);
    expect($this->savePassword(3, self::STRONG, 3)['status'])->toBe('ok');
    expect([$this->record(3)['realm'], $this->record(3)['enabled']])->toBe(['0', '']);
});

test('the primary administrator keeps its realm', function (): void {
    foreach ([2, 3] as $realm) {
        $this->db->exec("UPDATE user_auth SET password = '', realm = " . $realm . ' WHERE id = 1');
        expect($this->save(1, ['realm' => 0, 'full_name' => 'Renamed ' . $realm])['status'])->toBe('ok');
        expect([$this->record(1)['realm'], $this->record(1)['full_name'], $this->record(1)['enabled']])->toBe([(string) $realm, 'Renamed ' . $realm, 'on']);
    }
    expect($this->savePassword(1, 'short')['status'])->toBe('ok');
    expect($this->record(1)['realm'])->toBe('3');
});

/** The realm of a removed domain: an account may stay in it, but none may move to it. */
test('an account is saved when its realm is no longer offered', function (): void {
    $this->setting('user_template', '43');
    $this->db->exec('UPDATE user_auth SET realm = 1001 WHERE id IN (1, 42, 43)');
    $data = static fn(string $name, string $password = ''): array => ['data' => [
        'username' => $name, 'full_name' => 'Renamed', 'password' => $password, 'password_confirm' => $password, 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
    ]];
    foreach ([1, 42] as $id) {
        expect($this->change('save_general', $id, $data((string) $this->record($id)['username']))['status'])->toBe('ok');
        expect([$this->record($id)['realm'], $this->record($id)['full_name']])->toBe(['1001', 'Renamed']);
    }
    expect($this->save(42, ['realm' => 1001])['status'])->toBe('ok');

    // A template account is always local, which needs a password that meets the local rules.
    $answer = $this->change('save_general', 43, $data('bob'));
    expect([$answer['status'], $answer['field']])->toBe(['rejected', 'password']);
    expect($this->record(43)['realm'])->toBe('1001');
    expect($this->change('save_general', 43, $data('bob', self::STRONG))['status'])->toBe('ok');
    expect([$this->record(43)['realm'], $this->record(43)['full_name']])->toBe(['0', 'Renamed']);

    foreach ([[42, 1002], [0, 1001]] as [$id, $realm]) {
        $answer = $this->ask('save_general', ['id' => $id, 'expected_revision' => $id === 0 ? null : $this->revision($id)]
            + ['data' => ['realm' => $realm] + $data('another', self::STRONG)['data']]);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', 'realm']);
    }
});

test('a user name is unique within its realm', function (): void {
    $answer = $this->save(42, ['username' => 'bob']);
    expect([$answer['status'], $answer['field']])->toBe(['rejected', 'username']);
    expect($this->record(42)['username'])->toBe('alice');
    $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id = 43');
    expect($this->save(42, ['username' => 'bob'])['status'])->toBe('ok');
});

test('a save resets the user and ends remembered logins with the password', function (): void {
    expect($this->savePassword(42, self::STRONG)['status'])->toBe('ok');
    $this->assertReset([42]);
    expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'save'"))->toBe(['42']);
});

/**
 * @param array<string, mixed> $data
 * @param array<string, string> $plugin
 * @param list<string> $ended
 */
test('a save ends the logins of an account that may no longer use them', function (array $data, array $plugin, array $ended): void {
    $this->openLogins();
    $this->setting('identityprobe_changes', json_encode($plugin, JSON_THROW_ON_ERROR));
    expect($this->save(42, $data)['status'])->toBe(($data['password'] ?? '') === 'weak' ? 'rejected' : 'ok');
    $expected = array_fill_keys(['user_auth_cache', 'user_auth_row_cache', 'sessions'], ['42', '43']);
    foreach ($ended as $table) {
        $expected[$table] = ['43'];
    }
    expect($this->logins())->toBe($expected);
})->with('ended logins');

test('a save the database refuses ends no login', function (): void {
    $this->openLogins();
    $before = $this->logins();
    $revision = $this->revision(42);
    $this->db->exec("CREATE TRIGGER refuse_save BEFORE UPDATE ON user_auth FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'");
    foreach ([['enabled' => false], ['password' => self::STRONG, 'password_confirm' => self::STRONG], ['must_change_password' => true]] as $data) {
        $answer = $this->ask('save_general', ['id' => 42, 'expected_revision' => $revision, 'data' => $data + [
            'username' => 'alice', 'realm' => 0, 'password' => '', 'password_confirm' => '', 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
        ]]);
        expect($answer['status'])->toBe('failed');
        expect($this->logins())->toBe($before);
    }
});

test('disabling a selection ends its logins', function (): void {
    $this->openLogins();
    expect($this->applyTo('disable', [42])['status'])->toBe('ok');
    expect($this->logins())->toBe(array_fill_keys(['user_auth_cache', 'user_auth_row_cache', 'sessions'], ['43']));
});

test('the administrator keeps the session they work in', function (int $target, bool $rebound): void {
    $path = self::$directory . '/sessions-' . $target;
    mkdir($path, 0700);
    $id = str_repeat('a', 32);
    $binding = str_repeat('b', 64);
    file_put_contents($path . '/sess_' . $id, 'sess_user_id|i:7;sess_user_credential|s:64:"' . $binding . '";');
    $row = $this->record($target);
    $answer = $this->ask('save_general', ['id' => $target, 'expected_revision' => $this->revision($target), 'data' => [
        'username' => $row['username'], 'realm' => 0, 'password' => self::STRONG, 'password_confirm' => self::STRONG, 'enabled' => true, 'password_change' => true, 'login_opts' => 1,
    ]], 7, ['session_id' => $id, 'session_path' => $path]);

    expect($answer['status'])->toBe('ok');
    $session = (string) file_get_contents($path . '/sess_' . $id);
    expect($session)->toContain('sess_user_id|i:7;');
    expect(preg_match('/sess_user_credential\|s:64:"([a-f0-9]{64})"/', $session, $match))->toBe(1);
    expect($match[1] !== $binding)->toBe($rebound);
})->with('password targets');

/** A protected account stays as it is and is named, and the rest of the selection is changed. On its own it is refused. */
test('a bulk action spares protected accounts', function (string $operation, int $protected, string $reason): void {
    $this->setting('user_template', $operation === 'delete' ? '43' : '0');
    $this->db->exec("UPDATE user_auth SET show_tree = '' WHERE id = 43");
    $options = ['options' => ['template_user' => 43]];
    $before = $this->state();
    $refused = $this->applyTo($operation, [$protected], $options);
    expect($refused['status'])->toBe('rejected');
    expect($refused['message'])->toContain($reason);
    expect($this->state())->toBe($before);

    $kept = $this->record($protected);
    $answer = $this->applyTo($operation, [$protected, 42], $options);
    expect([$answer['status'], $answer['skipped']])->toBe(['ok', [['id' => $protected, 'name' => $kept['username'], 'message' => $refused['message']]]]);
    expect($this->record($protected))->toBe($kept);
    $changed = $this->record(42);
    expect($changed[$operation === 'disable' ? 'enabled' : 'show_tree'] ?? null)->toBe(['delete' => null, 'disable' => '', 'batch-copy' => ''][$operation]);
})->with('protected accounts');

test('a bulk action changes ordinary accounts', function (): void {
    expect($this->applyTo('disable', [42])['status'])->toBe('ok');
    expect([$this->record(42)['enabled'], $this->record(43)['enabled']])->toBe(['', 'on']);
    $this->assertReset([42]);
    expect($this->applyTo('enable', [42])['status'])->toBe('ok');
    expect($this->record(42)['enabled'])->toBe('on');

    $this->db->exec("UPDATE user_auth SET show_tree = '' WHERE id = 43");
    expect($this->applyTo('batch-copy', [42], ['options' => ['template_user' => 43]])['status'])->toBe('ok');
    expect([$this->record(42)['username'], $this->record(42)['show_tree']])->toBe(['alice', '']);

    expect($this->applyTo('delete', [42])['status'])->toBe('ok');
    expect($this->record(42))->toBe([]);
    expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"))->toBe(['42']);
});

test('a batch copy needs a local template', function (): void {
    $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id = 43');
    $before = $this->state();
    foreach ([43, 999, 0] as $template) {
        $answer = $this->applyTo('batch-copy', [42], ['options' => ['template_user' => $template]]);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', 'template_user']);
    }
    expect($this->state())->toBe($before);
});

test('a permission change writes one type and resets only that user', function (string $kind, int $type): void {
    $rows = $type === 0
        ? "SELECT CONCAT(user_id, ':', group_id) FROM user_auth_group_members ORDER BY user_id, group_id"
        : "SELECT CONCAT(user_id, ':', item_id, ':', type) FROM user_auth_perms ORDER BY user_id, item_id, type";
    $before = $this->column($rows);
    [$add, $remove] = $type === 0 ? [6, 5] : [10, 9];
    $added = '42:' . $add . ($type === 0 ? '' : ':' . $type);
    $removed = '42:' . $remove . ($type === 0 ? '' : ':' . $type);

    expect($this->change('change_permissions', 42, ['perm_kind' => $kind, 'operation' => 'add', 'item_ids' => [$add]])['status'])->toBe('ok');
    expect(array_values(array_diff($this->column($rows), $before)))->toBe([$added]);
    $this->assertReset([42]);
    expect($this->change('change_permissions', 42, ['perm_kind' => $kind, 'operation' => 'remove', 'item_ids' => [$remove]])['status'])->toBe('ok');
    $expected = array_values(array_diff([...$before, $added], [$removed]));
    self::assertEqualsCanonicalizing($expected, $this->column($rows));
    $this->assertReset([42]);
})->with('kinds');

test('removing an absent permission resets nobody', function (): void {
    expect($this->change('change_permissions', 42, ['perm_kind' => 'graphs', 'operation' => 'remove', 'item_ids' => [999]])['status'])->toBe('ok');
    $this->assertReset([]);
});

/** A group created later with that id would otherwise give the user its access. */
test('a missing group stops the whole membership change', function (): void {
    $before = $this->state();
    foreach ([[999], [6, 999]] as $groups) {
        $this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => $groups]);
        expect($this->state())->toBe($before);
    }
});

test('removing a membership of a missing group clears the row', function (): void {
    $this->db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (999, 42)');
    expect($this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'remove', 'item_ids' => [999]])['status'])->toBe('ok');
    expect($this->column('SELECT group_id FROM user_auth_group_members WHERE user_id = 42'))->toBe(['5']);
    $this->assertReset([42]);
});

test('a policy change resets the user', function (): void {
    foreach (['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'] as $column) {
        expect($this->change('update_policy', 42, ['policy_column' => $column, 'policy_value' => 2])['status'])->toBe('ok');
        expect([$this->record(42)[$column], $this->record(43)[$column]])->toBe(['2', '1']);
    }
    $this->assertReset([42]);
    expect($this->change('update_policy', 42, ['policy_column' => 'realm', 'policy_value' => 2])['status'])->toBe('rejected');
});

test('realms are replaced and the acting account keeps user management', function (): void {
    expect($this->change('save_realms', 42, ['realm_ids' => [8, 12]])['status'])->toBe('ok');
    expect($this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 42 ORDER BY realm_id'))->toBe(['8', '12']);
    expect($this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 43'))->toBe(['7']);
    expect($this->record(43)['reset_perms'])->toBe('100');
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
    expect(array_values(array_unique($checked)))->toBe([8, 12]);

    expect($this->change('save_realms', 7, ['realm_ids' => [8]])['status'])->toBe('rejected');
    expect($this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 7 ORDER BY realm_id'))->toBe(['1', '8']);
});

test('invalid settings are reported and not stored', function (): void {
    $answer = $this->change('save_settings', 42, ['settings' => ['default_view_mode' => 'not-a-number']]);
    expect($answer['status'])->toBe('rejected');
    expect($this->column("SELECT value FROM settings_user WHERE user_id = 42 AND name = 'default_view_mode'"))->toBe([]);

    expect($this->change('save_settings', 42, ['settings' => ['default_view_mode' => '2']])['status'])->toBe('ok');
    expect($this->column("SELECT value FROM settings_user WHERE user_id = 42 AND name = 'default_view_mode'"))->toBe(['2']);
});

test('a missing user is not found by any change', function (): void {
    $before = $this->state();
    foreach (self::changes() as $action => $payload) {
        expect($this->ask($action, ['id' => 99, 'expected_revision' => str_repeat('a', 64)] + $payload)['status'])->toBe('not_found', $action);
    }
    expect($this->ask('apply', ['operation' => 'enable', 'revisions' => [99 => str_repeat('a', 64)]])['status'])->toBe('not_found');
    expect($this->state())->toBe($before);
});

test('only a direct user manager may ask', function (): void {
    $before = $this->state();
    $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 7 AND realm_id = 1;
        INSERT INTO user_auth_group_members (group_id, user_id) VALUES (6, 7); INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (6, 1)');
    expect($this->ask('find', ['id' => 42])['status'])->toBe('failed', 'a group does not grant User Management');
    $this->db->exec("DELETE FROM user_auth_group_members WHERE user_id = 7; DELETE FROM user_auth_group_realm WHERE group_id = 6;
        INSERT INTO user_auth_realm (user_id, realm_id) VALUES (7, 1); UPDATE user_auth SET locked = 'on' WHERE id = 7");
    expect($this->ask('find', ['id' => 42])['status'])->toBe('failed', 'a locked account');
    $this->db->exec("UPDATE user_auth SET locked = '' WHERE id = 7");
    expect($this->ask('find', ['id' => 42])['status'])->toBe('ok');
    expect($this->state())->toBe($before);
});

/** A plugin refuses a save by raising an error field, as the old page allowed. */
test('a plugin can refuse a save', function (): void {
    $this->setting('identityprobe_refuses', 'on');
    $before = $this->state();
    expect($this->save(42, ['full_name' => 'Alice Renamed'])['status'])->toBe('rejected');
    expect($this->state())->toBe($before);
});

test('a refused membership change is not reported as done', function (): void {
    $before = $this->state();
    expect($this->change('change_permissions', 42, ['perm_kind' => 'groups', 'operation' => 'add', 'item_ids' => [6, 999]])['status'])->toBe('failed');
    expect($this->state())->toBe($before);
});

test('an account saved without a realm keeps the stored one', function (): void {
    $this->db->exec('UPDATE user_auth SET realm = 3 WHERE id IN (42, 43)');
    $data = ['username' => 'alice', 'password' => self::STRONG, 'password_confirm' => self::STRONG, 'enabled' => true, 'password_change' => true, 'login_opts' => 1];
    expect($this->change('save_general', 42, ['data' => $data])['status'])->toBe('ok');
    expect($this->record(42)['realm'])->toBe('3');
    $answer = $this->change('save_general', 42, ['data' => ['username' => 'bob'] + $data]);
    expect([$answer['status'], $answer['field']])->toBe(['rejected', 'username']);
});

test('the form of a new user offers the defaults of an account', function (): void {
    $before = $this->state();
    $new = $this->ask('find', ['id' => 0, 'tab' => 'realms']);
    $stored = $this->ask('find', ['id' => 42]);
    expect(array_keys($new))->toBe(array_keys($stored), 'the page reads the same answer for both');
    expect($new['auth_realms'])->toBe($stored['auth_realms']);
    expect([$new['current_tab'], $new['username'], $new['revision'], $new['realm'], $new['realm_sections'], $new['setting_sections']])->toBe(['general', '', '', 0, [], []]);
    expect([$new['enabled'], $new['locked'], $new['has_password'], $new['must_change_password']])->toBe([true, false, false, false]);
    expect($this->ask('find', ['id' => 99])['status'])->toBe('not_found');
    expect($this->state())->toBe($before);

    $data = ['username' => 'carol', 'password' => self::STRONG, 'password_confirm' => self::STRONG] + $new;
    $saved = $this->ask('save_general', ['id' => 0, 'data' => $data])['saved_id'];
    expect(array_map(fn(string $column): ?string => $this->record($saved)[$column], ['username', 'realm', 'enabled', 'password_change', 'graph_settings', 'login_opts']))->toBe(['carol', '0', 'on', 'on', 'on', '1']);
});

test('a refused account form names its field and stores nothing', function (): void {
    $before = $this->state();
    foreach ([
        [42, 'password_change', ['must_change_password' => true, 'password_change' => false]],
        [42, 'login_opts', ['login_opts' => 4]],
        [7, 'enabled', ['enabled' => false]],
    ] as [$id, $field, $data]) {
        $answer = $this->save($id, ['full_name' => 'Renamed'] + $data);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', $field]);
    }
    expect($this->state())->toBe($before);
    expect($this->column('SELECT hook FROM probe_hooks'))->toBe([]);
});

/** A save of something else must not end the lock, which too many failed logins may have set. */
test('the lock of the primary administrator stays until it is cleared', function (): void {
    $lock = fn(int $id): array => [$this->record($id)['locked'], $this->record($id)['failed_attempts']];
    $this->db->exec("UPDATE user_auth SET locked = 'on', failed_attempts = 5 WHERE id = 1");
    expect($this->save(1, ['full_name' => 'Renamed', 'locked' => true])['status'])->toBe('ok');
    expect($lock(1))->toBe(['on', '5']);
    expect($this->save(1, ['locked' => false])['status'])->toBe('ok');
    expect($lock(1))->toBe(['', '0']);

    // Nobody sets one for it, or for the own account.
    foreach ([1, 7] as $id) {
        expect($this->save($id, ['locked' => true])['status'])->toBe('ok');
        expect($lock($id))->toBe(['', '0']);
    }
});

test('a selection or operation that is none is refused', function (): void {
    $revision = $this->revision(42);
    $before = $this->state();
    foreach ([['42'], [42, 0], [[42]]] as $ids) {
        expect(array_slice(array_values($this->ask('select', ['operation' => 'delete', 'ids' => $ids])), 0, 2))->toBe(['rejected', 'Invalid User selection.']);
    }
    expect($this->ask('select', ['operation' => 'delete', 'ids' => [42, 99]])['status'])->toBe('not_found');
    foreach ([['x' => $revision], [42 => $revision, 0 => $revision], [42 => null]] as $revisions) {
        expect(array_slice(array_values($this->ask('apply', ['operation' => 'delete', 'revisions' => $revisions])), 0, 2))->toBe(['rejected', 'Invalid User selection.']);
    }
    expect($this->ask('apply', ['operation' => 'copy', 'revisions' => []])['message'])->toBe('Select a single User to copy.');
    expect($this->ask('apply', ['operation' => 'remove', 'revisions' => [42 => $revision]])['message'])->toBe('Unsupported User operation.');
    expect($this->state())->toBe($before);
});

test('a copy needs a valid name and realm of its own', function (): void {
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
        expect([$answer['status'], $answer['field']])->toBe(['rejected', $field]);
    }
    expect($this->state())->toBe($before);

    $options = ['new_username' => 'bob', 'new_fullname' => str_repeat('é', 100), 'new_realm' => 3];
    expect($this->applyTo('copy', [42], ['options' => $options])['status'])->toBe('ok');
    expect($this->column("SELECT full_name FROM user_auth WHERE username = 'bob' AND realm = 3"))->toBe([str_repeat('é', 100)]);
});

test('a policy that the database refuses is not reported as saved', function (): void {
    $before = $this->state();
    $this->db->exec("CREATE TRIGGER refuse_policy BEFORE UPDATE ON user_auth FOR EACH ROW
        IF NEW.policy_trees = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
    expect($this->change('update_policy', 42, ['policy_column' => 'policy_trees', 'policy_value' => 2]))->toBe(['status' => 'failed']);
    expect($this->state())->toBe($before);
});

/** The fonts of a user or group stay editable; the old form drew them with the font method. */
test('font names are offered', function (): void {
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '0')");
    $names = [];
    foreach ($this->ask('find', ['id' => 42, 'tab' => 'settings'])['setting_sections'] as $section) {
        $names = [...$names, ...array_column($section['fields'], 'name')];
    }
    expect(array_values(array_intersect($names, ['title_font', 'legend_font', 'axis_font', 'unit_font'])))->toBe(['title_font', 'legend_font', 'axis_font', 'unit_font']);
    expect($this->change('save_settings', 42, ['settings' => ['title_font' => '', 'title_size' => '10']])['status'])->toBe('ok');
    $refused = $this->change('save_settings', 42, ['settings' => ['title_font' => "bad\\font'name"]]);
    expect($refused['status'])->toBe('rejected');
});

/** Plugins hear of a copy once it is committed too: it counts as done, and only a copy the database refused does not. */
test('a listener that fails after a copy leaves it done', function (): void {
    $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('identityprobe', 'copy_user', 'setup.php', 'identityprobe_copied', 1);
        REPLACE INTO settings (name, value) VALUES ('identityprobe_breaks', 'on');
        INSERT INTO user_auth (id, username, password, realm, enabled) VALUES (50, 'template', '', 0, 'on');
        INSERT INTO user_auth_realm (user_id, realm_id) VALUES (50, 9)");
    $realms = fn(): array => $this->column('SELECT CONCAT(user_id, ":", realm_id) FROM user_auth_realm WHERE user_id IN (42, 43) ORDER BY user_id, realm_id');

    expect($this->applyTo('batch-copy', [42, 43], ['options' => ['template_user' => 50]])['status'])->toBe('ok');
    expect($realms())->toBe(['42:9', '43:9']);
    expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'copied'"))->toBe(['42', '43']);

    expect($this->applyTo('copy', [50], ['options' => ['new_username' => 'carol', 'new_fullname' => 'Carol', 'new_realm' => 0]])['status'])->toBe('ok');
    expect($this->column("SELECT realm_id FROM user_auth_realm JOIN user_auth ON user_auth.id = user_id WHERE username = 'carol'"))->toBe(['9']);

    $this->db->exec("UPDATE user_auth_realm SET realm_id = 8 WHERE user_id = 50;
        CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_realm FOR EACH ROW
        IF NEW.user_id = 43 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
    $answer = $this->applyTo('batch-copy', [42, 43], ['options' => ['template_user' => 50]]);
    expect([$answer['status'], $answer['changed']])->toBe(['failed', [42]]);
    expect($realms())->toBe(['42:8', '43:9']);
});

/** Another session's change of the same account is no sign that a refused copy was stored. */
test('a refused copy is not taken for done when the account changes meanwhile', function (): void {
    $this->db->exec("INSERT INTO user_auth (id, username, password, realm, enabled) VALUES (50, 'template', '', 0, 'on');
        INSERT INTO user_auth_realm (user_id, realm_id) VALUES (50, 9);
        CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_realm FOR EACH ROW
        IF NEW.user_id = 43 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
    $payload = ['operation' => 'batch-copy', 'revisions' => [43 => $this->revision(43)], 'options' => ['template_user' => 50]];
    expect(self::$administrator)->toBeInstanceOf(\PDO::class);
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

    expect($output)->toContain('"status":"failed"');
    expect($this->column('SELECT realm_id FROM user_auth_realm WHERE user_id = 43'))->toBe(['7']);
});

test('the graph list explains what gives access', function (): void {
    $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (9, 0, 0, 0, ''), (10, 0, 0, 0, '');
        INSERT INTO graph_templates_graph (id, local_graph_id, title, title_cache) VALUES (9, 9, 'Alpha', 'Alpha'), (10, 10, 'Beta', 'Beta');
        DELETE FROM user_auth_group_members WHERE user_id = 42;
        UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = 42;
        REPLACE INTO settings (name, value) VALUES ('graph_auth_method', '1')");
    $items = $this->permissionTab(42, 'permsg')['permission_items'];
    expect(array_column($items, 'effective'))->toBe(['Granted', 'Restricted']);
    self::assertStringStartsWith('Granted By: Graph:(User)', $items[0]['reason']);
    expect($this->permissionTab(42, 'permsg', ['filter' => 'no such graph'])['permission_items'])->toBe([]);

    require_once __DIR__ . '/../../bin/worker-graph-access.php';
    expect(\Kadupul\LegacyWorker\graph_access_text('Unknown'))->toBe(['effective' => 'Unknown', 'reason' => '']);
});
