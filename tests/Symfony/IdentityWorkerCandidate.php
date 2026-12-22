<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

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

    private const string OLD_PASSWORD = 'Old-pass1';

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
    private function ask(string $action, array $payload, int $actor = 7, array $envelope = []): array
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'auto_prepend_file=', self::$candidate . '/' . self::WORKER],
            self::$candidate,
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema],
            json_encode(['actor' => $actor, 'action' => $action, 'database' => 'main', 'payload' => $payload] + $envelope, JSON_THROW_ON_ERROR),
            120
        );
        $process->run();
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^' . self::MARKER . '=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($answer['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $answer;
    }

    private function revision(int $id): string
    {
        return (string) $this->ask('find', ['id' => $id])['revision'];
    }

    /**
     * Send a change of one record with its current revision.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function change(string $action, int $id, array $payload): array
    {
        return $this->ask($action, ['id' => $id, 'expected_revision' => $this->revision($id)] + $payload);
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function applyTo(string $operation, array $ids, array $payload = []): array
    {
        $revisions = [];
        foreach ($ids as $id) {
            $revisions[$id] = $this->revision($id);
        }

        return $this->ask('apply', ['operation' => $operation, 'revisions' => $revisions] + $payload);
    }

    /** @return array<string, string|null> */
    private function record(int $id): array
    {
        $row = $this->db->query('SELECT * FROM ' . self::TABLE . ' WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map('strval', $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Only these accounts lose their cached permissions and remembered logins.
     *
     * @param list<int> $expected
     */
    private function assertReset(array $expected): void
    {
        self::assertSame(array_map('strval', $expected), $this->column('SELECT id FROM user_auth WHERE reset_perms <> 100 AND id IN (1, 7, 42, 43) ORDER BY id'), 'permission epochs');
        self::assertSame(array_map('strval', array_values(array_diff([1, 7, 42, 43], $expected))), $this->column('SELECT user_id FROM user_auth_cache ORDER BY user_id'), 'remembered logins');
    }

    /** @return array<string, list<array<string, string|null>>> */
    private function state(): array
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
    private function permissionTab(int $id, string $tab, array $filters = []): array
    {
        $answer = $this->ask('find', ['id' => $id, 'tab' => $tab, 'filters' => $filters]);
        self::assertSame('ok', $answer['status']);

        return $answer;
    }

    /** An exception of another account or group, or of another type, never counts. */
    public function testPermissionListsFollowThePolicyItsExceptionsAndTheFilter(): void
    {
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
                self::assertSame([$column, $policy], [$shown['policy_column'], $shown['policy_value']]);
                self::assertSame(['Alpha & <b>', 'Beta'], array_column($shown['permission_items'], 'name'), $tab);
                self::assertSame([true, false], array_column($shown['permission_items'], 'associated'), $tab);
                self::assertSame($effective, array_column($shown['permission_items'], 'effective'), $tab);
                self::assertSame($before, $this->state());
            }
            foreach ([[9], [10], []] as $index => $expected) {
                $filters = [['associated' => 'true'], ['filter' => 'Beta'], ['filter' => 'missing']][$index];
                self::assertSame($expected, array_column($this->permissionTab($id, $tab, $filters)['permission_items'], 'id'), $tab);
            }
        }
    }

    /** A link the page does not offer would lose its grant with the next save of the realms. */
    public function testExternalLinksAreOfferedAndKeepTheirGrants(): void
    {
        [$id, $table, $owner] = self::TABLE === 'user_auth' ? [42, 'user_auth_realm', 'user_id'] : [5, 'user_auth_group_realm', 'group_id'];
        $this->db->exec("INSERT INTO external_links (id, sortorder, contentfile, title, style, extendedstyle) VALUES (1, 2, 'a', 'one & link', 'CONSOLE', ''), (2, 1, 'b', 'two', 'TAB', '');
            INSERT INTO $table ($owner, realm_id) VALUES ($id, 10002)");
        $items = array_merge(...array_column($this->permissionTab($id, 'realms')['realm_sections'], 'items'));
        $links = array_values(array_filter($items, static fn(array $item): bool => $item['id'] > 10000));
        self::assertSame([['id' => 10002, 'label' => 'Top Tab: Two', 'checked' => true], ['id' => 10001, 'label' => 'Console: External Links/one & link', 'checked' => false]], $links);
        $checked = array_values(array_unique(array_column(array_filter($items, static fn(array $item): bool => $item['checked']), 'id')));
        self::assertSame('ok', $this->change('save_realms', $id, ['realm_ids' => $checked])['status']);
        self::assertContains('10002', $this->column("SELECT realm_id FROM $table WHERE $owner = $id"));
    }

    /** As on the old page, the save hook runs for a form that is none of the page's own, without arguments but its name, and nothing it returns counts. */
    public function testAPluginsOwnFormReachesItsSaveHook(): void
    {
        [$id, $hook, $reset] = self::TABLE === 'user_auth' ? [42, 'user_admin_user_save', [42]] : [5, 'user_group_admin_save', []];
        $form = ['id' => $id, 'query' => ['tab' => 'probe'], 'post' => ['action' => 'save', 'id' => (string) $id, 'probe' => 'on & off']];
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_refuses', 'on')");
        self::assertSame('rejected', $this->ask('plugin_save', $form)['status']);
        $this->assertReset([]);

        $this->db->exec("DELETE FROM settings WHERE name = 'identityprobe_refuses'");
        self::assertSame(['status' => 'ok'], $this->ask('plugin_save', $form));
        $this->assertReset($reset);
        self::assertSame(array_fill(0, 2, $id . ' on & off probe 1'), $this->column("SELECT value FROM probe_hooks WHERE hook = '$hook'"));
        self::assertSame('failed', $this->ask('plugin_save', $form, 42)['status']);

        // The page's own forms never reached it.
        self::assertSame('ok', $this->change('update_policy', $id, ['policy_column' => 'policy_graphs', 'policy_value' => 2])['status']);
        self::assertCount(2, $this->column("SELECT value FROM probe_hooks WHERE hook = '$hook'"));
    }

    /** Plugins hear of a removal once it is committed, so their failure neither reports it as failed nor spares the rest. */
    public function testAListenerThatFailsAfterARemovalLeavesItDone(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_breaks', 'on')");
        $ids = self::TABLE === 'user_auth' ? [42, 43] : [5, 6];
        self::assertSame('ok', $this->applyTo('delete', $ids)['status']);
        self::assertSame([[], []], array_map($this->record(...), $ids));
        self::assertSame(array_map(strval(...), $ids), $this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"));
    }

    /** Realms are replaced together: a refused one must not leave the record with fewer than before, or be reported as saved. */
    public function testARefusedRealmKeepsTheStoredOnes(): void
    {
        [$id, $table] = self::TABLE === 'user_auth' ? [42, 'user_auth_realm'] : [5, 'user_auth_group_realm'];
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER refuse_realm BEFORE INSERT ON $table FOR EACH ROW
            IF NEW.realm_id = 12 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        self::assertSame(['status' => 'failed'], $this->change('save_realms', $id, ['realm_ids' => [8, 12]]));
        self::assertSame($before, $this->state());
        self::assertSame('ok', $this->change('save_realms', $id, ['realm_ids' => [8]])['status']);
    }

    /** The form leaves out the fonts while the system sets them, so a save must not clear the stored choice. */
    public function testFontsThatTheFormLeavesOutKeepTheirStoredValue(): void
    {
        [$id, $table, $owner] = self::TABLE === 'user_auth' ? [42, 'settings_user', 'user_id'] : [5, 'settings_user_group', 'group_id'];
        $this->db->exec("INSERT INTO $table ($owner, name, value) VALUES ($id, 'custom_fonts', 'on'), ($id, 'title_size', '14')");
        foreach (['1' => ['on', '2', '14'], '0' => ['', '2', '14']] as $method => $stored) {
            $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '$method')");
            self::assertSame('ok', $this->change('save_settings', $id, ['settings' => ['default_view_mode' => '2']])['status']);
            self::assertSame($stored, $this->column("SELECT value FROM $table WHERE $owner = $id AND name IN ('custom_fonts', 'default_view_mode', 'title_size') ORDER BY name"));
        }
    }

    /** @return iterable<string, array{string, string}> operation, the write that the database refuses */
    public static function stoppedOperations(): iterable
    {
        yield 'delete' => ['delete', 'DELETE'];
        yield 'enable' => ['enable', 'UPDATE'];
        yield 'disable' => ['disable', 'UPDATE'];
    }

    /** A bulk action that stops partway says what it had changed and skipped by then. */
    #[DataProvider('stoppedOperations')]
    public function testAStoppedBulkActionNamesWhatItChanged(string $operation, string $write): void
    {
        [$selected, $refused] = self::TABLE === 'user_auth' ? [[7, 42, 43], 43] : [[5, 6], 6];
        $skips = self::TABLE === 'user_auth' && $operation !== 'enable';
        $this->db->exec('UPDATE ' . self::TABLE . " SET enabled = '" . ($operation === 'enable' ? '' : 'on') . "' WHERE id IN (42, 43, 5, 6)");
        $this->db->exec('CREATE TRIGGER refuse_change BEFORE ' . $write . ' ON ' . self::TABLE . " FOR EACH ROW
            IF OLD.id = $refused THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        $kept = $this->record($refused);

        $answer = $this->applyTo($operation, $selected);
        self::assertSame('failed', $answer['status']);
        self::assertSame(array_values(array_diff($selected, [$refused], $skips ? [7] : [])), $answer['changed']);
        self::assertSame($skips ? [7] : [], array_column($answer['skipped'], 'id'));
        self::assertSame($kept, $this->record($refused));
        $changed = $this->record($selected[count($selected) - 2]);
        self::assertSame(['delete' => null, 'enable' => 'on', 'disable' => ''][$operation], $changed['enabled'] ?? null);

        // A selection of which nothing was settled answers as before.
        self::assertSame(['status' => 'failed'], $this->applyTo($operation, [$refused]));
    }

    /** Each form is written only over the record it was opened for; a missing revision counts as an old one. */
    public function testAChangeNeedsTheCurrentRevision(): void
    {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        $changes = self::changes() + ['apply' => ['operation' => 'disable']];
        foreach ($changes as $action => $payload) {
            $stale = $this->revision($id);
            $this->db->exec('UPDATE ' . self::TABLE . ' SET policy_hosts = 3 - policy_hosts WHERE id = ' . $id);
            $before = $this->state();
            $named = static fn(string $revision): array => $payload + ($action === 'apply' ? ['revisions' => [$id => $revision]] : ['id' => $id, 'expected_revision' => $revision]);
            foreach ([$stale, '', str_repeat('0', 64)] as $revision) {
                self::assertSame('conflict', $this->ask($action, $named($revision))['status'], $action);
            }
            if ($action !== 'apply') {
                self::assertSame('conflict', $this->ask($action, ['id' => $id] + $payload)['status'], $action);
            }
            self::assertSame($before, $this->state(), $action);
            self::assertSame('ok', $this->ask($action, $named($this->revision($id)))['status'], $action);
        }
    }

    public function testAnUnknownPermissionTypeOrPolicyIsRefused(): void
    {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        $before = $this->state();
        self::assertSame('rejected', $this->change('change_permissions', $id, ['perm_kind' => 'unknown', 'operation' => 'remove', 'item_ids' => [9]])['status']);
        self::assertSame('rejected', $this->change('update_policy', $id, ['policy_column' => 'enabled', 'policy_value' => 1])['status']);
        self::assertSame('rejected', $this->change('update_policy', $id, ['policy_column' => 'policy_graphs', 'policy_value' => 3])['status']);
        self::assertSame($before, $this->state());
    }

    public function testMembershipListsShowMembersAndTheFilter(): void
    {
        [$id, $tab, $member, $other] = self::TABLE === 'user_auth' ? [42, 'permsgr', 'Operators', 'Viewers'] : [5, 'members', 'alice', 'operator'];
        $effective = array_column($this->permissionTab($id, $tab)['permission_items'], 'effective', 'name');
        self::assertSame(['Member', 'Non-Member'], [$effective[$member], $effective[$other]]);
        self::assertNotContains($other, array_column($this->permissionTab($id, $tab, ['associated' => 'true'])['permission_items'], 'name'));
        self::assertSame([$other], array_column($this->permissionTab($id, $tab, ['filter' => $other])['permission_items'], 'name'));
    }

    public function testAPermissionListIsReadInPages(): void
    {
        $id = self::TABLE === 'user_auth' ? 42 : 5;
        for ($tree = 101; $tree <= 131; $tree++) {
            $this->db->exec("INSERT INTO graph_tree (id, name) VALUES ($tree, 'Paged $tree')");
        }
        $first = $this->permissionTab($id, 'permstr', ['filter' => 'Paged']);
        self::assertSame([range(101, 130), true], [array_column($first['permission_items'], 'id'), $first['has_next_items']]);
        $second = $this->permissionTab($id, 'permstr', ['filter' => 'Paged', 'page' => 2]);
        self::assertSame([[131], false], [array_column($second['permission_items'], 'id'), $second['has_next_items']]);
    }
}
