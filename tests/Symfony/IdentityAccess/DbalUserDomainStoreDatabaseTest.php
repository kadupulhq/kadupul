<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Domain\UserDomainAccessDenied;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalUserDomainStore;
use Kadupul\Tests\Fixtures\RealMariaDb;
use Kadupul\Tests\Fixtures\UserDomainRecords;
use Kadupul\Tests\Monitoring\Fakes\RecordingAuditTrail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The User Domain store on MariaDB, in a schema of its own made from the
 * shipped DDL: the locks that SQLite has no words for, and the real columns.
 */
final class DbalUserDomainStoreDatabaseTest extends TestCase
{
    use RealMariaDb;
    use UserDomainRecords;

    private const array TABLES = ['settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_domains', 'user_domains_ldap'];

    private ?string $schema = null;
    private Connection $database;
    private Connection $other;
    private RecordingAuditTrail $audit;
    private DbalUserDomainStore $store;

    protected function setUp(): void
    {
        $this->database = $this->realMariaDb(true);
        $this->schema = 'user_domain_store_' . bin2hex(random_bytes(8));
        $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
        $this->other = $this->realMariaDb(true);
        foreach ([$this->database, $this->other] as $connection) {
            $connection->executeStatement('USE `' . $this->schema . '`');
            $connection->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION', innodb_lock_wait_timeout = 1");
        }
        $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match), $table);
            $this->database->executeStatement($match[0]);
        }
        $this->addUserDomains($this->database);
        $this->audit = new RecordingAuditTrail();
        $this->store = new DbalUserDomainStore($this->database, $this->audit);
    }

    protected function tearDown(): void
    {
        if ($this->schema !== null) {
            $this->other->close();
            $this->database->executeStatement('DROP DATABASE `' . $this->schema . '`');
            $this->database->close();
        }
    }

    public function testEveryChangeIsStoredInTheShippedColumns(): void
    {
        // An administrator whose console access comes from a group, which is a longer locking read.
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 8');
        $this->database->insert('user_auth_group', ['id' => 5, 'name' => 'Operators']);
        $this->database->insert('user_auth_group_members', ['group_id' => 5, 'user_id' => 42]);
        $this->database->insert('user_auth_group_realm', ['group_id' => 5, 'realm_id' => 8]);

        $name = str_repeat('é', 20);
        $id = $this->store->save(42, 0, self::edit(['domainName' => $name, 'userId' => 7, 'groupRequire' => true]), null);
        $state = $this->store->find($id);
        self::assertSame([$name, 7, true, true], [$state->domainName, $state->userId, $state->enabled, $state->groupRequire]);
        self::assertSame('', $this->database->fetchOne('SELECT enabled FROM user_auth WHERE id = 7'));

        $this->store->apply(42, 'make-default', [$id => $state->revision]);
        self::assertSame([$id], $this->database->fetchFirstColumn('SELECT domain_id FROM user_domains WHERE defdomain = 1'));
        $revisions = array_column($this->store->select('duplicate', [3, 4]), 'revision', 'id');
        $this->store->apply(42, 'duplicate', $revisions, '<domain_title> 2');
        self::assertSame(self::STORED_VALUE, $this->database->fetchOne("SELECT specific_password FROM user_domains JOIN user_domains_ldap USING (domain_id) WHERE domain_name = 'Corp <LDAP> 2'"));
        $this->store->apply(42, 'delete', $revisions);
        self::assertSame([$name, 'Corp <LDAP> 2', 'Lab 2'], $this->database->fetchFirstColumn('SELECT domain_name FROM user_domains ORDER BY domain_id'));
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_domains_ldap'));
    }

    /** @return iterable<string, array{string}> */
    public static function concurrentChanges(): iterable
    {
        yield 'the account is locked' => ["UPDATE user_auth SET locked = 'on' WHERE id = 42"];
        yield 'user administration is revoked' => ['DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 1'];
        yield 'console access is revoked' => ['DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 8'];
        yield 'the domain is changed' => ["UPDATE user_domains SET domain_name = 'Other' WHERE domain_id = 3"];
        yield 'the template account leaves' => ['UPDATE user_auth SET realm = 3 WHERE id = 7'];
    }

    /** A save waits for a change it depends on instead of deciding on the values from before it. */
    #[DataProvider('concurrentChanges')]
    public function testASaveDoesNotOvertakeAChangeInProgress(string $change): void
    {
        $revision = $this->store->find(3)->revision;
        $this->other->beginTransaction();
        self::assertSame(1, (int) $this->other->executeStatement($change));
        try {
            $this->store->save(42, 3, self::edit(['userId' => 7]), $revision);
            self::fail('The save did not wait.');
        } catch (LockWaitTimeoutException) {
        } finally {
            $this->other->rollBack();
        }
        self::assertSame($revision, $this->store->find(3)->revision);
        self::assertSame('on', $this->database->fetchOne('SELECT enabled FROM user_auth WHERE id = 7'));
        self::assertSame([AuditEvent::FAILED], array_column($this->audit->events, 'outcome'));
    }

    public function testARevokedAdministratorIsRefusedOnceTheRevocationIsStored(): void
    {
        $revision = $this->store->find(3)->revision;
        $this->other->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 1');
        try {
            $this->store->apply(42, 'delete', [3 => $revision]);
            self::fail('The action was not refused.');
        } catch (UserDomainAccessDenied) {
        }
        self::assertSame($revision, $this->store->find(3)->revision);
        self::assertSame([AuditEvent::DENIED], array_column($this->audit->events, 'outcome'));
    }
}
