<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Infrastructure\Persistence\DbalCollectorAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Data Collector realm check: console realm 8 and realm 3, directly or through an enabled group. */
final class CollectorAccessTest extends TestCase
{
    private Connection $database;
    private ?Actor $actor;

    protected function setUp(): void
    {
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
    }

    public function testAnActiveAccountWithBothRealmsIsAdmittedAndRecheckedInsideAWrite(): void
    {
        self::assertSame(7, $this->access()->authorize()->id);
        $this->database->transactional(fn() => $this->access()->assertCurrent(7));
        // The feature realm through an enabled group is enough.
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
        $this->database->executeStatement("INSERT INTO user_auth_group VALUES (2, 'on')");
        $this->database->executeStatement('INSERT INTO user_auth_group_members VALUES (2, 7)');
        $this->database->executeStatement('INSERT INTO user_auth_group_realm VALUES (2, 3)');
        self::assertSame(7, $this->access()->authorize()->id);
    }

    /** @return iterable<string, array{string}> */
    public static function denials(): iterable
    {
        yield 'no collector realm' => ['DELETE FROM user_auth_realm WHERE realm_id = 3'];
        yield 'no console realm' => ['DELETE FROM user_auth_realm WHERE realm_id = 8'];
        yield 'disabled account' => ["UPDATE user_auth SET enabled = ''"];
        yield 'locked account' => ["UPDATE user_auth SET locked = 'on'"];
        yield 'password change pending' => ["UPDATE user_auth SET must_change_password = 'on'"];
        yield 'guest account' => ["INSERT INTO settings VALUES ('guest_user', 'operator')"];
        yield 'unknown authentication method' => ["INSERT INTO settings VALUES ('auth_method', '9')"];
    }

    #[DataProvider('denials')]
    public function testEachPolicyGateRefusesBeforeAndInsideTheWrite(string $change): void
    {
        $this->database->executeStatement($change);
        try {
            $this->access()->authorize();
            self::fail('Admitted after: ' . $change);
        } catch (CollectorAccessDenied $error) {
            self::assertFalse($error->unauthenticated);
        }
        $this->expectException(CollectorAccessDenied::class);
        $this->database->transactional(fn() => $this->access()->assertCurrent(7));
    }

    public function testADisabledGroupGrantsNothing(): void
    {
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
        $this->database->executeStatement("INSERT INTO user_auth_group VALUES (2, '')");
        $this->database->executeStatement('INSERT INTO user_auth_group_members VALUES (2, 7)');
        $this->database->executeStatement('INSERT INTO user_auth_group_realm VALUES (2, 3)');
        $this->expectException(CollectorAccessDenied::class);
        $this->access()->authorize();
    }

    public function testAnonymousOrADifferentActorIsRefusedAndAWriteNeedsATransaction(): void
    {
        try {
            $this->access()->assertCurrent(7);
            self::fail('Checked outside a transaction.');
        } catch (\LogicException) {
        }
        try {
            $this->database->transactional(fn() => $this->access()->assertCurrent(8));
            self::fail('Another actor was admitted.');
        } catch (CollectorAccessDenied $error) {
            self::assertFalse($error->unauthenticated);
        }
        $this->actor = null;
        try {
            $this->access()->authorize();
            self::fail('Anonymous was admitted.');
        } catch (CollectorAccessDenied $error) {
            self::assertTrue($error->unauthenticated);
        }
    }

    private function access(): DbalCollectorAccess
    {
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        return new DbalCollectorAccess($console, $this->database);
    }
}
