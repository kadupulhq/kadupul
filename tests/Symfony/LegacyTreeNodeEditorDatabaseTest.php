<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyTreeNodeEditor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\Fixtures\ShippedTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the tree editor decides from the stored tree items before it starts a worker. */
final class LegacyTreeNodeEditorDatabaseTest extends TestCase
{
    use ShippedTables;

    private const string HIGHEST = '18446744073709551615';

    private Connection $database;

    protected function setUp(): void
    {
        $this->database = $this->shippedTables(['graph_tree_items']);
        $this->database->executeStatement("INSERT INTO graph_tree_items (id, graph_tree_id, title, host_id, site_id, local_graph_id) VALUES
            (21, 2, 'Core', 0, 0, 0), (22, 2, '', 7, 0, 0), (23, 2, '', 0, 3, 0), (24, 2, '', 0, 0, 100), (25, 2, '', 0, NULL, 0), (" . self::HIGHEST . ", 65535, 'Last', 0, 0, 0)");
    }

    /** @return iterable<string, array{string, int, ?string}> an item, its tree and its node */
    public static function items(): iterable
    {
        yield 'a branch' => ['21', 2, 'tbranch:21'];
        yield 'a device' => ['22', 2, 'tbranch:22_thost:7'];
        yield 'a site' => ['23', 2, 'tbranch:23_tsite:3'];
        yield 'a graph' => ['24', 2, 'tbranch:24_tgraph:100'];
        yield 'a branch without a site' => ['25', 2, 'tbranch:25'];
        yield 'the highest item of the highest tree' => [self::HIGHEST, 65535, 'tbranch:' . self::HIGHEST];
        yield 'no item' => ['99', 0, null];
    }

    #[DataProvider('items')]
    public function testAnItemIsNamedInItsOwnTreeOnly(string $id, int $tree, ?string $node): void
    {
        $editor = $this->editor();
        self::assertSame($tree, $editor->treeOf(1, $id));
        self::assertSame($node, $editor->nodeIdInTree(1, $tree, $id));
        self::assertNull($editor->nodeIdInTree(1, 3, $id));
    }

    public function testUnreadableItemsAreAFailureAndNotAMissingItem(): void
    {
        $this->database->executeStatement('DROP TABLE graph_tree_items');
        $editor = $this->editor();
        foreach ([static fn(): int => $editor->treeOf(1, '21'), static fn(): ?string => $editor->nodeIdInTree(1, 2, '21')] as $read) {
            try {
                $read();
                self::fail('The failed read was answered.');
            } catch (TableNotFoundException) {
                self::assertTrue($this->database->isConnected());
            }
        }
    }

    public function testATreeIsVisibleOnlyToAnAccountItIsSharedWith(): void
    {
        $editor = $this->editor();
        self::assertTrue($editor->canView(1, 2));
        foreach ([[1, 3], [2, 2], [0, 2], [1, 0]] as [$actor, $tree]) {
            self::assertFalse($editor->canView($actor, $tree), "$actor, $tree");
        }
    }

    public function testOnlyTheAccountThatLockedAManagedTreeOnThePrimaryCollectorEditsIt(): void
    {
        self::assertTrue($this->editor()->holdsEditingLock(1, 2));
        // Without the setting this is the only collector.
        self::assertTrue($this->editor([])->holdsEditingLock(1, 2));
        self::assertFalse($this->editor()->holdsEditingLock(1, 3), 'no such tree');
        self::assertFalse($this->editor(managed: false)->holdsEditingLock(1, 2), 'a tree of someone else');
        self::assertFalse($this->editor(lockedBy: 5)->holdsEditingLock(1, 2), 'locked by someone else');
        self::assertFalse($this->editor(lockedBy: 0)->holdsEditingLock(1, 2), 'not locked');
        $this->expectExceptionObject(new \RuntimeException('Trees must be changed on the primary collector.'));
        $this->editor(['collector_id' => '2'])->holdsEditingLock(1, 2);
    }

    /** @param array<string, mixed> $configured */
    private function editor(array $configured = ['collector_id' => '1'], bool $managed = true, int $lockedBy = 1): LegacyTreeNodeEditor
    {
        $access = $this->createStub(TreeAccess::class);
        $access->method('allowsTree')->willReturnCallback(static fn(int $actor, int $tree): bool => in_array($tree, [0, 2], true) && $actor < 2);
        $store = $this->createStub(TreeStore::class);
        $store->method('find')->willReturnCallback(static fn(int $id): ?GraphTree => $id === 2 ? self::tree($lockedBy) : null);
        $store->method('canManage')->willReturn($managed);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn($configured);

        return new LegacyTreeNodeEditor($this->database, $access, $store, $configuration, $this->createStub(AuditTrail::class), $this->createStub(DatabaseConnection::class), '/nonexistent');
    }

    private static function tree(int $lockedBy): GraphTree
    {
        return new GraphTree(2, 'Core', true, $lockedBy > 0, '2026-03-01 00:00:00', 1, 1, 1, $lockedBy, null, '');
    }
}
