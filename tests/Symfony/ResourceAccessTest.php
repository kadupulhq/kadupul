<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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

    /**
     * ReportGate::manageable() makes one decision for every report the actor
     * does not own. That is sound only while the answer for another owner
     * never depends on which owner it is.
     */
    public function testReportAccessIsTheSameForEveryOwnerOtherThanTheActor(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_auth_realm (user_id INT, realm_id INT); CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT); CREATE TABLE user_auth_group_members (user_id INT,group_id INT); CREATE TABLE user_auth_group (id INT, enabled TEXT)');
        // Owners with realms of their own, so a rule keyed on the owner's grants would show.
        $pdo->exec("INSERT INTO user_auth_realm VALUES (1,1),(1,21),(43,22),(44,21); INSERT INTO user_auth_group VALUES (7,'on'), (8,'')");
        $db = $this->createMock(DatabaseConnection::class);
        $db->method('get')->willReturn($pdo);
        $access = new LegacyResourceAccess($db);
        $grants = [
            'none' => '', 'user realm' => 'INSERT INTO user_auth_realm VALUES (42,22)', 'admin realm' => 'INSERT INTO user_auth_realm VALUES (42,21)',
            'console admin' => 'INSERT INTO user_auth_realm VALUES (42,1)', 'enabled group admin' => 'INSERT INTO user_auth_group_members VALUES (42,7); INSERT INTO user_auth_group_realm VALUES (7,21)',
            'disabled group admin' => 'INSERT INTO user_auth_group_members VALUES (42,8); INSERT INTO user_auth_group_realm VALUES (8,21)',
        ];
        foreach ($grants as $label => $sql) {
            $pdo->exec("DELETE FROM user_auth_realm WHERE user_id = 42; DELETE FROM user_auth_group_members; DELETE FROM user_auth_group_realm; $sql");
            $answers = array_map(static fn(int $owner): bool => $access->canManageReport(42, $owner), [0, 1, 43, 44, 99, 4294967295]);
            self::assertCount(1, array_unique($answers), $label);
        }
    }
}
