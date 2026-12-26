<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CollectorAccess;

use Doctrine\DBAL\DriverManager;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Infrastructure\Persistence\DbalCollectorAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;

// The Data Collector realm check: console realm 8 and realm 3, directly or through an enabled group.

beforeEach(function (): void {
    $this->actor = null;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        "CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT DEFAULT '', must_change_password TEXT DEFAULT '')",
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE user_auth_realm (user_id INT, realm_id INT)',
        'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)',
        'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)',
        'CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT)',
        "INSERT INTO user_auth (id, username, enabled) VALUES (7, 'operator', 'on')",
        'INSERT INTO user_auth_realm VALUES (7, 8), (7, 3)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->actor = new Actor(7, 'operator');
});

test('an active account with both realms is admitted and rechecked inside a write', function (): void {
    expect(access()->authorize()->id)->toBe(7);
    $this->database->transactional(fn() => access()->assertCurrent(7));
    // The feature realm through an enabled group is enough.
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->database->executeStatement("INSERT INTO user_auth_group VALUES (2, 'on')");
    $this->database->executeStatement('INSERT INTO user_auth_group_members VALUES (2, 7)');
    $this->database->executeStatement('INSERT INTO user_auth_group_realm VALUES (2, 3)');
    expect(access()->authorize()->id)->toBe(7);
});

dataset('denials', function (): iterable {
    yield 'no collector realm' => ['DELETE FROM user_auth_realm WHERE realm_id = 3'];
    yield 'no console realm' => ['DELETE FROM user_auth_realm WHERE realm_id = 8'];
    yield 'disabled account' => ["UPDATE user_auth SET enabled = ''"];
    yield 'locked account' => ["UPDATE user_auth SET locked = 'on'"];
    yield 'password change pending' => ["UPDATE user_auth SET must_change_password = 'on'"];
    yield 'guest account' => ["INSERT INTO settings VALUES ('guest_user', 'operator')"];
    yield 'unknown authentication method' => ["INSERT INTO settings VALUES ('auth_method', '9')"];
});

test('each policy gate refuses before and inside the write', function (string $change): void {
    $this->database->executeStatement($change);
    expect(fn() => access()->authorize())->toThrow(function (CollectorAccessDenied $error): void {
        expect($error->unauthenticated)->toBeFalse();
    }, message: 'Admitted after: ' . $change);
    $this->expectException(CollectorAccessDenied::class);
    $this->database->transactional(fn() => access()->assertCurrent(7));
})->with('denials');

test('a disabled group grants nothing', function (): void {
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->database->executeStatement("INSERT INTO user_auth_group VALUES (2, '')");
    $this->database->executeStatement('INSERT INTO user_auth_group_members VALUES (2, 7)');
    $this->database->executeStatement('INSERT INTO user_auth_group_realm VALUES (2, 3)');
    $this->expectException(CollectorAccessDenied::class);
    access()->authorize();
});

test('anonymous or a different actor is refused and a write needs a transaction', function (): void {
    expect(fn() => access()->assertCurrent(7))->toThrow(\LogicException::class, message: 'Checked outside a transaction.');
    try {
        $this->database->transactional(fn() => access()->assertCurrent(8));
        $this->fail('Another actor was admitted.');
    } catch (CollectorAccessDenied $error) {
        expect($error->unauthenticated)->toBeFalse();
    }
    $this->actor = null;
    expect(fn() => access()->authorize())->toThrow(function (CollectorAccessDenied $error): void {
        expect($error->unauthenticated)->toBeTrue();
    }, message: 'Anonymous was admitted.');
});

function access(): DbalCollectorAccess
{
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => test()->actor);
    return new DbalCollectorAccess($console, test()->database);
}
