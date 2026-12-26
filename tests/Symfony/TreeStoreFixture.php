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

abstract class TreeStoreFixture extends TestCase
{
    protected const int OWNER = 7;

    protected const int ADMIN = 1;

    protected const int OTHER = 9;

    protected Connection $database;

    protected DbalTreeStore $store;

    protected bool $revoked = false;

    /** @var list<int> trees the actor's tree permissions exclude */
    protected array $hidden = [];

    /** @var list<bool> */
    protected array $checkedInTransaction = [];

    /** @var list<AuditEvent> */
    protected array $audit = [];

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

    /** @return list<int> tree IDs in display order */
    protected function order(): array
    {
        return array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM graph_tree ORDER BY sequence, id'));
    }

    /** The message of the runtime failure a write reports; a write that succeeds fails the test. */
    protected static function failure(\Closure $write): string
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

    protected function expectDenied(\Closure $write): void
    {
        try {
            $write();
            self::fail('A denied write was accepted.');
        } catch (TreeAccessDenied) {
        }
    }
}
