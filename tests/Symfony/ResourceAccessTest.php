<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyResourceAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

final class ResourceAccessTest extends TestCase
{
    public function testOwnershipRealmAndGroupAdministratorSemantics(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_auth_realm (user_id INT, realm_id INT); CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT); CREATE TABLE user_auth_group_members (user_id INT,group_id INT); CREATE TABLE user_auth_group (id INT, enabled TEXT)');
        $db = $this->createMock(DatabaseConnection::class);
        $db->method('get')->willReturn($pdo);
        $access = new LegacyResourceAccess($db);
        self::assertFalse($access->canManageTree(42, 42));
        $pdo->exec('INSERT INTO user_auth_realm VALUES (42,4),(42,22)');
        self::assertTrue($access->canManageTree(42, 42));
        self::assertTrue($access->canManageReport(42, 42));
        self::assertFalse($access->canManageTree(42, 99));
        self::assertFalse($access->canManageReport(42, 99));
        $pdo->exec("INSERT INTO user_auth_group VALUES (7,'on'); INSERT INTO user_auth_group_members VALUES (42,7); INSERT INTO user_auth_group_realm VALUES (7,1)");
        self::assertFalse($access->canManageTree(42, 99), 'Group system-admin realm must not bypass resource ownership');
        $pdo->exec('INSERT INTO user_auth_group_realm VALUES (7,21)');
        self::assertTrue($access->canManageReport(42, 99));
        $pdo->exec("UPDATE user_auth_group SET enabled=''");
        self::assertFalse($access->canManageReport(42, 99));
        $pdo->exec('INSERT INTO user_auth_realm VALUES (42,1)');
        self::assertTrue($access->canManageTree(42, 99));
        self::assertTrue($access->canManageReport(42, 99));
        $pdo->exec('DELETE FROM user_auth_realm WHERE realm_id IN (4,22)');
        self::assertTrue($access->canManageTree(42, 99), 'Direct system administrators do not need realm 4');
        self::assertTrue($access->canManageReport(42, 99), 'Direct system administrators do not need report realms');
        $pdo->exec('DELETE FROM user_auth_realm');
        $pdo->exec("UPDATE user_auth_group SET enabled='on'; DELETE FROM user_auth_group_realm WHERE realm_id = 21");
        self::assertFalse($access->canManageTree(42, 99), 'Group-only realm 1 must not grant administrator access');
        self::assertFalse($access->canManageReport(42, 99), 'Group-only realm 1 must not grant administrator access');
    }

    public function testGraphVisibilityIsEvaluatedOnTheProjectionsConnection(): void
    {
        $graphs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (['CREATE TABLE user_auth (id INT, policy_graphs INT, policy_hosts INT, policy_graph_templates INT)',
            'CREATE TABLE user_auth_group (id INT, enabled TEXT, policy_graphs INT, policy_hosts INT, policy_graph_templates INT)',
            'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)', 'CREATE TABLE user_auth_perms (user_id INT, item_id INT, type INT)',
            'CREATE TABLE settings (name TEXT, value TEXT)', 'CREATE TABLE host (id INT)', 'CREATE TABLE graph_local (id INT, host_id INT)',
            'CREATE TABLE graph_templates_graph (local_graph_id INT)', 'INSERT INTO user_auth VALUES (42, 1, 1, 1)',
            'INSERT INTO graph_local VALUES (5, 0)', 'INSERT INTO graph_templates_graph VALUES (5)'] as $statement) {
            $graphs->executeStatement($statement);
        }
        // The legacy connection holds none of these tables: a query sent there would fail closed.
        $legacy = $this->createMock(DatabaseConnection::class);
        $legacy->expects(self::never())->method('get');
        $access = new LegacyResourceAccess($legacy, $graphs);
        self::assertTrue($access->canViewGraph(42, 5));
        self::assertFalse($access->canViewGraph(42, 6), 'A graph that does not exist is not visible');
        self::assertFalse($access->canViewGraph(404, 5), 'An unknown account fails closed');
        self::assertFalse($access->canViewGraph(0, 5));
        self::assertFalse($access->canViewGraph(42, 0));
        self::assertFalse((new LegacyResourceAccess($legacy))->canViewGraph(42, 5), 'Without a connection nothing is visible');
        $graphs->executeStatement('DROP TABLE user_auth_perms');
        self::assertFalse($access->canViewGraph(42, 5), 'An unreadable policy fails closed');
    }
}
