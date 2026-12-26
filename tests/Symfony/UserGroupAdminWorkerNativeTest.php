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

/** The rules of User Group administration, asserted on the worker that applies them. */
abstract class UserGroupAdminWorkerNativeFixture extends TestCase
{
    use IdentityWorkerCandidate;

    use ConcurrentWorker;

    protected const string WORKER = 'bin/legacy-user-group-admin.php';

    protected const string MARKER = 'KADUPUL_USER_GROUP_RESULT';

    protected const string SCHEMA = 'kadupul_user_group_';

    protected const string TABLE = 'user_auth_group';

    /** @return array<string, array<string, mixed>> one valid payload for every change of one group */
    protected static function changes(): array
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

    /** @return iterable<string, array{string, int}> kind, stored type */
    public static function kinds(): iterable
    {
        yield 'graphs' => ['graphs', 1];
        yield 'trees' => ['trees', 2];
        yield 'devices' => ['devices', 3];
        yield 'templates' => ['templates', 4];
    }

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        foreach (['delete', 'copy', 'enable', 'disable'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** @return array<string, string> */
    protected function settings(int $group): array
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
}

pest()->extend(UserGroupAdminWorkerNativeFixture::class);

registerIdentityWorkerCandidate(UserGroupAdminWorkerNativeFixture::class);

dataset('actions', UserGroupAdminWorkerNativeFixture::actions(...));

dataset('kinds', UserGroupAdminWorkerNativeFixture::kinds(...));

dataset('operations', UserGroupAdminWorkerNativeFixture::operations(...));

/** A group created later with that id would inherit what was written for it. */
test('a change of a missing group writes nothing', function (string $action): void {
    $before = $this->state();
    // An id of 0 creates a group in save_general, and names none elsewhere.
    foreach ($action === 'save_general' ? [99] : [99, 0, -1] as $id) {
        expect($this->ask($action, ['id' => $id, 'expected_revision' => str_repeat('a', 64)] + self::changes()[$action])['status'])->toBe('not_found');
    }
    expect($this->state())->toBe($before);
})->with('actions');

test('a change of a group is stored and resets its members', function (string $action): void {
    expect($this->change($action, 5, self::changes()[$action])['status'])->toBe('ok');
    $stored = match ($action) {
        'save_general' => $this->column('SELECT name FROM user_auth_group WHERE id = 5'),
        'save_realms' => $this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = 5 ORDER BY realm_id'),
        'save_settings' => $this->column("SELECT value FROM settings_user_group WHERE group_id = 5 AND name = 'default_view_mode'"),
        'update_policy' => $this->column('SELECT policy_trees FROM user_auth_group ORDER BY id'),
        default => $this->column('SELECT item_id FROM user_auth_group_perms WHERE group_id = 5 AND type = 1 ORDER BY item_id'),
    };
    expect($stored)->toBe(match ($action) {
        'save_general' => ['Renamed'],
        'save_realms' => ['8', '12'],
        'save_settings' => ['2'],
        'update_policy' => ['2', '1'],
        default => ['9', '10'],
    });
    $this->assertReset([42, 43]);
})->with('actions');

test('a new group is created and its name is unique', function (): void {
    $data = self::changes()['save_general'];
    $answer = $this->ask('save_general', ['id' => 0, 'expected_revision' => null] + $data);
    expect($answer['status'])->toBe('ok');
    expect($this->record($answer['saved_id'])['name'])->toBe('Renamed');
    expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'save'"))->toBe(['0']);

    $again = $this->change('save_general', 5, $data);
    expect([$again['status'], $again['field']])->toBe(['rejected', 'name']);
    expect($this->record(5)['name'])->toBe('Operators');
});

test('a permission change writes one type of one group', function (string $kind, int $type): void {
    $rows = "SELECT CONCAT(group_id, ':', item_id, ':', type) FROM user_auth_group_perms ORDER BY group_id, item_id, type";
    $before = $this->column($rows);
    expect($this->change('change_permissions', 5, ['perm_kind' => $kind, 'operation' => 'remove', 'item_ids' => [9]])['status'])->toBe('ok');
    expect(array_values(array_diff($before, $this->column($rows))))->toBe(['5:9:' . $type]);
    $this->assertReset([42, 43]);
    expect($this->change('change_permissions', 5, ['perm_kind' => $kind, 'operation' => 'add', 'item_ids' => [9]])['status'])->toBe('ok');
    expect($this->column($rows))->toBe($before);
})->with('kinds');

test('a membership change resets only that member', function (): void {
    $members = 'SELECT user_id FROM user_auth_group_members WHERE group_id = 5 ORDER BY user_id';
    expect($this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'remove', 'item_ids' => [42]])['status'])->toBe('ok');
    expect($this->column($members))->toBe(['43']);
    $this->assertReset([42]);
    expect($this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 42]])['status'])->toBe('ok');
    expect($this->column($members))->toBe(['1', '42', '43']);
    $this->assertReset([1, 42]);
});

