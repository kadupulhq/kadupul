<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataQueryTemplateAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\TestCase;

/** data_queries.php's realm (13) on top of the console realm (8), against the cacti.sql policy tables. */
final class DataQueryTemplateAccessTest extends TestCase
{
    private Connection $database;
    private ?Actor $actor;

    protected function setUp(): void
    {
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
    }

    public function testReadsNeedAnAuthenticatedActorHoldingTheDataQueriesRealm(): void
    {
        $access = $this->access();
        self::assertSame(9, $access->authorize()->id);
        $this->actor = null;
        self::assertTrue($this->denial(static fn() => $access->authorize())->unauthenticated);
        $this->actor = new Actor(9, 'operator');
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 13');
        self::assertFalse($this->denial(static fn() => $access->authorize())->unauthenticated);
    }

    public function testWritesRecheckTheSessionAndBothRealmsInsideTheTransaction(): void
    {
        $access = $this->access();
        try {
            $access->assertCurrent(9);
            self::fail('A write check outside a transaction was accepted.');
        } catch (\LogicException) {
        }
        $this->database->beginTransaction();
        $access->assertCurrent(9);
        // The session now belongs to someone else, or to nobody.
        $this->actor = new Actor(10, 'other');
        self::assertFalse($this->denial(static fn() => $access->assertCurrent(9))->unauthenticated);
        $this->actor = null;
        self::assertTrue($this->denial(static fn() => $access->assertCurrent(9))->unauthenticated);
        // The realm was withdrawn after the page rendered.
        $this->actor = new Actor(9, 'operator');
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 13');
        self::assertFalse($this->denial(static fn() => $access->assertCurrent(9))->unauthenticated);
        $this->database->rollBack();
    }

    private function access(): DbalDataQueryTemplateAccess
    {
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        return new DbalDataQueryTemplateAccess($console, $this->database);
    }

    private function denial(callable $check): DataQueryTemplateAccessDenied
    {
        try {
            $check();
        } catch (DataQueryTemplateAccessDenied $denied) {
            return $denied;
        }
        self::fail('The check was not denied.');
    }
}
