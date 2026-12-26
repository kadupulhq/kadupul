<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataQueryTemplateAccess;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataQueryTemplateAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;

// data_queries.php's realm (13) on top of the console realm (8), against the cacti.sql policy tables.

beforeEach(function (): void {
    $this->actor = null;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE user_auth (id INT PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT)',
        'CREATE TABLE user_auth_realm (user_id INT, realm_id INT)',
        'CREATE TABLE user_auth_group (id INT, enabled TEXT)',
        'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)',
        'CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT)',
        "INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', 'guest')",
        "INSERT INTO user_auth VALUES (9, 'operator', 'on', '', '')",
        'INSERT INTO user_auth_realm VALUES (9, 8), (9, 13)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->actor = new Actor(9, 'operator');
});

test('reads need an authenticated actor holding the data queries realm', function (): void {
    $access = access();
    expect($access->authorize()->id)->toBe(9);
    $this->actor = null;
    expect(denial(static fn() => $access->authorize())->unauthenticated)->toBeTrue();
    $this->actor = new Actor(9, 'operator');
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 13');
    expect(denial(static fn() => $access->authorize())->unauthenticated)->toBeFalse();
});

test('writes recheck the session and both realms inside the transaction', function (): void {
    $access = access();
    expect(fn() => $access->assertCurrent(9))->toThrow(\LogicException::class, message: 'A write check outside a transaction was accepted.');
    $this->database->beginTransaction();
    $access->assertCurrent(9);
    // The session now belongs to someone else, or to nobody.
    $this->actor = new Actor(10, 'other');
    expect(denial(static fn() => $access->assertCurrent(9))->unauthenticated)->toBeFalse();
    $this->actor = null;
    expect(denial(static fn() => $access->assertCurrent(9))->unauthenticated)->toBeTrue();
    // The realm was withdrawn after the page rendered.
    $this->actor = new Actor(9, 'operator');
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 13');
    expect(denial(static fn() => $access->assertCurrent(9))->unauthenticated)->toBeFalse();
    $this->database->rollBack();
});

function access(): DbalDataQueryTemplateAccess
{
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => test()->actor);
    return new DbalDataQueryTemplateAccess($console, test()->database);
}

function denial(callable $check): DataQueryTemplateAccessDenied
{
    try {
        $check();
    } catch (DataQueryTemplateAccessDenied $denied) {
        return $denied;
    }
    test()->fail('The check was not denied.');
}
