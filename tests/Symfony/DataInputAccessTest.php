<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataInputAccess;

use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\DataInput\Infrastructure\Legacy\LegacyDataInputAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

test('forced password policy matches builtin change permission', function (): void {
    $db = database();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,2)');
    $db->exec("UPDATE user_auth SET must_change_password='on' WHERE id=9");
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(9, 'input-operator'));
    $connection = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    foreach ([[1, ''], [2, 'on'], [3, 'on'], [4, 'on']] as [$method, $permission]) {
        $db->exec("UPDATE settings SET value='$method' WHERE name='auth_method'");
        $db->exec("UPDATE user_auth SET password_change='$permission' WHERE id=9");
        expect($access->authorize()->id)->toBe(9);
        $db->beginTransaction();
        try {
            $access->assertCurrent(9);
        } finally {
            $db->rollBack();
        }
    }
    $db->exec("UPDATE settings SET value='1' WHERE name='auth_method'");
    $db->exec("UPDATE user_auth SET password_change='on' WHERE id=9");
    $this->expectException(DataInputDenied::class);
    $access->authorize();
});

test('realm two allows direct and enabled group grants but not other realms', function (): void {
    $db = database();
    $console = new class implements ConsoleAccess {
        public ?Actor $actor = null;
        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }
        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }
    };
    $console->actor = new Actor(9, 'input-operator');
    $connection = new class ($db) implements DatabaseConnection {
        public function __construct(private readonly \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    try {
        $access->authorize();
        $this->fail('An actor without realm 2 was authorized.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    }

    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,2)');
    expect($access->authorize()->id)->toBe(9);
    $db->exec('DELETE FROM user_auth_realm WHERE user_id=9 AND realm_id=2');
    $db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
    $db->exec("INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_realm VALUES (3,2); INSERT INTO user_auth_group_members VALUES (3,9)");
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE user_auth_group SET enabled=''");
    expect(fn() => $access->authorize())->toThrow(function (DataInputDenied $error): void {
        expect($error->anonymous)->toBeFalse();
    }, message: 'A disabled group grant was accepted.');
});

test('write authorization requires the same current actor', function (): void {
    $db = database();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,2)');
    $console = new class implements ConsoleAccess {
        public ?Actor $actor = null;
        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }
        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }
    };
    $console->actor = new Actor(9, 'input-operator');
    $connection = new class ($db) implements DatabaseConnection {
        public function __construct(private readonly \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    try {
        $access->assertCurrent(9);
        $this->fail('Write authorization was allowed without a transaction.');
    } catch (\LogicException) {
        expect(true)->toBeTrue();
    }
    $db->beginTransaction();
    $access->assertCurrent(9);
    $db->commit();

    $db->exec('DELETE FROM user_auth_realm WHERE user_id=9 AND realm_id=8');
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A still-present session actor passed after its console realm grant was revoked.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    } finally {
        $db->rollBack();
    }

    $db->exec('INSERT INTO user_auth_realm VALUES (9,8)');
    $db->exec("UPDATE user_auth SET enabled='' WHERE id=9");
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A still-present session actor passed after its account was disabled.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec("UPDATE user_auth SET enabled='on' WHERE id=9");
    $db->exec("UPDATE user_auth SET must_change_password='on' WHERE id=9");
    try {
        $access->authorize();
        $this->fail('A stale actor read inputs after a forced password change.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    }
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A stale actor passed after a forced password change.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec("UPDATE user_auth SET must_change_password='' WHERE id=9");
    $db->exec('DELETE FROM user_auth_realm WHERE user_id=9 AND realm_id=2');
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A still-present session actor passed after its Data Input Methods realm grant was revoked.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,2)');
    $db->beginTransaction();
    try {
        $access->assertCurrent(10);
        $this->fail('A different acting user passed write reauthorization.');
    } catch (DataInputDenied $error) {
        expect($error->anonymous)->toBeFalse();
    } finally {
        $db->rollBack();
    }
});

test('stored settings are read with the integer cast of the original check', function (): void {
    $db = database();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,2)');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(9, 'input-operator'));
    $connection = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    $db->exec("UPDATE settings SET value='2abc' WHERE name='auth_method'");
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE settings SET value='9abc' WHERE name='guest_user'");
    $this->expectException(DataInputDenied::class);
    $access->authorize();
});

function database(): \PDO
{
    $db = new \PDO('sqlite::memory:');
    $db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
    $db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT DEFAULT 'on')");
    $db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $db->exec("INSERT INTO user_auth (id,username,enabled,locked,must_change_password) VALUES (9,'input-operator','on','','')");
    $db->exec("INSERT INTO settings VALUES ('auth_method','1'),('guest_user','0')");
    return $db;
}
