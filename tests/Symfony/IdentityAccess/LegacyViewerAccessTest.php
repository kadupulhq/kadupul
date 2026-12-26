<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\LegacyViewerAccess;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyViewerAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;

// Guest pages accept an established, eligible guest session and send every other session to AuthenticatedAccess.

const GENERATION = 'abababababababababababababababababababababababababababababababab';

beforeEach(function (): void {
    $this->delegated = 0;
    $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->pdo->exec('CREATE TABLE settings(name TEXT, value TEXT); CREATE TABLE user_auth(id INTEGER, username TEXT, password TEXT, enabled TEXT, locked TEXT);'
        . 'CREATE TABLE settings_user(user_id INTEGER, name TEXT, value TEXT)');
    $this->pdo->exec("INSERT INTO settings VALUES('guest_user', 'guest'), ('auth_method', '1')");
    $this->pdo->exec("INSERT INTO user_auth VALUES(3, 'guest', 'guest-hash', 'on', ''), (9, 'admin', 'admin-hash', 'on', '')");
    $this->pdo->exec("INSERT INTO settings_user VALUES(3, 'auth_credential_generation', '" . hash('sha256', 'guest-hash') . ':' . GENERATION . "')");
});

test('an established guest session is admitted', function (): void {
    $actor = access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => GENERATION]);
    expect($actor)->toEqual(new Actor(3, 'guest'));
    $this->pdo->exec("UPDATE settings SET value = '3' WHERE name = 'guest_user'");
    expect(access()->fromSnapshot(['sess_user_id' => 3, 'sess_user_credential' => GENERATION]))->toEqual(new Actor(3, 'guest'))
        ->and($this->delegated)->toBe(0);
});

test('ineligible guest sessions are refused', function (): void {
    $access = access();
    $base = ['sess_user_id' => '3', 'sess_user_credential' => GENERATION];
    foreach ([['sess_user_credential' => str_repeat('c', 64)], ['sess_user_credential' => 'not-hex'], ['sess_user_credential' => null], ['sess_change_password' => true]] as $change) {
        expect($access->fromSnapshot(array_replace($base, $change)))->toBeNull((string) json_encode($change));
    }
    foreach (["UPDATE user_auth SET locked = 'on' WHERE id = 3", "UPDATE settings SET value = '0' WHERE name = 'auth_method'"] as $sql) {
        $this->setUp();
        $this->pdo->exec($sql);
        expect(access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => GENERATION]))->toBeNull($sql);
    }
    expect($this->delegated)->toBe(0);
});

test('a guest disabled for sign in still serves guest pages', function (): void {
    $this->pdo->exec("UPDATE user_auth SET enabled = '' WHERE id = 3");
    expect(access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => GENERATION]))->toEqual(new Actor(3, 'guest'))
        ->and($this->delegated)->toBe(0);
});

test('other sessions use the authenticated account', function (): void {
    expect(access()->fromSnapshot(['sess_user_id' => '9', 'sess_user_credential' => GENERATION]))->toEqual(new Actor(9, 'admin'))
        ->and(access()->fromSnapshot([]))->toEqual(new Actor(9, 'admin'));
    $this->pdo->exec("DELETE FROM settings WHERE name = 'guest_user'");
    expect(access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => GENERATION]))->toEqual(new Actor(9, 'admin'))
        ->and($this->delegated)->toBe(3);
});

function access(): LegacyViewerAccess
{
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn(test()->pdo);
    $authenticated = test()->createMock(AuthenticatedAccess::class);
    $authenticated->method('authenticatedActor')->willReturnCallback(function (): Actor {
        ++test()->delegated;
        return new Actor(9, 'admin');
    });
    // The snapshot is supplied directly; the shared session is never read.
    $session = (new \ReflectionClass(SharedSession::class))->newInstanceWithoutConstructor();

    return new LegacyViewerAccess($session, $database, $authenticated);
}
