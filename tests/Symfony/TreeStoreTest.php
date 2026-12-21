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
use PHPUnit\Framework\TestCase;

final class TreeStoreTest extends TestCase
{
    private const int OWNER = 7;
    private const int ADMIN = 1;
    private const int OTHER = 9;

    private Connection $database;
    private DbalTreeStore $store;
    private bool $revoked = false;
    /** @var list<int> trees the actor's tree permissions exclude */
    private array $hidden = [];
    /** @var list<bool> */
    private array $checkedInTransaction = [];
    /** @var list<AuditEvent> */
    private array $audit = [];

    /** An in-memory database with the cacti.sql columns the store reads and writes, and three trees. */
    public static function database(): Connection
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            // enabled is char(2) in cacti.sql; the CHECK makes SQLite refuse what strict MySQL refuses.
            "CREATE TABLE graph_tree (id INTEGER PRIMARY KEY AUTOINCREMENT, enabled TEXT DEFAULT 'on' CHECK (length(enabled) <= 2), locked INT DEFAULT 0, locked_date TEXT DEFAULT '0000-00-00 00:00:00',
                sort_type INT NOT NULL DEFAULT 1, name TEXT NOT NULL DEFAULT '', sequence INT DEFAULT 1, user_id INT DEFAULT 1,
                last_modified TEXT NOT NULL DEFAULT '0000-00-00 00:00:00', modified_by INT DEFAULT 1)",
            'CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY AUTOINCREMENT, parent INT DEFAULT NULL, position INT DEFAULT NULL, graph_tree_id INT NOT NULL DEFAULT 0, title TEXT DEFAULT NULL)',
            "CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')",
            'CREATE TABLE settings_tree (user_id INT NOT NULL, graph_tree_item_id INT NOT NULL, status INT NOT NULL DEFAULT 0, PRIMARY KEY (user_id, graph_tree_item_id))',
            "CREATE TABLE settings_user (user_id INT NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL DEFAULT '', PRIMARY KEY (user_id, name))",
            "CREATE TABLE settings_user_group (group_id INT NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL DEFAULT '', PRIMARY KEY (group_id, name))",
            "CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', tree_id INT NOT NULL DEFAULT 0, tree_item_id INT NOT NULL DEFAULT 0, enabled TEXT DEFAULT '')",
            'CREATE TABLE reports_items (id INTEGER PRIMARY KEY AUTOINCREMENT, report_id INT NOT NULL DEFAULT 0, tree_id INT NOT NULL DEFAULT 0, branch_id INT NOT NULL DEFAULT 0)',
            "CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT NOT NULL DEFAULT '')",
            'CREATE TABLE user_auth_perms (user_id INT NOT NULL, item_id INT NOT NULL, type INT NOT NULL, PRIMARY KEY (user_id, item_id, type))',
            'CREATE TABLE user_auth_group_perms (group_id INT NOT NULL, item_id INT NOT NULL, type INT NOT NULL, PRIMARY KEY (group_id, item_id, type))',
            'CREATE TABLE user_auth_realm (realm_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (realm_id, user_id))',
            "INSERT INTO user_auth VALUES (1, 'admin'), (7, 'owner'), (9, 'other')",
            'INSERT INTO user_auth_realm VALUES (1, 1), (4, 7), (4, 9)',
            "INSERT INTO graph_tree (id, enabled, locked, locked_date, sort_type, name, sequence, user_id, modified_by) VALUES
                (1, 'on', 0, '2026-01-01 00:00:00', 1, 'Default Tree', 1, 1, 1),
                (2, '', 1, '2026-02-01 00:00:00', 2, 'Network <b>', 2, 7, 7),
                (3, 'on', 1, '2026-03-01 00:00:00', 1, 'Servers', 3, 7, 9)",
            "INSERT INTO graph_tree_items (graph_tree_id, parent, position, title) VALUES (1, 0, 1, 'Root'), (2, 0, 1, 'Core'), (2, 2, 1, 'Edge')",
        ] as $statement) {
            $database->executeStatement($statement);
        }
        return $database;
    }

    protected function setUp(): void
    {
        $this->database = self::database();
        $access = $this->createMock(TreeAccess::class);
        $access->method('assertCurrent')->willReturnCallback(function (): void {
            $this->checkedInTransaction[] = $this->database->isTransactionActive();
            if ($this->revoked) {
                throw new TreeAccessDenied(false);
            }
        });
        $access->method('allowsTree')->willReturnCallback(fn(int $actor, int $tree): bool => !in_array($tree, $this->hidden, true));
        $audit = $this->createMock(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $this->store = new DbalTreeStore($this->database, $access, $audit, $configuration);
    }

    public function testFindReadsTheTreeAndItsLockHolder(): void
    {
        $tree = $this->store->find(3);
        self::assertNotNull($tree);
        self::assertSame(['Servers', true, true, '2026-03-01 00:00:00', 1, 3, self::OWNER, self::OTHER, 'other'], [$tree->name, $tree->published, $tree->locked, $tree->lockedDate, $tree->sortType, $tree->sequence, $tree->ownerId, $tree->modifiedBy, $tree->modifiedByName]);
        self::assertTrue($tree->lockedBy(self::OTHER));
        self::assertFalse($tree->lockedBy(self::OWNER));
        self::assertNull($this->store->find(4));
        self::assertSame([1, 3], array_keys($this->store->findMany([3, 1, 4])));
        self::assertSame([], $this->store->findMany([]));
    }

    public function testANewTreeIsSavedUnpublishedAtTheEndAndMarksTheTreesChanged(): void
    {
        $saved = $this->store->save(self::OWNER, null, '  Routers <b>  ', 2, true, null);
        $row = $this->database->fetchAssociative('SELECT name, enabled, locked, sort_type, sequence, user_id, modified_by FROM graph_tree WHERE id = ?', [$saved->id]);
        self::assertSame(['  Routers <b>  ', '', 0, 2, 4, self::OWNER, self::OWNER], array_values((array) $row));
        self::assertTrue($saved->resort);
        self::assertNotFalse($this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_tree'"));
        self::assertFalse($this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_branch'"));
        self::assertSame('graphing.tree.create', $this->audit[0]->action);
        self::assertFalse($this->store->save(self::OWNER, null, 'Manual', 1, false, null)->resort);
        self::assertSame([true, true], $this->checkedInTransaction);
    }

    public function testInvalidSettingsAreRefusedBeforeAnyWrite(): void
    {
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
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_tree'));
        self::assertSame([], $this->checkedInTransaction, 'No invalid save opened a transaction.');
        self::assertSame(2, $this->store->save(self::OWNER, 2, str_repeat('é', 255), 1, true, $revision)->id);
        self::assertSame(str_repeat('é', 255), $this->database->fetchOne('SELECT name FROM graph_tree WHERE id = 2'));
    }

    public function testSavingAnExistingTreeNeedsTheActorsLockAndACurrentRevision(): void
    {
        $tree = $this->store->find(2);
        self::assertNotNull($tree);
        $saved = $this->store->save(self::OWNER, 2, 'Network', 4, true, $tree->revision);
        self::assertTrue($saved->resort);
        self::assertSame(['Network', 'on', 4, 2], array_values((array) $this->database->fetchAssociative('SELECT name, enabled, sort_type, sequence FROM graph_tree WHERE id = 2')));
        // Saving a sorted tree again sorts again, so a sort that failed after the commit can be retried; the list position is kept.
        self::assertTrue($this->store->save(self::OWNER, 2, 'Network', 4, false, $this->store->find(2)?->revision)->resort);
        self::assertFalse($this->store->save(self::OWNER, 2, 'Network', 1, false, $this->store->find(2)?->revision)->resort);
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
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_tree'));
    }

    public function testOnlyTheOwnerOrADirectUserAdministratorWithTreePermissionMayChangeATree(): void
    {
        // Tree 3 is owned by 7 but locked by 9, who neither owns it nor holds User Management.
        $revision = $this->store->find(3)?->revision;
        $this->expectDenied(fn() => $this->store->save(self::OTHER, 3, 'Changed', 1, true, $revision));
        $this->expectDenied(fn() => $this->store->apply(self::OTHER, TreeBulkOperation::Delete, [3], [3 => (string) $revision]));
        self::assertTrue($this->store->canManage(self::ADMIN, $this->store->find(3) ?? self::fail()));
        self::assertTrue($this->store->canManage(self::OWNER, $this->store->find(3) ?? self::fail()));
        self::assertFalse($this->store->canManage(self::OTHER, $this->store->find(3) ?? self::fail()));
        // A tree without an owner stays with user administrators, as the legacy confirmation kept it.
        $this->database->executeStatement('UPDATE graph_tree SET user_id = 0 WHERE id = 3');
        self::assertFalse($this->store->canManage(self::OWNER, $this->store->find(3) ?? self::fail()));
        self::assertTrue($this->store->canManage(self::ADMIN, $this->store->find(3) ?? self::fail()));
        // No account ID owns it either: without a signed-in account the ownerless tree must not count as owned.
        self::assertFalse($this->store->canManage(0, $this->store->find(3) ?? self::fail()));
        $this->expectDenied(fn() => $this->store->apply(self::OWNER, TreeBulkOperation::Unlock, [3], [3 => (string) $this->store->find(3)?->revision]));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT locked FROM graph_tree WHERE id = 3'));
        // A tree the account's tree permissions exclude is refused for every write, owner or not.
        $this->hidden = [2, 99];
        $this->expectDenied(fn() => $this->store->lock(self::OWNER, 99));
        $revision = $this->store->find(2)?->revision;
        $this->expectDenied(fn() => $this->store->save(self::OWNER, 2, 'Changed', 1, true, $revision));
        $this->expectDenied(fn() => $this->store->lock(self::OWNER, 2));
        $this->expectDenied(fn() => $this->store->unlock(self::OWNER, 2));
        $this->expectDenied(fn() => $this->store->move(self::OWNER, 2, 1, 2));
        $this->expectDenied(fn() => $this->store->apply(self::ADMIN, TreeBulkOperation::Publish, [1, 2], [1 => (string) $this->store->find(1)?->revision, 2 => (string) $revision]));
        self::assertSame(['', 1, 'Network <b>'], array_values((array) $this->database->fetchAssociative('SELECT enabled, locked, name FROM graph_tree WHERE id = 2')));
        self::assertSame('on', $this->database->fetchOne('SELECT enabled FROM graph_tree WHERE id = 1'));
        self::assertSame(AuditEvent::FAILED, $this->audit[array_key_last($this->audit)]->outcome);
    }

    public function testLockingRefusesAnotherUsersLockAndOnlyManagersMayLockOrUnlock(): void
    {
        $this->store->lock(self::ADMIN, 1);
        $row = $this->database->fetchAssociative('SELECT locked, modified_by, locked_date FROM graph_tree WHERE id = 1');
        self::assertSame([1, self::ADMIN], [$row['locked'] ?? null, $row['modified_by'] ?? null]);
        self::assertNotSame('2026-01-01 00:00:00', $row['locked_date'] ?? null);
        // Taking a lock you already hold is harmless; another user's lock is refused.
        $this->store->lock(self::ADMIN, 1);
        try {
            $this->store->lock(self::OWNER, 3);
            self::fail('Another user\'s lock was taken.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('locked', $error->getMessage());
        }
        self::assertSame(self::OTHER, $this->database->fetchOne('SELECT modified_by FROM graph_tree WHERE id = 3'));
        // Locking and unlocking follow the bulk actions' rule: the owner or direct User Management only,
        // so the account holding tree 3's lock without owning it cannot release it, nor lock another tree.
        $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id');
        $this->expectDenied(fn() => $this->store->unlock(self::OTHER, 3));
        $this->expectDenied(fn() => $this->store->lock(self::OTHER, 2));
        $this->expectDenied(fn() => $this->store->unlock(self::OTHER, 1));
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id'));
        $this->store->unlock(self::OWNER, 3);
        self::assertSame([0, self::OWNER], array_values((array) $this->database->fetchAssociative('SELECT locked, modified_by FROM graph_tree WHERE id = 3')));
        $this->store->lock(self::OWNER, 3);
        self::assertTrue($this->store->find(3)?->lockedBy(self::OWNER));
        // Locking leaves the editor's revision alone.
        self::assertSame(TreeRevision::of(['id' => 3, 'name' => 'Servers', 'enabled' => 'on', 'sort_type' => 1]), $this->store->find(3)?->revision);
        self::assertSame(
            ['graphing.tree.lock', 'graphing.tree.lock', 'graphing.tree.lock', 'graphing.tree.unlock', 'graphing.tree.lock', 'graphing.tree.unlock', 'graphing.tree.unlock', 'graphing.tree.lock'],
            array_map(static fn(AuditEvent $event): string => $event->action, $this->audit),
        );
    }

    public function testBulkActionsChangeEverySelectedTreeOrNone(): void
    {
        $revisions = array_map(static fn($tree): string => $tree->revision, $this->store->findMany([1, 2, 3]));
        $this->store->apply(self::OWNER, TreeBulkOperation::Publish, [2, 3], [2 => $revisions[2], 3 => $revisions[3]]);
        self::assertSame(['on', 'on'], $this->database->fetchFirstColumn('SELECT enabled FROM graph_tree WHERE id IN (2, 3) ORDER BY id'));
        $marker = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'time_last_change_branch'");
        self::assertNotFalse($marker);
        $this->database->executeStatement('DELETE FROM settings');
        $this->store->apply(self::OWNER, TreeBulkOperation::Unlock, [2, 3], [2 => (string) $this->store->find(2)?->revision, 3 => (string) $this->store->find(3)?->revision]);
        self::assertSame([0, 0], $this->database->fetchFirstColumn('SELECT locked FROM graph_tree WHERE id IN (2, 3) ORDER BY id'));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM settings'), 'Unlocking does not mark the trees changed.');
        // A stale revision refuses the whole selection.
        $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
        try {
            $this->store->apply(self::OWNER, TreeBulkOperation::Unpublish, [2, 3], [2 => $revisions[2], 3 => (string) $this->store->find(3)?->revision]);
            self::fail('A stale selection was applied.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_tree'));
        foreach ([[[], []], [[2], []], [[2, 2], [2 => 'x']]] as [$ids, $given]) {
            try {
                $this->store->apply(self::OWNER, TreeBulkOperation::Delete, $ids, $given);
                self::fail('An invalid selection was applied.');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2], [2 => (string) $this->store->find(2)?->revision]);
        self::assertSame([1, 3], $this->database->fetchFirstColumn('SELECT id FROM graph_tree ORDER BY id'));
        self::assertSame([1], $this->database->fetchFirstColumn('SELECT DISTINCT graph_tree_id FROM graph_tree_items'));
        self::assertSame(2, $this->database->fetchOne("SELECT COUNT(*) FROM settings WHERE name IN ('time_last_change_tree', 'time_last_change_branch')"));
    }

    public function testAWriteTheDatabaseDidNotConfirmIsRolledBack(): void
    {
        // SQLite's RAISE(IGNORE) skips the row and reports it unchanged, as a write lost to a concurrent session would be.
        $trees = $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id');
        $items = $this->database->fetchAllAssociative('SELECT * FROM graph_tree_items ORDER BY id');
        $this->database->executeStatement('CREATE TRIGGER skip_insert BEFORE INSERT ON graph_tree BEGIN SELECT RAISE(IGNORE); END');
        // The last insert on this connection was a tree item, so the driver still reports its ID.
        self::assertSame('3', (string) $this->database->lastInsertId());
        self::assertSame('Tree creation was not confirmed.', self::failure(fn() => $this->store->save(self::OWNER, null, 'Routers', 2, false, null)));
        $this->database->executeStatement('CREATE TRIGGER skip_delete BEFORE DELETE ON graph_tree WHEN OLD.id = 3 BEGIN SELECT RAISE(IGNORE); END');
        $revisions = array_map(static fn($tree): string => $tree->revision, $this->store->findMany([2, 3]));
        self::assertSame('Tree delete was not confirmed.', self::failure(fn() => $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2, 3], [2 => $revisions[2], 3 => $revisions[3]])));
        // Tree 2 and its items were deleted before tree 3's delete was lost; the rollback restores them.
        self::assertSame($trees, $this->database->fetchAllAssociative('SELECT * FROM graph_tree ORDER BY id'));
        self::assertSame($items, $this->database->fetchAllAssociative('SELECT * FROM graph_tree_items ORDER BY id'));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM settings'));
        self::assertFalse($this->database->isTransactionActive());
    }

    public function testTreeAccessChecksTheSessionAndTheTreesRealmBeforeReadingAndAgainInsideAWrite(): void
    {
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

        self::assertTrue($denied(fn() => $access->authorize()), 'no session is unauthenticated');
        $signedIn = new Actor(9, 'other');
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 9');
        self::assertFalse($denied(fn() => $access->authorize()), 'a session without the Trees realm is refused');
        $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (4, 9)');
        self::assertSame($signedIn, $access->authorize());

        // A write rechecks inside its transaction: the same session, still signed in, with the console realm too.
        try {
            $access->assertCurrent(9);
            self::fail('A write check ran outside a transaction.');
        } catch (\LogicException) {
        }
        $this->database->beginTransaction();
        try {
            self::assertFalse($denied(fn() => $access->assertCurrent(9)), 'the Trees realm alone does not allow a write');
            $signedIn = new Actor(7, 'owner');
            self::assertNull($denied(fn() => $access->assertCurrent(7)));
            // Account 9 may write trees too, but the form was opened by another session.
            $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (8, 9)');
            self::assertFalse($denied(fn() => $access->assertCurrent(9)), 'a form opened by another account is refused');
            $signedIn = null;
            self::assertTrue($denied(fn() => $access->assertCurrent(7)), 'a session that ended is unauthenticated');
        } finally {
            $this->database->rollBack();
        }
    }

    public function testMovingSwapsNeighboursAndRefusesAStaleOrEdgePosition(): void
    {
        $this->store->move(self::OWNER, 3, -1, 3);
        self::assertSame([1, 3, 2], $this->order());
        $before = $this->order();
        foreach ([[3, -1, 3, 'order changed'], [1, -1, 1, 'Invalid tree order.'], [2, 1, 3, 'Invalid tree order.'], [3, 2, 2, 'Invalid tree order.'], [99, 1, 1, 'Tree not found.']] as [$id, $offset, $sequence, $message]) {
            try {
                $this->store->move(self::OWNER, $id, $offset, $sequence);
                self::fail('A refused move was applied.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        self::assertSame($before, $this->order());
        // Zero and duplicate positions, which legacy repaired before swapping, are renumbered.
        $this->database->executeStatement('UPDATE graph_tree SET sequence = 0');
        $this->store->move(self::OWNER, 1, 1, 0);
        self::assertSame([2, 1, 3], $this->order());
        self::assertSame([1, 2, 3], $this->database->fetchFirstColumn('SELECT sequence FROM graph_tree ORDER BY sequence'));
    }

    public function testSortingByNameRenumbersEveryTree(): void
    {
        $this->store->sortByName(self::OWNER, true);
        self::assertSame([3, 2, 1], $this->order());
        $this->store->sortByName(self::OWNER, false);
        self::assertSame([1, 2, 3], $this->order());
        self::assertSame(['graphing.tree.sort-desc', 'graphing.tree.sort-asc'], array_map(static fn(AuditEvent $event): string => $event->action, $this->audit));
    }

    public function testARevokedActorWritesNothing(): void
    {
        $this->revoked = true;
        $before = $this->database->fetchAllAssociative('SELECT * FROM graph_tree');
        $this->expectDenied(fn() => $this->store->save(self::OWNER, null, 'New', 1, false, null));
        $this->expectDenied(fn() => $this->store->lock(self::OWNER, 1));
        $this->expectDenied(fn() => $this->store->sortByName(self::OWNER, false));
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_tree'));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM settings'));
    }

    public function testTreePermissionsFollowTheUserAndGroupPolicies(): void
    {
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
        self::assertSame([1 => [1, 3], 7 => [3], 9 => [1, 2, 3]], $allowed);
        self::assertFalse($access->allowsTree(1, 0));
    }

    public function testDeletingATreeCleansExternalReferencesAndPreservesOtherTrees(): void
    {
        $this->database->executeStatement('INSERT INTO settings_tree VALUES (7, 1, 1), (7, 2, 0), (9, 3, 1)');
        $this->database->executeStatement('INSERT INTO user_auth_perms VALUES (7, 2, 2), (7, 2, 1), (7, 1, 2)');
        $this->database->executeStatement('INSERT INTO user_auth_group_perms VALUES (4, 2, 2), (4, 2, 3), (4, 1, 2)');
        $this->database->executeStatement("INSERT INTO settings_user VALUES (7, 'default_tree_id', '2'), (8, 'default_tree_id', '1'), (7, 'selected_theme', '2')");
        $this->database->executeStatement("INSERT INTO settings_user_group VALUES (4, 'default_tree_id', '2'), (5, 'default_tree_id', '1')");
        $this->database->executeStatement("INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, enabled) VALUES (1, 'Deleted Tree Rule', 2, 3, 'on'), (2, 'Kept Tree Rule', 1, 1, 'on')");
        $this->database->executeStatement('INSERT INTO reports_items (id, report_id, tree_id, branch_id) VALUES (1, 10, 2, 3), (2, 10, 1, 1)');

        $revision = (string) $this->store->find(2)?->revision;
        $this->store->apply(self::OWNER, TreeBulkOperation::Delete, [2], [2 => $revision]);

        self::assertSame(['1'], array_map('strval', $this->database->fetchFirstColumn('SELECT graph_tree_item_id FROM settings_tree ORDER BY graph_tree_item_id')));
        self::assertSame([['7', '1', '2'], ['7', '2', '1']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT user_id, item_id, type FROM user_auth_perms ORDER BY item_id, type'),
        ));
        self::assertSame([['4', '1', '2'], ['4', '2', '3']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT group_id, item_id, type FROM user_auth_group_perms ORDER BY item_id, type'),
        ));
        self::assertSame([['7', 'selected_theme', '2'], ['8', 'default_tree_id', '1']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT user_id, name, value FROM settings_user ORDER BY user_id, name'),
        ));
        self::assertSame([['5', 'default_tree_id', '1']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT group_id, name, value FROM settings_user_group ORDER BY group_id'),
        ));
        self::assertSame([['1', '0', '0', ''], ['2', '1', '1', 'on']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT id, tree_id, tree_item_id, enabled FROM automation_tree_rules ORDER BY id'),
        ));
        self::assertSame([['1', '0', '0'], ['2', '1', '1']], array_map(
            static fn(array $r): array => array_map('strval', array_values($r)),
            $this->database->fetchAllAssociative('SELECT id, tree_id, branch_id FROM reports_items ORDER BY id'),
        ));
    }

    /** @return list<int> tree IDs in display order */
    private function order(): array
    {
        return array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM graph_tree ORDER BY sequence, id'));
    }

    /** The message of the runtime failure a write reports; a write that succeeds fails the test. */
    private static function failure(\Closure $write): string
    {
        try {
            $write();
        } catch (\RuntimeException $error) {
            if (!$error instanceof \PHPUnit\Framework\Exception) {
                return $error->getMessage();
            }
            throw $error;
        }
        self::fail('An unconfirmed write was reported as done.');
    }

    private function expectDenied(\Closure $write): void
    {
        try {
            $write();
            self::fail('A denied write was accepted.');
        } catch (TreeAccessDenied) {
        }
    }
}
