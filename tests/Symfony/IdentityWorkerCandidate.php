<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

/**
 * Runs the unchanged User Management or User Group worker of a copied checkout
 * against cacti.sql. Account 7 is the acting administrator, 1 the primary one,
 * 3 the guest account, 42 and 43 ordinary accounts, 5 and 6 groups. Account 42
 * and 43 belong to group 5; every account has a remembered login. The class
 * using this names its WORKER, MARKER, SCHEMA prefix and TABLE.
 */
trait IdentityWorkerCandidate
{
    use NativeWorkerCandidate;

    protected const string OLD_PASSWORD = 'Old-pass1';

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate(str_replace('_', '-', trim(self::SCHEMA, '_')), self::WORKER);
        if (self::$candidate !== '') {
            // A plugin of the copy alone. It records each hook, and refuses a save
            // the way a plugin does: it raises an error field for its own reason.
            mkdir(self::$candidate . '/plugins/identityprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/identityprobe/setup.php', <<<'PLUGIN'
                <?php
                function identityprobe_save(array $save): array
                {
                    db_execute_prepared('INSERT INTO probe_hooks (hook, value) VALUES (?, ?)', ['save', (string) $save['id']]);
                    if (db_fetch_cell("SELECT value FROM settings WHERE name = 'identityprobe_refuses'") === 'on') {
                        raise_message('identityprobe', 'Refused by the fixture plugin.', MESSAGE_LEVEL_ERROR);
                        $_SESSION['sess_error_fields']['identityprobe'] = 'identityprobe';
                    }

                    // What the plugin returns is what gets stored.
                    return array_merge($save, json_decode((string) db_fetch_cell("SELECT value FROM settings WHERE name = 'identityprobe_changes'"), true) ?: []);
                }
                function identityprobe_form(array $arguments): void
                {
                    db_execute_prepared('INSERT INTO probe_hooks (hook, value) VALUES (?, ?)', [$arguments[0], get_filter_request_var('id') . ' ' . get_nfilter_request_var('probe') . ' ' . $_GET['tab'] . ' ' . count($arguments)]);
                    print 'Anything a plugin prints is not part of the answer.';
                    if (db_fetch_cell("SELECT value FROM settings WHERE name = 'identityprobe_refuses'") === 'on') {
                        $_SESSION['sess_error_fields']['identityprobe'] = 'identityprobe';
                    }
                }
                function identityprobe_copied(array $copy): array
                {
                    db_execute_prepared('INSERT INTO probe_hooks (hook, value) VALUES (?, ?)', ['copied', (string) $copy['new_id']]);
                    if (db_fetch_cell("SELECT value FROM settings WHERE name = 'identityprobe_breaks'") === 'on') {
                        throw new RuntimeException('The fixture plugin failed.');
                    }

                    return $copy;
                }
                function identityprobe_removed($id)
                {
                    db_execute_prepared('INSERT INTO probe_hooks (hook, value) VALUES (?, ?)', ['removed', (string) $id]);
                    if (db_fetch_cell("SELECT value FROM settings WHERE name = 'identityprobe_breaks'") === 'on') {
                        throw new RuntimeException('The fixture plugin failed.');
                    }

                    return $id;
                }
                PLUGIN);
        }
    }

    protected function setUp(): void
    {
        $this->createSchema(self::SCHEMA);
        $old = password_hash(self::OLD_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->exec("CREATE TABLE probe_hooks (hook VARCHAR(30) NOT NULL, value VARCHAR(30) NOT NULL);
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('identityprobe', 'Identity probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES
                ('identityprobe', 'user_admin_setup_sql_save', 'setup.php', 'identityprobe_save', 1),
                ('identityprobe', 'user_group_admin_setup_sql_save', 'setup.php', 'identityprobe_save', 1),
                ('identityprobe', 'user_admin_user_save', 'setup.php', 'identityprobe_form', 1),
                ('identityprobe', 'user_group_admin_save', 'setup.php', 'identityprobe_form', 1),
                ('identityprobe', 'user_remove', 'setup.php', 'identityprobe_removed', 1),
                ('identityprobe', 'user_group_remove', 'setup.php', 'identityprobe_removed', 1);
            REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('admin_user', '1'), ('guest_user', '3'),
                ('secpass_minlen', '8'), ('secpass_reqnum', 'on'), ('secpass_reqmixcase', 'on');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, password_change, reset_perms) VALUES
                (7, 'operator', '" . $old . "', 0, 'Operator', 'on', 'on', 100),
                (42, 'alice', '" . $old . "', 0, 'Alice', 'on', 'on', 100),
                (43, 'bob', '" . $old . "', 0, 'Bob', 'on', 'on', 100);
            UPDATE user_auth SET reset_perms = 100;
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (7, 1), (7, 8), (42, 7), (43, 7);
            INSERT INTO user_auth_group (id, name, description, enabled) VALUES (5, 'Operators', 'First', 'on'), (6, 'Viewers', 'Second', 'on');
            INSERT INTO user_auth_group_members (group_id, user_id) VALUES (5, 42), (5, 43);
            INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (5, 7);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (42, 9, 1), (42, 9, 2), (42, 9, 3), (42, 9, 4), (43, 9, 1);
            INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (5, 9, 1), (5, 9, 2), (5, 9, 3), (5, 9, 4), (6, 9, 1);
            INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES
                (1, 'host', NOW(), 't1'), (7, 'host', NOW(), 't7'), (42, 'host', NOW(), 't42'), (43, 'host', NOW(), 't43')");
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    protected function ask(string $action, array $payload, int $actor = 7, array $envelope = []): array
    {
        $process = (new ApplicationWorker(self::$candidate, self::WORKER))->run(
            json_encode(['actor' => $actor, 'action' => $action, 'database' => 'main', 'payload' => $payload] + $envelope, JSON_THROW_ON_ERROR),
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema]
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^' . self::MARKER . '=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($answer['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $answer;
    }

    protected function revision(int $id): string
    {
        return (string) $this->ask('find', ['id' => $id])['revision'];
    }

    /**
     * Send a change of one record with its current revision.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function change(string $action, int $id, array $payload): array
    {
        return $this->ask($action, ['id' => $id, 'expected_revision' => $this->revision($id)] + $payload);
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function applyTo(string $operation, array $ids, array $payload = []): array
    {
        $revisions = [];
        foreach ($ids as $id) {
            $revisions[$id] = $this->revision($id);
        }

        return $this->ask('apply', ['operation' => $operation, 'revisions' => $revisions] + $payload);
    }

    /** @return array<string, string|null> */
    protected function record(int $id): array
    {
        $row = $this->db->query('SELECT * FROM ' . self::TABLE . ' WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /** @return list<string> */
    protected function column(string $sql): array
    {
        return array_map('strval', $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Only these accounts lose their cached permissions and remembered logins.
     *
     * @param list<int> $expected
     */
    protected function assertReset(array $expected): void
    {
        self::assertSame(array_map('strval', $expected), $this->column('SELECT id FROM user_auth WHERE reset_perms <> 100 AND id IN (1, 7, 42, 43) ORDER BY id'), 'permission epochs');
        self::assertSame(array_map('strval', array_values(array_diff([1, 7, 42, 43], $expected))), $this->column('SELECT user_id FROM user_auth_cache ORDER BY user_id'), 'remembered logins');
    }

    /** @return array<string, list<array<string, string|null>>> */
    protected function state(): array
    {
        $state = [];
        foreach (['user_auth' => 'id', 'user_auth_realm' => 'user_id, realm_id', 'user_auth_perms' => 'user_id, item_id, type', 'user_auth_cache' => 'user_id',
            'user_auth_group' => 'id', 'user_auth_group_members' => 'group_id, user_id', 'user_auth_group_realm' => 'group_id, realm_id',
            'user_auth_group_perms' => 'group_id, item_id, type', 'settings_user' => 'user_id, name', 'settings_user_group' => 'group_id, name'] as $table => $order) {
            $state[$table] = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY ' . $order)->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }

    /** @param array<string, mixed> $filters
     *  @return array<string, mixed> */
    protected function permissionTab(int $id, string $tab, array $filters = []): array
    {
        $answer = $this->ask('find', ['id' => $id, 'tab' => $tab, 'filters' => $filters]);
        self::assertSame('ok', $answer['status']);

        return $answer;
    }

    /** @return iterable<string, array{string, string}> operation, the write that the database refuses */
    public static function stoppedOperations(): iterable
    {
        yield 'delete' => ['delete', 'DELETE'];
        yield 'enable' => ['enable', 'UPDATE'];
        yield 'disable' => ['disable', 'UPDATE'];
    }
}

function registerIdentityWorkerCandidate(string $fixture): void
{
    dataset('stopped operations', $fixture::stoppedOperations(...));

    /** An exception of another account or group, or of another type, never counts. */
    test('permission lists follow the policy its exceptions and the filter', function (): void {
        [$id, $foreign, $grants, $owner] = self::TABLE === 'user_auth' ? [42, 43, 'user_auth_perms', 'user_id'] : [5, 6, 'user_auth_group_perms', 'group_id'];
        $this->db->exec("DELETE FROM graph_templates; DELETE FROM graph_tree; DELETE FROM host;
            INSERT INTO graph_templates (id, name) VALUES (9, 'Alpha & <b>'), (10, 'Beta');
            INSERT INTO graph_tree (id, name) VALUES (9, 'Alpha & <b>'), (10, 'Beta');
            INSERT INTO host (id, description, hostname) VALUES (9, 'Alpha & <b>', 'a.example'), (10, 'Beta', 'b.example');
            INSERT INTO $grants ($owner, item_id, type) VALUES ($foreign, 10, 2), ($foreign, 10, 3), ($foreign, 10, 4), ($id, 10, 1)");
        foreach (['permstr' => 'policy_trees', 'permsd' => 'policy_hosts', 'permste' => 'policy_graph_templates'] as $tab => $column) {
            foreach ([1 => ['Restricted', 'Granted'], 2 => ['Granted', 'Restricted']] as $policy => $effective) {
                $this->db->exec('UPDATE ' . self::TABLE . " SET $column = $policy WHERE id = $id");
                $before = $this->state();
                $shown = $this->permissionTab($id, $tab);
                expect([$shown['policy_column'], $shown['policy_value']])->toBe([$column, $policy]);
                expect(array_column($shown['permission_items'], 'name'))->toBe(['Alpha & <b>', 'Beta'], $tab);
                expect(array_column($shown['permission_items'], 'associated'))->toBe([true, false], $tab);
                expect(array_column($shown['permission_items'], 'effective'))->toBe($effective, $tab);
                expect($this->state())->toBe($before);
            }
            foreach ([[9], [10], []] as $index => $expected) {
                $filters = [['associated' => 'true'], ['filter' => 'Beta'], ['filter' => 'missing']][$index];
                expect(array_column($this->permissionTab($id, $tab, $filters)['permission_items'], 'id'))->toBe($expected, $tab);
            }
        }
    });

    /** A link the page does not offer would lose its grant with the next save of the realms. */
    test('external links are offered and keep their grants', function (): void {
        [$id, $table, $owner] = self::TABLE === 'user_auth' ? [42, 'user_auth_realm', 'user_id'] : [5, 'user_auth_group_realm', 'group_id'];
        $this->db->exec("INSERT INTO external_links (id, sortorder, contentfile, title, style, extendedstyle) VALUES (1, 2, 'a', 'one & link', 'CONSOLE', ''), (2, 1, 'b', 'two', 'TAB', '');
            INSERT INTO $table ($owner, realm_id) VALUES ($id, 10002)");
        $items = array_merge(...array_column($this->permissionTab($id, 'realms')['realm_sections'], 'items'));
        $links = array_values(array_filter($items, static fn(array $item): bool => $item['id'] > 10000));
        expect($links)->toBe([['id' => 10002, 'label' => 'Top Tab: Two', 'checked' => true], ['id' => 10001, 'label' => 'Console: External Links/one & link', 'checked' => false]]);
        $checked = array_values(array_unique(array_column(array_filter($items, static fn(array $item): bool => $item['checked']), 'id')));
        expect($this->change('save_realms', $id, ['realm_ids' => $checked])['status'])->toBe('ok');
        self::assertContains('10002', $this->column("SELECT realm_id FROM $table WHERE $owner = $id"));
    });

    /** As on the old page, the save hook runs for a form that is none of the page's own, without arguments but its name, and nothing it returns counts. */
    test('a plugins own form reaches its save hook', function (): void {
        [$id, $hook, $reset] = self::TABLE === 'user_auth' ? [42, 'user_admin_user_save', [42]] : [5, 'user_group_admin_save', []];
        $form = ['id' => $id, 'query' => ['tab' => 'probe'], 'post' => ['action' => 'save', 'id' => (string) $id, 'probe' => 'on & off']];
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_refuses', 'on')");
        expect($this->ask('plugin_save', $form)['status'])->toBe('rejected');
        $this->assertReset([]);

        $this->db->exec("DELETE FROM settings WHERE name = 'identityprobe_refuses'");
        expect($this->ask('plugin_save', $form))->toBe(['status' => 'ok']);
        $this->assertReset($reset);
        expect($this->column("SELECT value FROM probe_hooks WHERE hook = '$hook'"))->toBe(array_fill(0, 2, $id . ' on & off probe 1'));
        expect($this->ask('plugin_save', $form, 42)['status'])->toBe('failed');

        // The page's own forms never reached it.
        expect($this->change('update_policy', $id, ['policy_column' => 'policy_graphs', 'policy_value' => 2])['status'])->toBe('ok');
        expect($this->column("SELECT value FROM probe_hooks WHERE hook = '$hook'"))->toHaveCount(2);
    });

    /** Plugins hear of a removal once it is committed, so their failure neither reports it as failed nor spares the rest. */
    test('a listener that fails after a removal leaves it done', function (): void {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_breaks', 'on')");
        $ids = self::TABLE === 'user_auth' ? [42, 43] : [5, 6];
        expect($this->applyTo('delete', $ids)['status'])->toBe('ok');
        expect(array_map($this->record(...), $ids))->toBe([[], []]);
        expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"))->toBe(array_map(strval(...), $ids));
    });

    /** Realms are replaced together: a refused one must not leave the record with fewer than before, or be reported as saved. */
    test('a refused realm keeps the stored ones', function (): void {
        [$id, $table] = self::TABLE === 'user_auth' ? [42, 'user_auth_realm'] : [5, 'user_auth_group_realm'];
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER refuse_realm BEFORE INSERT ON $table FOR EACH ROW
            IF NEW.realm_id = 12 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        expect($this->change('save_realms', $id, ['realm_ids' => [8, 12]]))->toBe(['status' => 'failed']);
        expect($this->state())->toBe($before);
        expect($this->change('save_realms', $id, ['realm_ids' => [8]])['status'])->toBe('ok');
    });

    /** The form leaves out the fonts while the system sets them, so a save must not clear the stored choice. */
    test('fonts that the form leaves out keep their stored value', function (): void {
        [$id, $table, $owner] = self::TABLE === 'user_auth' ? [42, 'settings_user', 'user_id'] : [5, 'settings_user_group', 'group_id'];
        $this->db->exec("INSERT INTO $table ($owner, name, value) VALUES ($id, 'custom_fonts', 'on'), ($id, 'title_size', '14')");
        foreach (['1' => ['on', '2', '14'], '0' => ['', '2', '14']] as $method => $stored) {
            $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '$method')");
            expect($this->change('save_settings', $id, ['settings' => ['default_view_mode' => '2']])['status'])->toBe('ok');
            expect($this->column("SELECT value FROM $table WHERE $owner = $id AND name IN ('custom_fonts', 'default_view_mode', 'title_size') ORDER BY name"))->toBe($stored);
        }
    });

    /** A bulk action that stops partway says what it had changed and skipped by then. */
    test('a stopped bulk action names what it changed', function (string $operation, string $write): void {
        [$selected, $refused] = self::TABLE === 'user_auth' ? [[7, 42, 43], 43] : [[5, 6], 6];
        $skips = self::TABLE === 'user_auth' && $operation !== 'enable';
        $this->db->exec('UPDATE ' . self::TABLE . " SET enabled = '" . ($operation === 'enable' ? '' : 'on') . "' WHERE id IN (42, 43, 5, 6)");
        $this->db->exec('CREATE TRIGGER refuse_change BEFORE ' . $write . ' ON ' . self::TABLE . " FOR EACH ROW
            IF OLD.id = $refused THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        $kept = $this->record($refused);

        $answer = $this->applyTo($operation, $selected);
        expect($answer['status'])->toBe('failed');
        expect($answer['changed'])->toBe(array_values(array_diff($selected, [$refused], $skips ? [7] : [])));
        expect(array_column($answer['skipped'], 'id'))->toBe($skips ? [7] : []);
        expect($this->record($refused))->toBe($kept);
        $changed = $this->record($selected[count($selected) - 2]);
        expect($changed['enabled'] ?? null)->toBe(['delete' => null, 'enable' => 'on', 'disable' => ''][$operation]);

        // A selection of which nothing was settled answers as before.
        expect($this->applyTo($operation, [$refused]))->toBe(['status' => 'failed']);
    })->with('stopped operations');

    /** Each form is written only over the record it was opened for; a missing revision counts as an old one. */
    test('a change needs the current revision', function (): void {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        $changes = self::changes() + ['apply' => ['operation' => 'disable']];
        foreach ($changes as $action => $payload) {
            $stale = $this->revision($id);
            $this->db->exec('UPDATE ' . self::TABLE . ' SET policy_hosts = 3 - policy_hosts WHERE id = ' . $id);
            $before = $this->state();
            $named = static fn(string $revision): array => $payload + ($action === 'apply' ? ['revisions' => [$id => $revision]] : ['id' => $id, 'expected_revision' => $revision]);
            foreach ([$stale, '', str_repeat('0', 64)] as $revision) {
                expect($this->ask($action, $named($revision))['status'])->toBe('conflict', $action);
            }
            if ($action !== 'apply') {
                expect($this->ask($action, ['id' => $id] + $payload)['status'])->toBe('conflict', $action);
            }
            expect($this->state())->toBe($before, $action);
            expect($this->ask($action, $named($this->revision($id)))['status'])->toBe('ok', $action);
        }
    });

    test('an unknown permission type or policy is refused', function (): void {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        $before = $this->state();
        expect($this->change('change_permissions', $id, ['perm_kind' => 'unknown', 'operation' => 'remove', 'item_ids' => [9]])['status'])->toBe('rejected');
        expect($this->change('update_policy', $id, ['policy_column' => 'enabled', 'policy_value' => 1])['status'])->toBe('rejected');
        expect($this->change('update_policy', $id, ['policy_column' => 'policy_graphs', 'policy_value' => 3])['status'])->toBe('rejected');
        expect($this->state())->toBe($before);
    });

    test('membership lists show members and the filter', function (): void {
        [$id, $tab, $member, $other] = self::TABLE === 'user_auth' ? [42, 'permsgr', 'Operators', 'Viewers'] : [5, 'members', 'alice', 'operator'];
        $effective = array_column($this->permissionTab($id, $tab)['permission_items'], 'effective', 'name');
        expect([$effective[$member], $effective[$other]])->toBe(['Member', 'Non-Member']);
        self::assertNotContains($other, array_column($this->permissionTab($id, $tab, ['associated' => 'true'])['permission_items'], 'name'));
        expect(array_column($this->permissionTab($id, $tab, ['filter' => $other])['permission_items'], 'name'))->toBe([$other]);
    });

    test('a permission list is read in pages', function (): void {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        for ($tree = 101; $tree <= 131; $tree++) {
            $this->db->exec("INSERT INTO graph_tree (id, name) VALUES ($tree, 'Paged $tree')");
        }
        $first = $this->permissionTab($id, 'permstr', ['filter' => 'Paged']);
        expect([array_column($first['permission_items'], 'id'), $first['has_next_items']])->toBe([range(101, 130), true]);
        $second = $this->permissionTab($id, 'permstr', ['filter' => 'Paged', 'page' => 2]);
        expect([array_column($second['permission_items'], 'id'), $second['has_next_items']])->toBe([[131], false]);
    });
}