test('a missing account stops the whole membership change', function (): void {
    $before = $this->state();
    $this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 999]]);
    expect($this->state())->toBe($before);
});

test('an empty selection changes nothing', function (): void {
    $before = $this->state();
    expect($this->change('change_permissions', 5, ['perm_kind' => 'graphs', 'operation' => 'add', 'item_ids' => []])['status'])->toBe('ok');
    expect($this->state())->toBe($before);
});

test('a bulk action is refused when any selected group is missing', function (string $operation): void {
    $revision = $this->revision(5);
    $before = $this->state();
    expect($this->ask('apply', ['operation' => $operation, 'revisions' => [5 => $revision, 99 => $revision], 'group_prefix' => 'Copy'])['status'])->toBe('not_found');
    expect($this->state())->toBe($before);
})->with('operations');

test('bulk actions change the selected groups and reset their members', function (): void {
    expect($this->applyTo('disable', [5])['status'])->toBe('ok');
    expect($this->column('SELECT enabled FROM user_auth_group ORDER BY id'))->toBe(['', 'on']);
    $this->assertReset([42, 43]);
    expect($this->applyTo('enable', [5])['status'])->toBe('ok');
    expect($this->column('SELECT enabled FROM user_auth_group ORDER BY id'))->toBe(['on', 'on']);

    expect($this->applyTo('delete', [5])['status'])->toBe('ok');
    expect($this->column('SELECT id FROM user_auth_group'))->toBe(['6']);
    foreach (['members', 'realm', 'perms'] as $table) {
        expect($this->column('SELECT group_id FROM user_auth_group_' . $table . ' WHERE group_id = 5'))->toBe([], $table);
    }
    expect($this->column("SELECT value FROM probe_hooks WHERE hook = 'removed'"))->toBe(['5']);
});

