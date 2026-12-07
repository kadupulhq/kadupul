<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\ManagementVisibility;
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

    public function testGraphVisibilityUsesTheSharedManagementProjection(): void
    {
        $pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE graph_local (id INT, owner INT); INSERT INTO graph_local VALUES (5, 42), (6, 7)');
        $db = $this->createMock(DatabaseConnection::class);
        $db->method('get')->willReturn($pdo);
        $visibility = $this->createMock(ManagementVisibility::class);
        $visibility->method('forActor')->willReturnCallback(static fn(int $actor): array => $actor === 404
            ? throw new \RuntimeException('Management actor is unavailable.')
            : ['graphs' => 'SELECT id FROM graph_local WHERE owner = ' . $actor, 'devices' => 'SELECT 0']);
        $access = new LegacyResourceAccess($db, $visibility);
        self::assertTrue($access->canViewGraph(42, 5));
        self::assertFalse($access->canViewGraph(42, 6));
        self::assertTrue($access->canViewGraph(7, 6));
        self::assertFalse($access->canViewGraph(404, 5), 'An unknown account fails closed');
        self::assertFalse($access->canViewGraph(0, 5));
        self::assertFalse($access->canViewGraph(42, 0));
        self::assertFalse((new LegacyResourceAccess($db))->canViewGraph(42, 5), 'Without a visibility policy nothing is visible');
    }
}
