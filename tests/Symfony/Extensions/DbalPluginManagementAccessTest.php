<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Persistence\DbalPluginManagementAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\TestCase;

/** Realm 101 admission against the user_auth schema include/auth.php reads. */
final class DbalPluginManagementAccessTest extends TestCase
{
    private Connection $database;

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE user_auth (id INTEGER, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT)',
            'CREATE TABLE settings (name TEXT, value TEXT)',
            'CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)',
            'CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)',
            'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
            'CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)',
            "INSERT INTO user_auth VALUES (1, 'admin', 'on', '', ''), (2, 'grouped', 'on', '', ''), (3, 'offgroup', 'on', '', ''), (4, 'disabled', '', '', ''),
                (5, 'locked', 'on', 'on', ''), (6, 'guest', 'on', '', ''), (7, 'norealm', 'on', '', ''), (8, 'expired', 'on', '', 'on')",
            "INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', '6')",
            'INSERT INTO user_auth_realm VALUES (1, 101), (4, 101), (5, 101), (6, 101), (7, 8), (8, 101)',
            "INSERT INTO user_auth_group VALUES (10, 'on'), (11, '')",
            'INSERT INTO user_auth_group_members VALUES (10, 2), (11, 3)',
            'INSERT INTO user_auth_group_realm VALUES (10, 101), (11, 101)',
        ] as $sql) {
            $this->database->executeStatement($sql);
        }
    }

    private function authorize(?int $id): Actor
    {
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($id === null ? null : new Actor($id, 'user' . $id));

        return (new DbalPluginManagementAccess($console, $this->database))->authorize();
    }

    public function testAdmitsDirectAndEnabledGroupGrantsOnly(): void
    {
        self::assertSame(1, $this->authorize(1)->id);
        self::assertSame(2, $this->authorize(2)->id);
        foreach ([null => true, 3 => false, 4 => false, 5 => false, 6 => false, 7 => false, 8 => false, 99 => false] as $id => $unauthenticated) {
            try {
                $this->authorize($id === '' ? null : $id);
                self::fail('Admitted ' . var_export($id, true));
            } catch (PluginManagementAccessDenied $error) {
                self::assertSame($unauthenticated, $error->unauthenticated, (string) $id);
            }
        }
    }

    public function testUnsupportedAuthenticationMethodAdmitsNobody(): void
    {
        $this->database->executeStatement("UPDATE settings SET value = '0' WHERE name = 'auth_method'");
        $this->expectException(PluginManagementAccessDenied::class);
        $this->authorize(1);
    }
}