test('a copy takes policy grants and realms but no members', function (): void {
    expect($this->applyTo('copy', [5, 6], ['group_prefix' => 'Copy'])['status'])->toBe('ok');
    expect($this->column('SELECT name FROM user_auth_group WHERE id > 6 ORDER BY id'))->toBe(['Copy 1', 'Copy 2']);
    $copy = (int) $this->column("SELECT id FROM user_auth_group WHERE name = 'Copy 1'")[0];
    expect($this->record($copy)['description'])->toBe('First');
    expect($this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = ' . $copy))->toBe(['7']);
    expect($this->column('SELECT type FROM user_auth_group_perms WHERE group_id = ' . $copy))->toHaveCount(4);
    expect($this->column('SELECT user_id FROM user_auth_group_members WHERE group_id = ' . $copy))->toBe([]);
});

/** The groups copied before the failure stay; the failed one leaves no part of itself. */
test('a failed copy leaves no partial group and is reported', function (): void {
    $this->db->exec("INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (5, 10, 1);
        CREATE TRIGGER refuse_copy BEFORE INSERT ON user_auth_group_perms FOR EACH ROW
            IF NEW.group_id > 6 AND NEW.item_id = 10 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'; END IF");
    expect($this->applyTo('copy', [6, 5], ['group_prefix' => 'Copy']))->toBe(['status' => 'failed', 'changed' => [6], 'skipped' => []]);
    expect($this->column("SELECT CONCAT(name, ':', description) FROM user_auth_group WHERE id > 6"))->toBe(['Copy 1:Second']);
    $copy = $this->column('SELECT id FROM user_auth_group WHERE id > 6');
    expect($this->column('SELECT DISTINCT group_id FROM user_auth_group_perms WHERE group_id > 6'))->toBe($copy);
    expect($this->column('SELECT group_id FROM user_auth_group_realm WHERE group_id > 6'))->toBe([]);
});

test('a refused prefix copies nothing', function (): void {
    $before = $this->state();
    // Nineteen characters and the suffix " 1" pass the column's twenty.
    $long = $this->applyTo('copy', [5], ['group_prefix' => str_repeat('a', 19)]);
    expect([$long['status'], $long['field']])->toBe(['rejected', 'group_prefix']);
    self::assertNotSame('ok', $this->applyTo('copy', [5], ['group_prefix' => 'Copy<b>'])['status']);
    expect($this->state())->toBe($before);
});

test('an invalid setting is reported and not stored', function (): void {
    foreach (['large', '', '4', '72.5', '1e400'] as $size) {
        $answer = $this->change('save_settings', 5, ['settings' => ['title_size' => $size]]);
        expect([$answer['status'], $answer['field']])->toBe(['rejected', 'title_size'], $size);
    }
    expect($this->column("SELECT name FROM settings_user_group WHERE name = 'title_size'"))->toBe([]);
    foreach (['4.5', '72'] as $size) {
        expect($this->change('save_settings', 5, ['settings' => ['title_size' => $size]])['status'])->toBe('ok');
        expect($this->column("SELECT value FROM settings_user_group WHERE group_id = 5 AND name = 'title_size'"))->toBe([$size]);
    }
});

test('stored empty and zero settings are shown instead of defaults', function (): void {
    $names = "'show_graph_title', 'default_view_mode', 'thumbnail_section_preview'";
    $this->db->exec("INSERT INTO settings_user_group (group_id, name, value) VALUES (5, 'show_graph_title', ''), (5, 'default_view_mode', '0'), (5, 'thumbnail_section_preview', ''),
        (6, 'default_view_mode', '3'); INSERT INTO settings_user (user_id, name, value) VALUES (7, 'default_view_mode', '2')");
    expect($this->settings(5)['thumbnail_section_preview'])->toBe('');
    expect($this->settings(5)['default_view_mode'])->toBe('0');
    expect($this->settings(6)['default_view_mode'])->toBe('3', 'the row of the group asked for');
    $this->db->exec('DELETE FROM settings_user_group WHERE name IN (' . $names . ')');
    expect([$this->settings(5)['default_view_mode'], $this->settings(5)['thumbnail_section_preview']])->toBe(['1', 'on'], 'defaults, not the settings of the administrator');
});

/** User Management belongs to accounts: a group neither offers nor stores it. */
test('a group cannot grant user management', function (): void {
    expect($this->change('save_realms', 5, ['realm_ids' => [1, 8]])['status'])->toBe('ok');
    expect($this->column('SELECT realm_id FROM user_auth_group_realm WHERE group_id = 5'))->toBe(['8']);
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
    expect(array_values($checked))->toBe([8]);
});

/** A plugin refuses a save by raising an error field, as the old page allowed. */
test('a plugin can refuse a save', function (): void {
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('identityprobe_refuses', 'on')");
    $before = $this->state();
    expect($this->change('save_general', 5, self::changes()['save_general'])['status'])->toBe('rejected');
    expect($this->state())->toBe($before);
});

test('a refused membership change is not reported as done', function (): void {
    $before = $this->state();
    expect($this->change('change_permissions', 5, ['perm_kind' => 'members', 'operation' => 'add', 'item_ids' => [1, 999]])['status'])->toBe('failed');
    expect($this->state())->toBe($before);
});

/** Refused settings must not leave the fields before the bad one stored for members whose cache was kept. */
test('refused settings store nothing', function (): void {
    $before = $this->state();
    $settings = ['default_view_mode' => '2', 'min_tree_width' => '200', 'title_size' => 'large'];
    $answer = $this->change('save_settings', 5, ['settings' => $settings]);
    expect([$answer['status'], $answer['field']])->toBe(['rejected', 'title_size']);
    expect($this->state())->toBe($before);
});

test('the form of a new group offers the defaults of a group', function (): void {
    $before = $this->state();
    $new = $this->ask('find', ['id' => 0, 'tab' => 'realms']);
    expect(array_keys($new))->toBe(array_keys($this->ask('find', ['id' => 5])), 'the page reads the same answer for both');
    expect([$new['current_tab'], $new['name'], $new['revision'], $new['enabled'], $new['graph_settings'], $new['login_opts']])->toBe(['general', '', '', true, true, 1]);
    expect([$new['show_tree'], $new['show_list'], $new['show_preview'], $new['realm_sections'], $new['setting_sections']])->toBe(['1', '1', '1', [], []]);
    expect($this->ask('find', ['id' => 99])['status'])->toBe('not_found');
    expect($this->state())->toBe($before);

    $saved = $this->ask('save_general', ['id' => 0, 'data' => ['name' => 'Created'] + $new])['saved_id'];
    expect(array_map(fn(string $column): ?string => $this->record($saved)[$column], ['name', 'enabled', 'show_tree', 'login_opts']))->toBe(['Created', 'on', '1', '1']);
});

test('display and login options are the offered ones', function (): void {
    $before = $this->state();
    $data = self::changes()['save_general']['data'];
    foreach ([['show_tree' => '4'], ['show_list' => ''], ['show_preview' => 'on'], ['login_opts' => 5]] as $option) {
        $answer = $this->change('save_general', 5, ['data' => $option + $data]);
        expect([$answer['status'], $answer['message']])->toBe(['rejected', 'Select valid User Group display and login options.']);
    }
    expect($this->state())->toBe($before);
});

test('a selection or operation that is none is refused', function (): void {
    $revision = $this->revision(5);
    $before = $this->state();
    foreach ([['5'], [5, 0], [[5]]] as $ids) {
        expect(array_slice(array_values($this->ask('select', ['operation' => 'delete', 'ids' => $ids])), 0, 2))->toBe(['rejected', 'Invalid User Group selection.']);
    }
    expect($this->ask('select', ['operation' => 'delete', 'ids' => [5, 99]])['status'])->toBe('not_found');
    foreach ([['x' => $revision], [5 => $revision, 0 => $revision], [5 => null]] as $revisions) {
        expect(array_slice(array_values($this->ask('apply', ['operation' => 'delete', 'revisions' => $revisions])), 0, 2))->toBe(['rejected', 'Invalid User Group selection.']);
    }
    expect($this->ask('apply', ['operation' => 'remove', 'revisions' => [5 => $revision]])['message'])->toBe('Unsupported User Group operation.');
    expect($this->state())->toBe($before);
});

test('a group that the database refuses is not reported as saved', function (): void {
    $before = $this->state();
    $this->db->exec("CREATE TRIGGER refuse_group BEFORE UPDATE ON user_auth_group FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the fixture'");
    foreach (['save_general', 'update_policy'] as $action) {
        expect($this->change($action, 5, self::changes()[$action]))->toBe(['status' => 'failed'], $action);
        expect($this->state())->toBe($before, $action);
    }
});

/** The members of a removed group lose its rights at once. That holds for one who joins while the removal waits, too. */
test('a member who joins during the removal is reset as well', function (): void {
    expect(self::$administrator)->toBeInstanceOf(\PDO::class);
    $command = ['actor' => 7, 'action' => 'apply', 'database' => 'main', 'payload' => ['operation' => 'delete', 'revisions' => [5 => $this->revision(5)]]];
    $epoch = fn(): int => (int) $this->column('SELECT reset_perms FROM user_auth WHERE id = 3')[0];
    $before = $epoch();

    $this->db->beginTransaction();
    expect($this->column('SELECT id FROM user_auth WHERE id = 42 FOR UPDATE'))->toBe(['42']);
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

    expect($output)->toContain('"status":"ok"');
    expect([$this->column('SELECT id FROM user_auth_group WHERE id = 5'), $this->column('SELECT user_id FROM user_auth_group_members WHERE group_id = 5')])->toBe([[], []]);
    expect($epoch())->toBe($before + 1);
});

/** The fonts of a user or group stay editable; the old form drew them with the font method. */
test('font names are offered', function (): void {
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('font_method', '0')");
    $names = [];
    foreach ($this->ask('find', ['id' => 5, 'tab' => 'settings'])['setting_sections'] as $section) {
        $names = [...$names, ...array_column($section['fields'], 'name')];
    }
    expect(array_values(array_intersect($names, ['title_font', 'legend_font', 'axis_font', 'unit_font'])))->toBe(['title_font', 'legend_font', 'axis_font', 'unit_font']);
    expect($this->change('save_settings', 5, ['settings' => ['title_font' => '', 'title_size' => '10']])['status'])->toBe('ok');
    $refused = $this->change('save_settings', 5, ['settings' => ['title_font' => "bad\\font'name"]]);
    expect($refused['status'])->toBe('rejected');
});
