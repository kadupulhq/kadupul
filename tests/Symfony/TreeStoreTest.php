<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\Graphing\Domain\Tree\TreeRevision;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeAccess;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;

require_once __DIR__ . '/TreeStoreFixture.php';

pest()->extend(TreeStoreFixture::class);

test('find reads the tree and its lock holder', function (): void {
    $tree = $this->store->find(3);
    self::assertNotNull($tree);
    expect([$tree->name, $tree->published, $tree->locked, $tree->lockedDate, $tree->sortType, $tree->sequence, $tree->ownerId, $tree->modifiedBy, $tree->modifiedByName])->toBe(['Servers', true, true, '2026-03-01 00:00:00', 1, 3, self::OWNER, self::OTHER, 'other']);
    expect($tree->lockedBy(self::OTHER))->toBeTrue();
    expect($tree->lockedBy(self::OWNER))->toBeFalse();
    expect($this->store->find(4))->toBeNull();
    expect(array_keys($this->store->findMany([3, 1, 4])))->toBe([1, 3]);
    expect($this->store->findMany([]))->toBe([]);
});

test('a new tree is saved unpublished at the end and marks the trees changed', function (): void {
    $saved = $this->store->save(self::OWNER, null, '  Routers <b>  ', 2, true, null);
    $row = $this->database->fetchAssociative('SELECT name, enabled, locked, sort_type, sequence, user_id, modified_by FROM graph_tree WHERE id = ?', [$saved->id]);
    expect(array_values((array) $row))->toBe(['  Routers <b>  ', '', 0, 2, 4, self::OWNER, self::OWNER]);
    expect($saved->resort)->toBeTrue();
    self::assertNotFalse($this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_tree'"));
    expect($this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_branch'"))->toBeFalse();
    expect($this->audit[0]->action)->toBe('graphing.tree.create');
    expect($this->store->save(self::OWNER, null, 'Manual', 1, false, null)->resort)->toBeFalse();
    expect($this->checkedInTransaction)->toBe([true, true]);
});

test('invalid settings are refused before any write', function (): void {
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
    $revision = $this->store->find(2)?->revision;
    foreach ([['', 1], ['   ', 1], [str_repeat('é', 256), 1], ["Bad\0", 1], ["\xff", 1], ['Tree', 0], ['Tree', 5]] as [$name, $sort]) {
        foreach ([null, 2] as $id) {
            try {
                $this->store->save(self::OWNER, $id, $name, $sort, true, $revision);
                self::fail('Invalid tree settings were accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree'))->toBe($before);
    expect($this->checkedInTransaction)->toBe([], 'No invalid save opened a transaction.');
    expect($this->store->save(self::OWNER, 2, str_repeat('é', 255), 1, true, $revision)->id)->toBe(2);
    expect($this->database->fetchOne('SELECT name FROM graph_tree WHERE id = 2'))->toBe(str_repeat('é', 255));
});

test('saving an existing tree needs the actors lock and a current revision', function (): void {
    $tree = $this->store->find(2);
    self::assertNotNull($tree);
    $saved = $this->store->save(self::OWNER, 2, 'Network', 4, true, $tree->revision);
    expect($saved->resort)->toBeTrue();
    expect(array_values((array) $this->database->fetchAssociative('SELECT name, enabled, sort_type, sequence FROM graph_tree WHERE id = 2')))->toBe(['Network', 'on', 4, 2]);
    // Saving a sorted tree again sorts again, so a sort that failed after the commit can be retried; the list position is kept.
    expect($this->store->save(self::OWNER, 2, 'Network', 4, false, $this->store->find(2)?->revision)->resort)->toBeTrue();
    expect($this->store->save(self::OWNER, 2, 'Network', 1, false, $this->store->find(2)?->revision)->resort)->toBeFalse();
    $this->database->executeStatement('UPDATE graph_tree SET sort_type = 4 WHERE id = 2');
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
    foreach ([
        [self::OWNER, 2, 'stale', 'changed since'],
        [self::OWNER, 2, null, 'changed since'],
        [self::ADMIN, 1, $this->store->find(1)?->revision, 'Lock the tree'],
        [self::OWNER, 3, $this->store->find(3)?->revision, 'Lock the tree'],
        [self::OWNER, 99, 'x', 'Tree not found.'],
    ] as [$actor, $id, $revision, $message]) {
        try {
            $this->store->save($actor, $id, 'Changed', 1, true, $revision);
            self::fail('A refused save was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain($message);
        }
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree'))->toBe($before);
});

test('only the owner or a direct user administrator with tree permission may change a tree', function (): void {
    // Tree 3 is owned by 7 but locked by 9, who neither owns it nor holds User Management.
    $revision = $this->store->find(3)?->revision;
    $this->expectDenied(fn() => $this->store->save(self::OTHER, 3, 'Changed', 1, true, $revision));
    $this->expectDenied(fn() => $this->store->apply(self::OTHER, TreeBulkOperation::Delete, [3], [3 => (string) $revision]));
    expect($this->store->canManage(self::ADMIN, $this->store->find(3) ?? self::fail()))->toBeTrue();
    expect($this->store->canManage(self::OWNER, $this->store->find(3) ?? self::fail()))->toBeTrue();
    expect($this->store->canManage(self::OTHER, $this->store->find(3) ?? self::fail()))->toBeFalse();
    // A tree without an owner stays with user administrators, as the legacy confirmation kept it.
    $this->database->executeStatement('UPDATE graph_tree SET user_id = 0 WHERE id = 3');
    expect($this->store->canManage(self::OWNER, $this->store->find(3) ?? self::fail()))->toBeFalse();
    expect($this->store->canManage(self::ADMIN, $this->store->find(3) ?? self::fail()))->toBeTrue();
    // No account ID owns it either: without a signed-in account the ownerless tree must not count as owned.
    expect($this->store->canManage(0, $this->store->find(3) ?? self::fail()))->toBeFalse();
    $this->expectDenied(fn() => $this->store->apply(self::OWNER, TreeBulkOperation::Unlock, [3], [3 => (string) $this->store->find(3)?->revision]));
    expect((int) $this->database->fetchOne('SELECT locked FROM graph_tree WHERE id = 3'))->toBe(1);
    // A tree the account's tree permissions exclude is refused for every write, owner or not.
    $this->hidden = [2, 99];
    $this->expectDenied(fn() => $this->store->lock(self::OWNER, 99));
    $revision = $this->store->find(2)?->revision;
    $this->expectDenied(fn() => $this->store->save(self::OWNER, 2, 'Changed', 1, true, $revision));
    $this->expectDenied(fn() => $this->store->lock(self::OWNER, 2));
    $this->expectDenied(fn() => $this->store->unlock(self::OWNER, 2));
    $this->expectDenied(fn() => $this->store->move(self::OWNER, 2, 1, 2));
    $this->expectDenied(fn() => $this->store->apply(self::ADMIN, TreeBulkOperation::Publish, [1, 2], [1 => (string) $this->store->find(1)?->revision, 2 => (string) $revision]));
    expect(array_values((array) $this->database->fetchAssociative('SELECT enabled, locked, name FROM graph_tree WHERE id = 2')))->toBe(['', 1, 'Network <b>']);
    expect($this->database->fetchOne('SELECT enabled FROM graph_tree WHERE id = 1'))->toBe('on');
    expect($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);
});

test('locking refuses another users lock and only managers may lock or unlock', function (): void {
    $this->store->lock(self::ADMIN, 1);
    $row = $this->database->fetchAssociative('SELECT locked, modified_by, locked_date FROM graph_tree WHERE id = 1');
    expect([$row['locked'] ?? null, $row['modified_by'] ?? null])->toBe([1, self::ADMIN]);
    self::assertNotSame('2026-01-01 00:00:00', $row['locked_date'] ?? null);
    // Taking a lock you already hold is harmless; another user's lock is refused.
    $this->store->lock(self::ADMIN, 1);
    try {
        $this->store->lock(self::OWNER, 3);
        self::fail('Another user\'s lock was taken.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('locked');
    }
    expect($this->database->fetchOne('SELECT modified_by FROM graph_tree WHERE id = 3'))->toBe(self::OTHER);
    // Locking and unlocking follow the bulk actions' rule: the owner or direct User Management only,
    // so the account holding tree 3's lock without owning it cannot release it, nor lock another tree.
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id');
    $this->expectDenied(fn() => $this->store->unlock(self::OTHER, 3));
    $this->expectDenied(fn() => $this->store->lock(self::OTHER, 2));
    $this->expectDenied(fn() => $this->store->unlock(self::OTHER, 1));
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id'))->toBe($before);
    $this->store->unlock(self::OWNER, 3);
    expect(array_values((array) $this->database->fetchAssociative('SELECT locked, modified_by FROM graph_tree WHERE id = 3')))->toBe([0, self::OWNER]);
    $this->store->lock(self::OWNER, 3);
    expect($this->store->find(3)?->lockedBy(self::OWNER))->toBeTrue();
    // Locking leaves the editor's revision alone.
    expect($this->store->find(3)?->revision)->toBe(TreeRevision::of(['id' => 3, 'name' => 'Servers', 'enabled' => 'on', 'sort_type' => 1]));
    expect(array_map(static fn(AuditEvent $event): string => $event->action, $this->audit))->toBe(['graphing.tree.lock', 'graphing.tree.lock', 'graphing.tree.lock', 'graphing.tree.unlock', 'graphing.tree.lock', 'graphing.tree.unlock', 'graphing.tree.unlock', 'graphing.tree.lock']);
});

test('bulk actions change every selected tree or none', function (): void {
    $revisions = array_map(static fn($tree): string => $tree->revision, $this->store->findMany([1, 2, 3]));
    $this->store->apply(self::OWNER, TreeBulkOperation::Publish, [2, 3], [2 => $revisions[2], 3 => $revisions[3]]);
    expect($this->database->fetchFirstColumn('SELECT enabled FROM graph_tree WHERE id IN (2, 3) ORDER BY id'))->toBe(['on', 'on']);
    $marker = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_branch'");
    self::assertNotFalse($marker);
    $this->database->executeStatement('DELETE FROM settings');
    $this->store->apply(self::OWNER, TreeBulkOperation::Unlock, [2, 3], [2 => (string) $this->store->find(2)?->revision, 3 => (string) $this->store->find(3)?->revision]);
    expect($this->database->fetchFirstColumn('SELECT locked FROM graph_tree WHERE id IN (2, 3) ORDER BY id'))->toBe([0, 0]);
    expect($this->database->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(0, 'Unlocking does not mark the trees changed.');
    // A stale revision refuses the whole selection.
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
    try {
        $this->store->apply(self::OWNER, TreeBulkOperation::Unpublish, [2, 3], [2 => $revisions[2], 3 => (string) $this->store->find(3)?->revision]);
        self::fail('A stale selection was applied.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('changed since');
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree'))->toBe($before);
    foreach ([[[], []], [[2], []], [[2, 2], [2 => 'x']]] as [$ids, $given]) {
        try {
            $this->store->apply(self::OWNER, TreeBulkOperation::Delete, $ids, $given);
            self::fail('An invalid selection was applied.');
        } catch (\InvalidArgumentException) {
        }
    }
    $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2], [2 => (string) $this->store->find(2)?->revision]);
    expect($this->database->fetchFirstColumn('SELECT id FROM graph_tree ORDER BY id'))->toBe([1, 3]);
    expect($this->database->fetchFirstColumn('SELECT DISTINCT graph_tree_id FROM graph_tree_items'))->toBe([1]);
    expect($this->database->fetchOne("SELECT COUNT(*) FROM settings WHERE name IN ('time_last_change_tree', 'time_last_change_branch')"))->toBe(2);
});

test('a write the database did not confirm is rolled back', function (): void {
    // SQLite's RAISE(IGNORE) skips the row and reports it unchanged, as a write lost to a concurrent session would be.
    $trees = $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id');
    $items = $this->database->fetchAllAssociative('SELECT * FROM graph_tree_items ORDER BY id');
    $this->database->executeStatement('CREATE TRIGGER skip_insert BEFORE INSERT ON graph_tree BEGIN SELECT RAISE(IGNORE); END');
    // The last insert on this connection was a tree item, so the driver still reports its ID.
    expect((string) $this->database->lastInsertId())->toBe('3');
    expect(self::failure(fn() => $this->store->save(self::OWNER, null, 'Routers', 2, false, null)))->toBe('Tree creation was not confirmed.');
    $this->database->executeStatement('CREATE TRIGGER skip_delete BEFORE DELETE ON graph_tree WHEN OLD.id = 3 BEGIN SELECT RAISE(IGNORE); END');
    $revisions = array_map(static fn($tree): string => $tree->revision, $this->store->findMany([2, 3]));
    expect(self::failure(fn() => $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2, 3], [2 => $revisions[2], 3 => $revisions[3]])))->toBe('Tree delete was not confirmed.');
    // Tree 2 and its items were deleted before tree 3's delete was lost; the rollback restores them.
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id'))->toBe($trees);
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree_items ORDER BY id'))->toBe($items);
    expect($this->database->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(0);
    expect($this->database->isTransactionActive())->toBeFalse();
});

test('tree access checks the session and the trees realm before reading and again inside a write', function (): void {
    foreach ([
        "CREATE TABLE user_auth_x (id INTEGER PRIMARY KEY, username TEXT NOT NULL DEFAULT '', enabled TEXT DEFAULT 'on', locked TEXT DEFAULT '', must_change_password TEXT DEFAULT '')",
        'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)',
        'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)',
        'CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->database->executeStatement('DROP TABLE user_auth');
    $this->database->executeStatement('ALTER TABLE user_auth_x RENAME TO user_auth');
    // Account 7 holds the console (8) and Trees (4) realms; account 9 only Trees.
    $this->database->executeStatement("INSERT INTO user_auth (id, username) VALUES (7, 'owner'), (9, 'other')");
    $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (8, 7)');
    $signedIn = null;
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(static function () use (&$signedIn): ?Actor {
        return $signedIn;
    });
    $access = new DbalTreeAccess($console, $this->database);
    $denied = static function (\Closure $check): ?bool {
        try {
            $check();
        } catch (TreeAccessDenied $error) {
            return $error->unauthenticated;
        }
        return null;
    };

    expect($denied(fn() => $access->authorize()))->toBeTrue('no session is unauthenticated');
    $signedIn = new Actor(9, 'other');
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 9');
    expect($denied(fn() => $access->authorize()))->toBeFalse('a session without the Trees realm is refused');
    $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (4, 9)');
    expect($access->authorize())->toBe($signedIn);

    // A write rechecks inside its transaction: the same session, still signed in, with the console realm too.
    try {
        $access->assertCurrent(9);
        self::fail('A write check ran outside a transaction.');
    } catch (\LogicException) {
    }
    $this->database->beginTransaction();
    try {
        expect($denied(fn() => $access->assertCurrent(9)))->toBeFalse('the Trees realm alone does not allow a write');
        $signedIn = new Actor(7, 'owner');
        expect($denied(fn() => $access->assertCurrent(7)))->toBeNull();
        // Account 9 may write trees too, but the form was opened by another session.
        $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (8, 9)');
        expect($denied(fn() => $access->assertCurrent(9)))->toBeFalse('a form opened by another account is refused');
        $signedIn = null;
        expect($denied(fn() => $access->assertCurrent(7)))->toBeTrue('a session that ended is unauthenticated');
    } finally {
        $this->database->rollBack();
    }
});

test('moving swaps neighbours and refuses a stale or edge position', function (): void {
    $this->store->move(self::OWNER, 3, -1, 3);
    expect($this->order())->toBe([1, 3, 2]);
    $before = $this->order();
    foreach ([[3, -1, 3, 'order changed'], [1, -1, 1, 'Invalid tree order.'], [2, 1, 3, 'Invalid tree order.'], [3, 2, 2, 'Invalid tree order.'], [99, 1, 1, 'Tree not found.']] as [$id, $offset, $sequence, $message]) {
        try {
            $this->store->move(self::OWNER, $id, $offset, $sequence);
            self::fail('A refused move was applied.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain($message);
        }
    }
    expect($this->order())->toBe($before);
    // Zero and duplicate positions, which legacy repaired before swapping, are renumbered.
    $this->database->executeStatement('UPDATE graph_tree SET sequence = 0');
    $this->store->move(self::OWNER, 1, 1, 0);
    expect($this->order())->toBe([2, 1, 3]);
    expect($this->database->fetchFirstColumn('SELECT sequence FROM graph_tree ORDER BY sequence'))->toBe([1, 2, 3]);
});

test('sorting by name renumbers every tree', function (): void {
    $this->store->sortByName(self::OWNER, true);
    expect($this->order())->toBe([3, 2, 1]);
    $this->store->sortByName(self::OWNER, false);
    expect($this->order())->toBe([1, 2, 3]);
    expect(array_map(static fn(AuditEvent $event): string => $event->action, $this->audit))->toBe(['graphing.tree.sort-desc', 'graphing.tree.sort-asc']);
});

test('a revoked actor writes nothing', function (): void {
    $this->revoked = true;
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
    $this->expectDenied(fn() => $this->store->save(self::OWNER, null, 'New', 1, false, null));
    $this->expectDenied(fn() => $this->store->lock(self::OWNER, 1));
    $this->expectDenied(fn() => $this->store->sortByName(self::OWNER, false));
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_tree'))->toBe($before);
    expect($this->database->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(0);
});

test('tree permissions follow the user and group policies', function (): void {
    foreach ([
        "CREATE TABLE user_auth_x (id INTEGER PRIMARY KEY, policy_trees INT NOT NULL DEFAULT 1)",
        'CREATE TABLE IF NOT EXISTS user_auth_perms (user_id INT, item_id INT, type INT)',
        "CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT DEFAULT 'on', policy_trees INT NOT NULL DEFAULT 1)",
        'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)',
        'CREATE TABLE IF NOT EXISTS user_auth_group_perms (group_id INT, item_id INT, type INT)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->database->executeStatement('DROP TABLE user_auth');
    $this->database->executeStatement('ALTER TABLE user_auth_x RENAME TO user_auth');
    // 1 allows all but tree 2; 7 denies all but tree 3; 9 denies all, but its enabled group allows all but tree 1 and a disabled group allows tree 1.
    $this->database->executeStatement('INSERT INTO user_auth VALUES (1, 1), (7, 2), (9, 2), (10, 0)');
    $this->database->executeStatement('INSERT INTO user_auth_perms VALUES (1, 2, 2), (7, 3, 2), (7, 2, 1), (9, 1, 2)');
    $this->database->executeStatement("INSERT INTO user_auth_group VALUES (1, 'on', 1), (2, '', 1)");
    $this->database->executeStatement('INSERT INTO user_auth_group_members VALUES (1, 9), (2, 9), (2, 10)');
    $this->database->executeStatement('INSERT INTO user_auth_group_perms VALUES (1, 1, 2)');
    $access = new DbalTreeAccess($this->createMock(ConsoleAccess::class), $this->database);
    $allowed = [];
    foreach ([1, 7, 9, 10, 0] as $actor) {
        foreach ([1, 2, 3] as $tree) {
            if ($access->allowsTree($actor, $tree)) {
                $allowed[$actor][] = $tree;
            }
        }
    }
    // User 9's own exception for tree 1 is a type-2 tree row, so its deny policy allows tree 1 too.
    expect($allowed)->toBe([1 => [1, 3], 7 => [3], 9 => [1, 2, 3]]);
    expect($access->allowsTree(1, 0))->toBeFalse();
});

test('deleting a tree cleans external references and preserves other trees', function (): void {
    $this->database->executeStatement('INSERT INTO settings_tree VALUES (7, 1, 1), (7, 2, 0), (9, 3, 1)');
    $this->database->executeStatement('INSERT INTO user_auth_perms VALUES (7, 2, 2), (7, 2, 1), (7, 1, 2)');
    $this->database->executeStatement('INSERT INTO user_auth_group_perms VALUES (4, 2, 2), (4, 2, 3), (4, 1, 2)');
    $this->database->executeStatement("INSERT INTO settings_user VALUES (7, 'default_tree_id', '2'), (8, 'default_tree_id', '1'), (7, 'selected_theme', '2')");
    $this->database->executeStatement("INSERT INTO settings_user_group VALUES (4, 'default_tree_id', '2'), (5, 'default_tree_id', '1')");
    $this->database->executeStatement("INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, enabled) VALUES (1, 'Deleted Tree Rule', 2, 3, 'on'), (2, 'Kept Tree Rule', 1, 1, 'on')");
    $this->database->executeStatement('INSERT INTO reports_items (id, report_id, tree_id, branch_id) VALUES (1, 10, 2, 3), (2, 10, 1, 1)');

    $revision = (string) $this->store->find(2)?->revision;
    $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2], [2 => $revision]);

    expect(array_map('strval', $this->database->fetchFirstColumn('SELECT graph_tree_item_id FROM settings_tree ORDER BY graph_tree_item_id')))->toBe(['1']);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT user_id, item_id, type FROM user_auth_perms ORDER BY item_id, type'),
    ))->toBe([['7', '1', '2'], ['7', '2', '1']]);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT group_id, item_id, type FROM user_auth_group_perms ORDER BY item_id, type'),
    ))->toBe([['4', '1', '2'], ['4', '2', '3']]);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT user_id, name, value FROM settings_user ORDER BY user_id, name'),
    ))->toBe([['7', 'selected_theme', '2'], ['8', 'default_tree_id', '1']]);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT group_id, name, value FROM settings_user_group ORDER BY group_id'),
    ))->toBe([['5', 'default_tree_id', '1']]);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT id, tree_id, tree_item_id, enabled FROM automation_tree_rules ORDER BY id'),
    ))->toBe([['1', '0', '0', ''], ['2', '1', '1', 'on']]);
    expect(array_map(
        static fn(array $r): array => array_map('strval', array_values($r)),
        $this->database->fetchAllAssociative('SELECT id, tree_id, branch_id FROM reports_items ORDER BY id'),
    ))->toBe([['1', '0', '0'], ['2', '1', '1']]);
});
