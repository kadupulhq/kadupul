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

/** The rules of User Group administration, asserted on the worker that applies them. */
final class UserGroupAdminWorkerNativeTest extends TestCase
{
    use IdentityWorkerCandidate;
    use ConcurrentWorker;

    private const string WORKER = 'bin/legacy-user-group-admin.php';
    private const string MARKER = 'KADUPUL_USER_GROUP_RESULT';
    private const string SCHEMA = 'kadupul_user_group_';
    private const string TABLE = 'user_auth_group';

    /** @return array<string, array<string, mixed>> one valid payload for every change of one group */
    private static function changes(): array
    {
        return [
            'save_general' => ['data' => ['name' => 'Renamed', 'description' => 'New', 'enabled' => true, 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1', 'login_opts' => 1]],
            'save_realms' => ['realm_ids' => [8, 12]],
            'save_settings' => ['settings' => ['default_view_mode' => '2']],
            'update_policy' => ['policy_column' => 'policy_trees', 'policy_value' => 2],
            'change_permissions' => ['perm_kind' => 'graphs', 'operation' => 'add', 'item_ids' => [10]],
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        foreach (array_keys(self::changes()) as $action) {
            yield $action => [$action];
        }
    }

    /** A group created later with that id would inherit what was written for it. */
    #[DataProvider('actions')]
    public function testAChangeOfAMissingGroupWritesNothing(string $action): void
    {
        $before = $this->state();
        // An id of 0 creates a group in save_general, and names none elsewhere.
        foreach ($action === 'save_general' ? [99] : [99, 0, -1] as $id) {
            self::assertSame('not_found', $this->ask($action, ['id' => $id, 'expected_revision' => str_repeat('a', 64)] + self::changes()[$action])['status']);
        }
        self::assertSame($before, $this->state());
    }

    #[DataProvider('actions')]
    public function testAChangeOfAGroupIsStoredAndResetsItsMembers(string $action): void
    {
        self::assertSame('ok', $this->change($action, 5, self::changes()[$action])['status']);
        $stored = match ($action) {
            'save_general' => $this->column('SELECT name FROM user_auth_group WHERE id = 5'),
            'save_realms' => $this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = 5 ORDER BY realm_id'),
            'save_settings' => $this->column("SELECT value FROM settings_user_group WHERE group_id = 5 AND name = 'default_view_mode'"),
            'update_policy' => $this->column('SELECT policy_trees FROM user_auth_group ORDER BY id'),
            default => $this->column('SELECT item_id FROM user_auth_group_perms WHERE group_id = 5 AND type = 1 ORDER BY item_id'),
        };
        self::assertSame(match ($action) {
            'save_general' => ['Renamed'],
            'save_realms' => ['8', '12'],
            'save_settings' => ['2'],
            'update_policy' => ['2', '1'],
            default => ['9', '10'],
        }, $stored);
        $this->assertReset([42, 43]);
    }

    public function testANewGroupIsCreatedAndItsNameIsUnique(): void
    {
        $data = self::changes()['save_general'];
        $answer = $this->ask('save_general', ['id' => 0, 'expected_revision' => null] + $data);
        self::assertSame('ok', $answer['status']);
        self::assertSame('Renamed', $this->record($answer['saved_id'])['name']);
        self::assertSame(['0'], $this->column("SELECT value FROM probe_hooks WHERE hook = 'save'"));

        $again = $this->change('save_general', 5, $data);
        self::assertSame(['rejected', 'name'], [$again['status'], $again['field']]);
        self::assertSame('Operators', $this->record(5)['name']);
    }

    /** @return iterable<string, array{string, int}> kind, stored type */
    public static function kinds(): iterable
    {
        yield 'graphs' => ['graphs', 1];
        yield 'trees' => ['trees', 2];
        yield 'devices' => ['devices', 3];
        yield 'templates' => ['templates', 4];
    }

    #[DataProvider('kinds')]
    public function testAPermissionChangeWritesOneTypeOfOneGroup(string $kind, int $type): void
    {
        $rows = "SELECT CONCAT(group_id, ':', item_id, ':', type) FROM user_auth_group_perms ORDER BY group_id, item_id, type";
        $before = $this->column($rows);
        self::assertSame('ok', $this->change('change_permissions', 5, ['perm_kind' => $kind, 'operation' => 'remove', 'item_ids' => [9]])['status']);
        self::assertSame(['5:9:' . $type], array_values(array_diff($before, $this->column($rows))));
        $this->assertReset([42, 43]);
        self::assertSame('ok', $this->change('change_permissions', 5, ['perm_kind' => $kind, 'operation' => 'add', 'item_ids' => [9]])['status']);
        self::assertSame($before, $this->column($rows));
    }

    public function testAMembershipChangeResetsOnlyThatMember(): void
    {
        $members = 'SELECT user_id FROM user_auth_group_members WHERE group_id = 5 ORDER BY user_id';
        self::assertSame('ok', $this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'remove', 'item_ids' => [42]])['status']);
        self::assertSame(['43'], $this->column($members));
        $this->assertReset([42]);
        self::assertSame('ok', $this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 42]])['status']);
        self::assertSame(['1', '42', '43'], $this->column($members));
        $this->assertReset([1, 42]);
    }

    public function testAMissingAccountStopsTheWholeMembershipChange(): void
    {
        $before = $this->state();
        $this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 999]]);
        self::assertSame($before, $this->state());
    }

    public function testAnEmptySelectionChangesNothing(): void
    {
        $before = $this->state();
        self::assertSame('ok', $this->change('change_permissions', 5, ['perm_kind' => 'graphs', 'operation' => 'add', 'item_ids' => []])['status']);
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        foreach (['delete', 'copy', 'enable', 'disable'] as $operation) {
            yield $operation => [$operation];
        }
    }

    #[DataProvider('operations')]
    public function testABulkActionIsRefusedWhenAnySelectedGroupIsMissing(string $operation): void
    {
        $revision = $this->revision(5);
        $before = $this->state();
        self::assertSame('not_found', $this->ask('apply', ['operation' => $operation, 'revisions' => [5 => $revision, 99 => $revision], 'group_prefix' => 'Copy'])['status']);
        self::assertSame($before, $this->state());
    }

    public function testBulkActionsChangeTheSelectedGroupsAndResetTheirMembers(): void
    {
        self::assertSame('ok', $this->applyTo('disable', [5])['status']);
        self::assertSame(['', 'on'], $this->column('SELECT enabled FROM user_auth_group ORDER BY id'));
        $this->assertReset([42, 43]);
        self::assertSame('ok', $this->applyTo('enable', [5])['status']);
        self::assertSame(['on', 'on'], $this->column('SELECT enabled FROM user_auth_group ORDER BY id'));

        self::assertSame('ok', $this->applyTo('delete', [5])['status']);
        self::assertSame(['6'], $this->column('SELECT id FROM user_auth_group'));
        foreach (['members', 'realm', 'perms'] as $table) {
            self::assertSame([], $this->column('SELECT group_id FROM user_auth_group_' . $table . ' WHERE group_id = 5'), $table);
        }
        self::assertSame(['5'], $this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"));
    }

    public function testACopyTakesPolicyGrantsAndRealmsButNoMembers(): void
    {
        self::assertSame('ok', $this->applyTo('copy', [5, 6], ['group_prefix' => 'Copy'])['status']);
        self::assertSame(['Copy 1', 'Copy 2'], $this->column('SELECT name FROM user_auth_group WHERE id > 6 ORDER BY id'));
        $copy = (int) $this->column("SELECT id FROM user_auth_group WHERE name = 'Copy 1'")[0];
        self::assertSame('First', $this->record($copy)['description']);
        self::assertSame(['7'], $this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = ' . $copy));
        self::assertCount(4, $this->column('SELECT type FROM user_auth_group_perms WHERE group_id = ' . $copy));
        self::assertSame([], $this->column('SELECT user_id FROM user_auth_group_members WHERE group_id = ' . $copy));
    }

    /** The groups copied before the failure stay; the failed one leaves no part of itself. */
    public function testAFailedCopyLeavesNoPartialGroupAndIsReported(): void
    {
        $this->db->exec("INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (5, 10, 1);
            CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_group_perms FOR EACH ROW
                IF NEW.group_id > 6 AND NEW.item_id = 10 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
        self::assertSame(['status' => 'failed', 'changed' => [6], 'skipped' => []], $this->applyTo('copy', [6, 5], ['group_prefix' => 'Copy']));
        self::assertSame(['Copy 1:Second'], $this->column("SELECT CONCAT(name, ':', description) FROM user_auth_group WHERE id > 6"));
        $copy = $this->column('SELECT id FROM user_auth_group WHERE id > 6');
        self::assertSame($copy, $this->column('SELECT DISTINCT group_id FROM user_auth_group_perms WHERE group_id > 6'));
        self::assertSame([], $this->column('SELECT group_id FROM user_auth_group_realm WHERE group_id > 6'));
    }

    public function testARefusedPrefixCopiesNothing(): void
    {
        $before = $this->state();
        // Nineteen characters and the suffix " 1" pass the column's twenty.
        $long = $this->applyTo('copy', [5], ['group_prefix' => str_repeat('a', 19)]);
        self::assertSame(['rejected', 'group_prefix'], [$long['status'], $long['field']]);
        self::assertNotSame('ok', $this->applyTo('copy', [5], ['group_prefix' => 'Copy<b>'])['status']);
        self::assertSame($before, $this->state());
    }

    public function testAnInvalidSettingIsReportedAndNotStored(): void
    {
        foreach (['large', '', '4', '72.5', '1e400'] as $size) {
            $answer = $this->change('save_settings', 5, ['settings' => ['title_size' => $size]]);
            self::assertSame(['rejected', 'title_size'], [$answer['status'], $answer['field']], $size);
        }
        self::assertSame([], $this->column("SELECT name FROM settings_user_group WHERE name = 'title_size'"));
        foreach (['4.5', '72'] as $size) {
            self::assertSame('ok', $this->change('save_settings', 5, ['settings' => ['title_size' => $size]])['status']);
            self::assertSame([$size], $this->column("SELECT value FROM settings_user_group WHERE group_id = 5 AND name = 'title_size'"));
        }
    }

    public function testStoredEmptyAndZeroSettingsAreShownInsteadOfDefaults(): void
    {
        $names = "'show_graph_title', 'default_view_mode', 'thumbnail_section_preview'";
        $this->db->exec("INSERT INTO settings_user_group (group_id, name, value) VALUES (5, 'show_graph_title', ''), (5, 'default_view_mode', '0'), (5, 'thumbnail_section_preview', ''),
            (6, 'default_view_mode', '3'); INSERT INTO settings_user (user_id, name, value) VALUES (7, 'default_view_mode', '2')");
        self::assertSame('', $this->settings(5)['thumbnail_section_preview']);
        self::assertSame('0', $this->settings(5)['default_view_mode']);
        self::assertSame('3', $this->settings(6)['default_view_mode'], 'the row of the group asked for');
        $this->db->exec('DELETE FROM settings_user_group WHERE name IN (' . $names . ')');
        self::assertSame(['1', 'on'], [$this->settings(5)['default_view_mode'], $this->settings(5)['thumbnail_section_preview']], 'defaults, not the settings of the administrator');
    }

    /** @return array<string, string> */
    private function settings(int $group): array
    {
        $values = [];
        foreach ($this->ask('find', ['id' => $group, 'tab' => 'settings'])['setting_sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $values[$field['name']] = $field['value'];
                foreach ($field['items'] as $item) {
                    $values[$item['name']] = $item['checked'] ? 'on' : '';
                }
            }
        }

        return $values;
    }

    /** User Management belongs to accounts: a group neither offers nor stores it. */
    public function testAGroupCannotGrantUserManagement(): void
    {
        self::assertSame('ok', $this->change('save_realms', 5, ['realm_ids' => [1, 8]])['status']);
        self::assertSame(['8'], $this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = 5'));
        $offered = $checked = [];
        foreach ($this->ask('find', ['id' => 5, 'tab' => 'realms'])['realm_sections'] as $section) {
            foreach ($section['items'] as $item) {
                $offered[] = $item['id'];
                if ($item['checked']) {
                    $checked[$item['id']] = $item['id'];
                }
            }
        }
        self::assertContains(8, $offered);
        self::assertNotContains(1, $offered);
        self::assertSame([8], array_values($checked));
    }

    /** A plugin refuses a save by raising an error field, as the old page allowed. */
    public function testAPluginCanRefuseASave(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_refuses', 'on')");
        $before = $this->state();
        self::assertSame('rejected', $this->change('save_general', 5, self::changes()['save_general'])['status']);
        self::assertSame($before, $this->state());
    }

    public function testARefusedMembershipChangeIsNotReportedAsDone(): void
    {
        $before = $this->state();
        self::assertSame('failed', $this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 999]])['status']);
        self::assertSame($before, $this->state());
    }

    /** Refused settings must not leave the fields before the bad one stored for members whose cache was kept. */
    public function testRefusedSettingsStoreNothing(): void
    {
        $before = $this->state();
        $settings = ['default_view_mode' => '2', 'min_tree_width' => '200', 'title_size' => 'large'];
        $answer = $this->change('save_settings', 5, ['settings' => $settings]);
        self::assertSame(['rejected', 'title_size'], [$answer['status'], $answer['field']]);
        self::assertSame($before, $this->state());
    }

    public function testTheFormOfANewGroupOffersTheDefaultsOfAGroup(): void
    {
        $before = $this->state();
        $new = $this->ask('find', ['id' => 0, 'tab' => 'realms']);
        self::assertSame(array_keys($this->ask('find', ['id' => 5])), array_keys($new), 'the page reads the same answer for both');
        self::assertSame(['general', '', '', true, true, 1], [$new['current_tab'], $new['name'], $new['revision'], $new['enabled'], $new['graph_settings'], $new['login_opts']]);
        self::assertSame(['1', '1', '1', [], []], [$new['show_tree'], $new['show_list'], $new['show_preview'], $new['realm_sections'], $new['setting_sections']]);
        self::assertSame('not_found', $this->ask('find', ['id' => 99])['status']);
        self::assertSame($before, $this->state());

        $saved = $this->ask('save_general', ['id' => 0, 'data' => ['name' => 'Created'] + $new])['saved_id'];
        self::assertSame(['Created', 'on', '1', '1'], array_map(fn(string $column): ?string => $this->record($saved)[$column], ['name', 'enabled', 'show_tree', 'login_opts']));
    }

    public function testDisplayAndLoginOptionsAreTheOfferedOnes(): void
    {
        $before = $this->state();
        $data = self::changes()['save_general']['data'];
        foreach ([['show_tree' => '4'], ['show_list' => ''], ['show_preview' => 'on'], ['login_opts' => 5]] as $option) {
            $answer = $this->change('save_general', 5, ['data' => $option + $data]);
            self::assertSame(['rejected', 'Select valid User Group display and login options.'], [$answer['status'], $answer['message']]);
        }
        self::assertSame($before, $this->state());
    }

    public function testASelectionOrOperationThatIsNoneIsRefused(): void
    {
        $revision = $this->revision(5);
        $before = $this->state();
        foreach ([['5'], [5, 0], [[5]]] as $ids) {
            self::assertSame(['rejected', 'Invalid User Group selection.'], array_slice(array_values($this->ask('select', ['operation' => 'delete', 'ids' => $ids])), 0, 2));
        }
        self::assertSame('not_found', $this->ask('select', ['operation' => 'delete', 'ids' => [5, 99]])['status']);
        foreach ([['x' => $revision], [5 => $revision, 0 => $revision], [5 => null]] as $revisions) {
            self::assertSame(['rejected', 'Invalid User Group selection.'], array_slice(array_values($this->ask('apply', ['operation' => 'delete', 'revisions' => $revisions])), 0, 2));
        }
        self::assertSame('Unsupported User Group operation.', $this->ask('apply', ['operation' => 'remove', 'revisions' => [5 => $revision]])['message']);
        self::assertSame($before, $this->state());
    }

    public function testAGroupThatTheDatabaseRefusesIsNotReportedAsSaved(): void
    {
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER refuse_group BEFORE UPDATE ON user_auth_group FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'");
        foreach (['save_general', 'update_policy'] as $action) {
            self::assertSame(['status' => 'failed'], $this->change($action, 5, self::changes()[$action]), $action);
            self::assertSame($before, $this->state(), $action);
        }
    }

    /** The members of a removed group lose its rights at once. That holds for one who joins while the removal waits, too. */
    public function testAMemberWhoJoinsDuringTheRemovalIsResetAsWell(): void
    {
        self::assertInstanceOf(\PDO::class, self::$administrator);
        $command = ['actor' => 7, 'action' => 'apply', 'database' => 'main', 'payload' => ['operation' => 'delete', 'revisions' => [5 => $this->revision(5)]]];
        $epoch = fn(): int => (int) $this->column('SELECT reset_perms FROM user_auth WHERE id = 3')[0];
        $before = $epoch();

        $this->db->beginTransaction();
        self::assertSame(['42'], $this->column('SELECT id FROM user_auth WHERE id = 42 FOR UPDATE'));
        $this->db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (5, 3)');
        $output = self::runIntoLock(
            new ApplicationWorker(self::$candidate, self::WORKER),
            $command,
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema],
            self::$administrator,
            $this->schema,
            'SELECT id FROM user_auth WHERE%FOR UPDATE',
            $this->db->commit(...),
        );

        self::assertStringContainsString('"status":"ok"', $output);
        self::assertSame([[], []], [$this->column('SELECT id FROM user_auth_group WHERE id = 5'), $this->column('SELECT user_id FROM user_auth_group_members WHERE group_id = 5')]);
        self::assertSame($before + 1, $epoch());
    }

    /** The fonts of a user or group stay editable; the old form drew them with the font method. */
    public function testFontNamesAreOffered(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '0')");
        $names = [];
        foreach ($this->ask('find', ['id' => 5, 'tab' => 'settings'])['setting_sections'] as $section) {
            $names = [...$names, ...array_column($section['fields'], 'name')];
        }
        self::assertSame(['title_font', 'legend_font', 'axis_font', 'unit_font'], array_values(array_intersect($names, ['title_font', 'legend_font', 'axis_font', 'unit_font'])));
        self::assertSame('ok', $this->change('save_settings', 5, ['settings' => ['title_font' => '', 'title_size' => '10']])['status']);
        $refused = $this->change('save_settings', 5, ['settings' => ['title_font' => "bad\\font'name"]]);
        self::assertSame('rejected', $refused['status']);
    }
}
