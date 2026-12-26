<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateEditorAccess;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\DeviceTemplateEditing;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateEditorAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

// The grant is the console realm and Device Templates realm 12, direct or through an enabled group, and a sound account.

test('direct and enabled group grants allow and anything else is refused', function (): void {
    [$db, $access, $console] = access();
    assertDenied($access, false);
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,13)');
    assertDenied($access, false);
    $db->exec('INSERT INTO user_auth_realm VALUES (9,12)');
    expect($access->authorize()->id)->toBe(9);
    $db->exec('DELETE FROM user_auth_realm WHERE realm_id = 12');
    $db->exec("INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_realm VALUES (3,12); INSERT INTO user_auth_group_members VALUES (3,9)");
    expect($access->authorize()->id)->toBe(9);
    $db->exec("UPDATE user_auth_group SET enabled=''");
    assertDenied($access, false);
    $console->actor = null;
    assertDenied($access, true);
});

test('account policy refuses disabled locked guest and forced password change', function (): void {
    [$db, $access] = access();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,12)');
    expect($access->authorize()->id)->toBe(9);
    foreach ([
        "UPDATE user_auth SET enabled='' WHERE id=9" => "UPDATE user_auth SET enabled='on' WHERE id=9",
        "UPDATE user_auth SET locked='on' WHERE id=9" => "UPDATE user_auth SET locked='' WHERE id=9",
        "UPDATE settings SET value='9' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
        "UPDATE settings SET value='operator' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
        "UPDATE settings SET value='7' WHERE name='auth_method'" => "UPDATE settings SET value='1' WHERE name='auth_method'",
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
    $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
    $gateway->expects($this->never())->method($this->anything());
    $editing = new DeviceTemplateEditing($access, $gateway);
    foreach ([
        static fn() => $editing->find(1),
        static fn() => $editing->save(1, new DeviceTemplateSettings('a', 'router'), ''),
        static fn() => $editing->link(1, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 2),
        static fn() => $editing->unlink(1, DeviceTemplateEditorGateway::DATA_QUERY, 2),
    ] as $call) {
        expect(fn() => $call())->toThrow(function (InventoryAccessDenied $error): void {
            expect($error->unauthenticated)->toBeTrue();
        }, message: 'A use case reached the gateway without a console actor.');
    }
});

test('an authorized actor is passed to the gateway', function (): void {
    [$db, $access] = access();
    $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,12)');
    $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
    $settings = new DeviceTemplateSettings('a', 'router');
    $gateway->expects($this->once())->method('find')->with(9, 4)->willReturn(['template' => null, 'revision' => '', 'classes' => [], 'graph_templates' => [], 'data_queries' => [], 'available_graph_templates' => [], 'available_data_queries' => []]);
    $gateway->expects($this->once())->method('save')->with(9, 4, $settings, 'rev')->willReturn(['id' => 4]);
    $gateway->expects($this->once())->method('link')->with(9, 4, 'graph-template', 2);
    $gateway->expects($this->once())->method('unlink')->with(9, 4, 'data-query', 3);
    $editing = new DeviceTemplateEditing($access, $gateway);
    $editing->find(4);
    expect($editing->save(4, $settings, 'rev'))->toBe(['id' => 4]);
    $editing->link(4, 'graph-template', 2);
    $editing->unlink(4, 'data-query', 3);
});

function assertDenied(LegacyDeviceTemplateEditorAccess $access, bool $anonymous): void
{
    expect(fn() => $access->authorize())->toThrow(function (InventoryAccessDenied $error) use (&$anonymous): void {
        expect($error->unauthenticated)->toBe($anonymous);
    }, message: 'An actor without the grant was authorized.');
}

/** @return array{\PDO, LegacyDeviceTemplateEditorAccess, object{actor: ?Actor}} */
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

    return [$db, new LegacyDeviceTemplateEditorAccess($console, $connection), $console];
}
