<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataTemplateAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Tests\Fixtures\ShippedTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Who may see and change Data Templates, from the shipped account tables. */
final class DbalDataTemplateAccessTest extends TestCase
{
    use ShippedTables;

    private Connection $database;
    private DbalDataTemplateAccess $access;
    private ?Actor $actor = null;

    protected function setUp(): void
    {
        $this->database = $this->shippedTables(['settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm']);
        foreach ([
            "INSERT INTO settings (name, value) VALUES ('auth_method', '1'), ('guest_user', '4')",
            "INSERT INTO user_auth (id, username, password, enabled, locked, must_change_password) VALUES (2, 'direct', '', 'on', '', ''), (3, 'grouped', '', 'on', '', ''), (4, 'guest', '', 'on', '', ''),
                (5, 'locked', '', 'on', 'on', ''), (6, 'disabled', '', '', '', ''), (7, 'expired', '', 'on', '', 'on'), (8, 'other', '', 'on', '', ''), (9, 'former', '', 'on', '', '')",
            // Realm 10 holds the Graph Templates, realm 11 the Data Templates.
            'INSERT INTO user_auth_realm (user_id, realm_id) VALUES (2, 8), (2, 11), (3, 8), (4, 8), (4, 11), (5, 8), (5, 11), (6, 8), (6, 11), (7, 8), (7, 11), (8, 8), (8, 10), (9, 8)',
            "INSERT INTO user_auth_group (id, name, enabled) VALUES (1, 'Templates', 'on'), (2, 'Closed', '')",
            'INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 3), (2, 9)',
            'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 11), (2, 11)',
        ] as $statement) {
            $this->database->executeStatement($statement);
        }
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $this->access = new DbalDataTemplateAccess($console, $this->database);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function accounts(): iterable
    {
        yield 'a direct grant' => [2, true];
        yield 'a grant through a group' => [3, true];
        yield 'a group that is disabled' => [9, false];
        yield 'the guest' => [4, false];
        yield 'a locked account' => [5, false];
        yield 'a disabled account' => [6, false];
        yield 'an account that must change its password' => [7, false];
        yield 'the Graph Templates realm' => [8, false];
        yield 'an account that was deleted' => [99, false];
    }

    #[DataProvider('accounts')]
    public function testReadingAndWritingNeedTheDataTemplatesRealm(int $id, bool $allowed): void
    {
        $this->actor = new Actor($id, 'operator');
        self::assertSame($allowed ? null : [DataTemplateAccessDenied::class, false], $this->refusal(fn(): Actor => $this->access->authorize()));
        $this->database->beginTransaction();
        self::assertSame($allowed ? null : [DataTemplateAccessDenied::class, false], $this->refusal(fn() => $this->access->assertCurrent($id)));
        $this->database->rollBack();
    }

    public function testAWriteRechecksTheSessionAndTheConsoleRealm(): void
    {
        $this->actor = new Actor(2, 'direct');
        $this->database->beginTransaction();
        self::assertNull($this->refusal(fn() => $this->access->assertCurrent(2)));
        self::assertSame([DataTemplateAccessDenied::class, false], $this->refusal(fn() => $this->access->assertCurrent(3)));
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 2 AND realm_id = 8');
        self::assertSame([DataTemplateAccessDenied::class, false], $this->refusal(fn() => $this->access->assertCurrent(2)));
        $this->actor = null;
        self::assertSame([DataTemplateAccessDenied::class, true], $this->refusal(fn() => $this->access->assertCurrent(2)));
        self::assertSame([DataTemplateAccessDenied::class, true], $this->refusal(fn(): Actor => $this->access->authorize()));
        $this->database->rollBack();
        self::assertSame(\LogicException::class, $this->refusal(fn() => $this->access->assertCurrent(2))[0] ?? null);
    }

    public function testARevocationWaitsForTheWriteThatWasAllowed(): void
    {
        $this->actor = new Actor(2, 'direct');
        $administrator = $this->otherSession();
        $administrator->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $revoke = static fn(): int|string => $administrator->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 2 AND realm_id = 11');
        $this->database->beginTransaction();
        $this->access->assertCurrent(2);
        self::assertSame(LockWaitTimeoutException::class, $this->refusal($revoke)[0] ?? null);
        $this->database->commit();
        self::assertSame(1, $revoke());
        $administrator->close();
        self::assertSame([DataTemplateAccessDenied::class, false], $this->refusal(fn(): Actor => $this->access->authorize()));
    }

    public function testAnUnreadableGrantIsAFailureAndNotADecision(): void
    {
        $this->actor = new Actor(2, 'direct');
        $this->database->executeStatement('DROP TABLE user_auth_realm');
        self::assertSame(TableNotFoundException::class, $this->refusal(fn(): Actor => $this->access->authorize())[0] ?? null);
        $this->database->beginTransaction();
        self::assertSame(TableNotFoundException::class, $this->refusal(fn() => $this->access->assertCurrent(2))[0] ?? null);
        $this->database->rollBack();
    }

    /** @return ?array{class-string, ?bool} the error, and whether it asks for a sign-in */
    private function refusal(\Closure $check): ?array
    {
        try {
            $check();
        } catch (\Throwable $error) {
            return [$error::class, $error instanceof DataTemplateAccessDenied ? $error->unauthenticated : null];
        }

        return null;
    }
}
