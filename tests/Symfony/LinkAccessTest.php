<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkAccess;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Application\Query\LinkAccessDenied;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

test('realm fifteen allows direct and enabled group grants but not other realms', function (): void {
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
    $console->actor = new Actor(9, 'link-operator');
    $connection = new class ($db) implements DatabaseConnection {
        public function __construct(private readonly \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyLinkAccess($console, $connection);
    try {
        $access->authorize();
        $this->fail('An actor without realm 15 was authorized.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    }

    $db->exec('INSERT INTO user_auth_realm VALUES (9,15)');
    expect($access->authorize()->id)->toBe(9);
    $db->exec('DELETE FROM user_auth_realm WHERE user_id=9');
    $db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
    $db->exec("INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_realm VALUES (3,15); INSERT INTO user_auth_group_members VALUES (3,9)");
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE user_auth_group SET enabled=''");
    expect(fn() => $access->authorize())->toThrow(function (LinkAccessDenied $error): void {
        expect($error->unauthenticated)->toBeFalse();
    }, message: 'A disabled group grant was accepted.');
});

test('write authorization requires the same current actor', function (): void {
    $db = database();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,15)');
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
    $console->actor = new Actor(9, 'link-operator');
    $connection = new class ($db) implements DatabaseConnection {
        public function __construct(private readonly \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyLinkAccess($console, $connection);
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
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }

    $db->exec('INSERT INTO user_auth_realm VALUES (9,8)');
    $db->exec("UPDATE user_auth SET enabled='' WHERE id=9");
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A still-present session actor passed after its account was disabled.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec("UPDATE user_auth SET enabled='on' WHERE id=9");
    $db->exec("UPDATE user_auth SET must_change_password='on' WHERE id=9");
    try {
        $access->authorize();
        $this->fail('A stale actor read presets after a forced password change.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    }
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A stale actor passed after a forced password change.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec("UPDATE user_auth SET must_change_password='' WHERE id=9");
    $db->exec('DELETE FROM user_auth_realm WHERE user_id=9 AND realm_id=15');
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('A still-present session actor passed after its External Links realm grant was revoked.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }
    $db->exec('INSERT INTO user_auth_realm VALUES (9,15)');
    $db->beginTransaction();
    try {
        $access->assertCurrent(10);
        $this->fail('A different acting user passed write reauthorization.');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }
});

test('enabled group grants are rechecked inside writes', function (): void {
    $db = database();
    $db->exec("CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER); CREATE TABLE user_auth_group_members (group_id INTEGER,user_id INTEGER); CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY,enabled TEXT);
            INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_members VALUES (3,9); INSERT INTO user_auth_group_realm VALUES (3,8),(3,15)");
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(9, 'link-operator'));
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($db);
    $access = new LegacyLinkAccess($console, $connection);
    $db->beginTransaction();
    $access->assertCurrent(9);
    expect($access->authorize()->id)->toBe(9);
    $db->rollBack();
    $db->exec("UPDATE user_auth_group SET enabled=''");
    $db->beginTransaction();
    try {
        $access->assertCurrent(9);
        $this->fail('Disabled group accepted');
    } catch (LinkAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    } finally {
        $db->rollBack();
    }
});

function database(): \PDO
{
    $db = new \PDO('sqlite::memory:');
    $db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
    $db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT)');
    $db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $db->exec("INSERT INTO user_auth VALUES (9,'link-operator','on','','')");
    $db->exec("INSERT INTO settings VALUES ('auth_method','1'),('guest_user','0')");
    return $db;
}
