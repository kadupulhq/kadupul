<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateEditorAccess;

use Kadupul\Graphing\Application\AggregateTemplateEditing;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateTemplateEditorAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceEditorAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

// The grant is the console realm and Aggregate Templates realm 5, direct or through an enabled group, and a sound account.

test('direct and enabled group grants allow and anything else is refused', function (): void {
    [$db, $access, $console] = access();
    assertDenied($access, false);
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,13)');
    assertDenied($access, false);
    // The realm of the page without the console realm is not enough either.
    $db->exec('DELETE FROM user_auth_realm WHERE realm_id = 8');
    $db->exec('INSERT INTO user_auth_realm VALUES (9,5)');
    assertDenied($access, false);
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8)');
    expect($access->authorize()->id)->toBe(9);
    $db->exec('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $db->exec("INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_realm VALUES (3,5); INSERT INTO user_auth_group_members VALUES (3,9)");
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE user_auth_group SET enabled=''");
    assertDenied($access, false);
    $console->actor = null;
    assertDenied($access, true);
});

test('account policy refuses disabled locked guest and forced password change', function (): void {
    [$db, $access] = access();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
    expect($access->authorize()->id)->toBe(9);
    foreach ([
        "UPDATE user_auth SET enabled='' WHERE id=9" => "UPDATE user_auth SET enabled='on' WHERE id=9",
        "UPDATE user_auth SET locked='on' WHERE id=9" => "UPDATE user_auth SET locked='' WHERE id=9",
        "UPDATE settings SET value='9' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
        "UPDATE settings SET value='operator' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
        "UPDATE settings SET value='7' WHERE name='auth_method'" => "UPDATE settings SET value='1' WHERE name='auth_method'",
        // No authentication: nobody has signed in, so no editor opens.
        "UPDATE settings SET value='0' WHERE name='auth_method'" => "UPDATE settings SET value='1' WHERE name='auth_method'",
        "UPDATE user_auth SET must_change_password='on'" => "UPDATE user_auth SET must_change_password=''",
        'DELETE FROM user_auth WHERE id=9' => "INSERT INTO user_auth (id,username,enabled,locked,must_change_password) VALUES (9,'operator','on','','')",
    ] as $break => $repair) {
        $db->exec($break);
        assertDenied($access, false);
        $db->exec($repair);
        expect($access->authorize()->id)->toBe(9, $break);
    }
    // A forced change is not enforced where the built-in method does not apply.
    $db->exec("UPDATE user_auth SET must_change_password='on'");
    $db->exec("UPDATE settings SET value='3' WHERE name='auth_method'");
    expect($access->authorize()->id)->toBe(9);
    $db->exec('DELETE FROM settings WHERE name = \'auth_method\'');
    $db->exec("UPDATE user_auth SET must_change_password='on'");
    assertDenied($access, false);
});

test('every use case authorizes before it reaches the gateway', function (): void {
    [, $access, $console] = access();
    $console->actor = null;
    $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
    $gateway->expects($this->never())->method($this->anything());
    $editing = new AggregateTemplateEditing($access, $gateway);
    foreach ([
        static fn() => $editing->select([1]),
        static fn() => $editing->delete(new AggregateTemplateSelection([1 => str_repeat('a', 64)])),
    ] as $call) {
        expect(fn() => $call())->toThrow(function (AggregateTemplateAccessDenied $error): void {
            expect($error->unauthenticated)->toBeTrue();
        }, message: 'A use case reached the gateway without a console actor.');
    }
});

test('an authorized actor is passed to the gateway', function (): void {
    [$db, $access] = access();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
    $selection = new AggregateTemplateSelection([4 => str_repeat('a', 64)]);
    $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
    $gateway->expects($this->once())->method('select')->with(9, [4])->willReturn([['id' => 4, 'name' => 'a', 'graphs' => 0, 'revision' => str_repeat('a', 64)]]);
    $gateway->expects($this->once())->method('delete')->with(9, $selection);
    $editing = new AggregateTemplateEditing($access, $gateway);
    expect($editing->select([4])[0]['id'])->toBe(4);
    $editing->delete($selection);
});

test('data source editing applies the same rules with the data source realm', function (): void {
    [$db, , $console, $connection] = access();
    $access = new LegacyDataSourceEditorAccess($console, $connection);
    $refused = static function (bool $anonymous) use ($access): void {
        expect(fn() => $access->authorize())->toThrow(function (DataSourceAccessDenied $error) use (&$anonymous): void {
            expect($error->unauthenticated)->toBe($anonymous);
        }, message: 'An actor without the grant was authorized.');
    };
    // The Aggregate Templates realm does not open Data Sources.
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
    $refused(false);
    $db->exec('INSERT INTO user_auth_realm VALUES (9,3)');
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE user_auth SET locked='on' WHERE id=9");
    $refused(false);
    $console->actor = null;
    $refused(true);
});

function assertDenied(LegacyAggregateTemplateEditorAccess $access, bool $anonymous): void
{
    expect(fn() => $access->authorize())->toThrow(function (AggregateTemplateAccessDenied $error) use (&$anonymous): void {
        expect($error->unauthenticated)->toBe($anonymous);
    }, message: 'An actor without the grant was authorized.');
}

/** @return array{\PDO, LegacyAggregateTemplateEditorAccess, object{actor: ?Actor}, DatabaseConnection} */
function access(): array
{
    $db = new \PDO('sqlite::memory:');
    $db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
    $db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT DEFAULT 'on')");
    $db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
    $db->exec("INSERT INTO user_auth (id,username,enabled,locked,must_change_password) VALUES (9,'operator','on','','')");
    $db->exec("INSERT INTO settings VALUES ('auth_method','1'),('guest_user','0')");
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
    $console->actor = new Actor(9, 'operator');
    $connection = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}

        public function get(): \PDO
        {
            return $this->db;
        }
    };

    return [$db, new LegacyAggregateTemplateEditorAccess($console, $connection), $console, $connection];
}
