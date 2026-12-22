<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\UserDomainAccessDenied;
use Kadupul\IdentityAccess\Domain\UserDomainConflict;
use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainNotFound;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalUserDomainStore;
use Kadupul\Tests\Fixtures\UserDomainRecords;
use Kadupul\Tests\Monitoring\Fakes\RecordingAuditTrail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the User Domain store refuses, and that a refused or failed change leaves every record as it was. */
final class DbalUserDomainStoreTest extends TestCase
{
    use UserDomainRecords;

    private const array DENIED = [AuditEvent::DENIED, AuditEvent::DENIED];
    private const array FAILED = [AuditEvent::ALLOWED, AuditEvent::FAILED];
    private const array SUCCEEDED = [AuditEvent::ALLOWED, AuditEvent::SUCCEEDED];

    private Connection $database;
    private RecordingAuditTrail $audit;
    private DbalUserDomainStore $store;

    protected function setUp(): void
    {
        $this->database = $this->userDomainDatabase();
        $this->audit = new RecordingAuditTrail();
        $this->store = new DbalUserDomainStore($this->database, $this->audit);
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, array<string, int>}> changes, field, message, parameters */
    public static function invalidEdits(): iterable
    {
        $name = 'Enter a Domain Name between 1 and %max% characters.';
        yield 'no name' => [['domainName' => ''], 'domain_name', $name, ['%max%' => 20]];
        yield 'long name' => [['domainName' => str_repeat('é', 21)], 'domain_name', $name, ['%max%' => 20]];
        yield 'type' => [['type' => 3], 'type', 'Select a valid Domain Type.', []];
        yield 'template user' => [['userId' => -1], 'user_id', 'Select a valid local User Template.', []];
        $server = 'Enter LDAP server hostnames or addresses (1-%max% characters).';
        yield 'no server' => [['server' => ''], 'server', $server, ['%max%' => 128]];
        yield 'long server' => [['server' => str_repeat('a', 129)], 'server', $server, ['%max%' => 128]];
        foreach ([0, 65536] as $port) {
            yield 'port ' . $port => [['port' => $port], 'port', 'Enter a standard port between 1 and 65535.', []];
            yield 'SSL port ' . $port => [['portSsl' => $port], 'port_ssl', 'Enter an SSL port between 1 and 65535.', []];
        }
        yield 'protocol' => [['protoVersion' => 1], 'proto_version', 'Select a valid LDAP protocol version.', []];
        yield 'encryption' => [['encryption' => 3], 'encryption', 'Select a valid LDAP encryption mode.', []];
        yield 'TLS with protocol 2' => [['encryption' => 2, 'protoVersion' => 2], 'encryption', 'TLS encryption requires LDAP Protocol Version 3.', []];
        yield 'referrals' => [['referrals' => 2], 'referrals', 'Select a valid LDAP referrals option.', []];
        yield 'mode' => [['mode' => 3], 'mode', 'Select a valid LDAP search mode.', []];
        yield 'member type' => [['groupMemberType' => 0], 'group_member_type', 'Select a valid LDAP group member type.', []];
        foreach (self::textLimits() as $field => [$property, $max]) {
            yield 'long ' . $field => [[$property => str_repeat('é', $max + 1)], $field, 'Value exceeds the maximum length of %max% characters.', ['%max%' => $max]];
        }
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, int> $parameters
     */
    #[DataProvider('invalidEdits')]
    public function testAnInvalidEditNamesItsFieldAndChangesNothing(array $changes, string $field, string $message, array $parameters): void
    {
        $revision = $this->store->find(3)->revision;
        foreach ([0, 3] as $id) {
            $error = $this->refused(UserDomainRejected::class, fn() => $this->store->save(42, $id, self::edit($changes), $revision));
            self::assertInstanceOf(UserDomainRejected::class, $error);
            self::assertSame([$message, $field, $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
        self::assertSame([], $this->audit->events);
    }

    /** The limits count characters, as the columns do. */
    public function testTheLongestValuesAreStoredWhole(): void
    {
        $limits = self::textLimits();
        $changes = ['domainName' => str_repeat('é', 20), 'server' => str_repeat('é', 128), 'port' => 65535, 'portSsl' => 1];
        foreach ($limits as [$property, $max]) {
            $changes[$property] = str_repeat('é', $max);
        }
        $id = $this->store->save(42, 0, self::edit($changes), null);

        self::assertSame($changes['domainName'], $this->database->fetchOne('SELECT domain_name FROM user_domains WHERE domain_id = ?', [$id]));
        $row = $this->database->fetchAssociative('SELECT * FROM user_domains_ldap WHERE domain_id = ?', [$id]);
        self::assertIsArray($row);
        self::assertSame([$changes['server'], 65535, 1], [$row['server'], $row['port'], $row['port_ssl']]);
        foreach ($limits as $field => [, $max]) {
            self::assertSame(str_repeat('é', $max), $row[$field], $field);
        }
        self::assertSame([['user_domain.create', (string) $id, ...self::SUCCEEDED]], $this->events());
    }

    /** @return iterable<string, array{list<string>, int}> what changed since the page was opened, actor */
    public static function unauthorizedActors(): iterable
    {
        yield 'nobody' => [[], 0];
        yield 'unknown account' => [[], 99];
        yield 'disabled' => [["UPDATE user_auth SET enabled = '' WHERE id = 42"], 42];
        yield 'locked' => [["UPDATE user_auth SET locked = 'on' WHERE id = 42"], 42];
        yield 'guest by id' => [["INSERT INTO settings VALUES ('guest_user', '42')"], 42];
        yield 'guest by name' => [["INSERT INTO settings VALUES ('guest_user', 'admin')"], 42];
        $group = ["INSERT INTO user_auth_group (id, name, enabled) VALUES (5, 'Operators', 'on')", 'INSERT INTO user_auth_group_members (group_id, user_id) VALUES (5, 42)', 'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (5, 1), (5, 8)'];
        yield 'user administration revoked' => [['DELETE FROM user_auth_realm WHERE realm_id = 1'], 42];
        yield 'user administration only through a group' => [['DELETE FROM user_auth_realm WHERE realm_id = 1', ...$group], 42];
        yield 'console revoked' => [['DELETE FROM user_auth_realm WHERE realm_id = 8'], 42];
        yield 'console through a disabled group' => [['DELETE FROM user_auth_realm WHERE realm_id = 8', ...$group, "UPDATE user_auth_group SET enabled = ''"], 42];
        yield 'console through a group of others' => [['DELETE FROM user_auth_realm WHERE realm_id = 8', ...$group, 'UPDATE user_auth_group_members SET user_id = 7'], 42];
    }

    /** @param list<string> $changes */
    #[DataProvider('unauthorizedActors')]
    public function testAnActorWhoMayNoLongerManageUsersChangesNothing(array $changes, int $actor): void
    {
        $revision = $this->store->find(3)->revision;
        foreach ($changes as $change) {
            $this->database->executeStatement($change);
        }
        $this->refused(UserDomainAccessDenied::class, fn() => $this->store->save($actor, 0, self::edit(), null));
        $this->refused(UserDomainAccessDenied::class, fn() => $this->store->save($actor, 3, self::edit(['userId' => 7]), $revision));
        $events = [['user_domain.create', '0', ...self::DENIED], ['user_domain.save', '3', ...self::DENIED]];
        foreach (UserDomainEdit::OPERATIONS as $operation) {
            $this->refused(UserDomainAccessDenied::class, fn() => $this->store->apply($actor, $operation, [3 => $revision], 'Copy'));
            $events[] = ['user_domain.' . str_replace('-', '_', $operation), '3', ...self::DENIED];
        }
        // An event needs an actor, so an attempt by nobody has none.
        self::assertSame($actor === 0 ? [] : $events, $this->events());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function authorizedActors(): iterable
    {
        yield 'console through a group' => [['DELETE FROM user_auth_realm WHERE realm_id = 8', "INSERT INTO user_auth_group (id, name, enabled) VALUES (5, 'Operators', 'on')",
            'INSERT INTO user_auth_group_members (group_id, user_id) VALUES (5, 42)', 'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (5, 8)']];
        foreach (['no guest' => '0', 'empty guest' => '', 'another guest' => '7', 'another guest by name' => 'ldap_template'] as $case => $guest) {
            yield $case => [["INSERT INTO settings VALUES ('guest_user', '$guest')"]];
        }
    }

    /** @param list<string> $changes */
    #[DataProvider('authorizedActors')]
    public function testAnActorWhoMayManageUsersIsNotRefused(array $changes): void
    {
        foreach ($changes as $change) {
            $this->database->executeStatement($change);
        }
        self::assertSame(3, $this->store->save(42, 3, self::edit(['domainName' => 'Renamed']), $this->store->find(3)->revision));
        self::assertSame('Renamed', $this->store->find(3)->domainName);
        self::assertSame([['user_domain.save', '3', ...self::SUCCEEDED]], $this->events());
    }

    /** Domain logins copy the template account, which is disabled for that: it must be a local one. */
    public function testOnlyALocalAccountCanBeTheTemplate(): void
    {
        $this->database->insert('user_auth', ['id' => 8, 'username' => 'directory', 'realm' => 3, 'enabled' => 'on', 'locked' => '']);
        foreach ([8, 99] as $userId) {
            $error = $this->refused(UserDomainRejected::class, fn() => $this->store->save(42, 0, self::edit(['userId' => $userId]), null));
            self::assertInstanceOf(UserDomainRejected::class, $error);
            self::assertSame(['Select a valid local User Template.', 'user_id'], [$error->getMessage(), $error->field]);
        }
        self::assertSame(array_fill(0, 2, ['user_domain.create', '0', ...self::DENIED]), $this->events());
    }

    public function testAChangedOrDeletedDomainIsNotSaved(): void
    {
        $revision = $this->store->find(3)->revision;
        foreach ([null, '', $this->store->find(4)->revision] as $other) {
            $this->refused(UserDomainConflict::class, fn() => $this->store->save(42, 3, self::edit(), $other));
        }
        $this->database->executeStatement('DELETE FROM user_domains WHERE domain_id = 3');
        $this->refused(UserDomainNotFound::class, fn() => $this->store->save(42, 3, self::edit(), $revision));
        self::assertSame(array_fill(0, 4, ['user_domain.save', '3', ...self::DENIED]), $this->events());
    }

    /** A change to any stored value, the hidden search password included, makes an open page stale. */
    public function testTheRevisionCoversEveryStoredValue(): void
    {
        $seen = [$this->store->find(4)->revision];
        foreach (['user_domains', 'user_domains_ldap'] as $table) {
            $row = $this->database->fetchAssociative('SELECT * FROM ' . $table . ' WHERE domain_id = 4');
            self::assertIsArray($row);
            unset($row['domain_id']);
            foreach ($row as $column => $value) {
                $this->database->update($table, [$column => is_int($value) ? $value + 1 : $value . 'x'], ['domain_id' => 4]);
                $revision = $this->store->find(4)->revision;
                self::assertNotContains($revision, $seen, $column);
                $seen[] = $revision;
            }
        }
        self::assertCount(24, $seen);
    }

    /** @return iterable<string, array{string, \Closure(DbalUserDomainStore, array<int, string>): mixed, list<array{string, string}>}> statement that fails, write, audited action and target */
    public static function interruptedWrites(): iterable
    {
        $create = static fn(DbalUserDomainStore $store) => $store->save(42, 0, self::edit(['userId' => 7]), null);
        yield 'create' => ['INSERT ON user_domains_ldap', $create, [['user_domain.create', '0']]];
        yield 'save' => ['UPDATE ON user_domains_ldap', static fn(DbalUserDomainStore $store, array $revisions) => $store->save(42, 3, self::edit(['userId' => 7]), $revisions[3]), [['user_domain.save', '3']]];
        yield 'delete' => ['DELETE ON user_domains', static fn(DbalUserDomainStore $store, array $revisions) => $store->apply(42, 'delete', $revisions), [['user_domain.delete', '3'], ['user_domain.delete', '4']]];
        yield 'duplicate' => ['INSERT ON user_domains_ldap', static fn(DbalUserDomainStore $store, array $revisions) => $store->apply(42, 'duplicate', $revisions, 'Copy'), [['user_domain.duplicate', '3'], ['user_domain.duplicate', '4']]];
        yield 'make default' => ['UPDATE ON user_domains WHEN NEW.defdomain = 1', static fn(DbalUserDomainStore $store, array $revisions) => $store->apply(42, 'make-default', [4 => $revisions[4]]), [['user_domain.make_default', '4']]];
    }

    /**
     * @param \Closure(DbalUserDomainStore, array<int, string>): mixed $write
     * @param list<array{string, string}> $targets
     */
    #[DataProvider('interruptedWrites')]
    public function testAWriteThatFailsHalfwayIsRolledBackAndAuditedAsFailed(string $statement, \Closure $write, array $targets): void
    {
        $revisions = [3 => $this->store->find(3)->revision, 4 => $this->store->find(4)->revision];
        [$event, $condition] = explode(' WHEN ', $statement) + [1 => '1'];
        $this->database->executeStatement("CREATE TRIGGER interruption BEFORE $event WHEN $condition BEGIN SELECT RAISE(ABORT, 'interrupted'); END");

        $error = $this->refused(\Doctrine\DBAL\Exception::class, fn() => $write($this->store, $revisions));
        self::assertStringContainsString('interrupted', $error->getMessage());
        self::assertSame(array_map(static fn(array $target): array => [...$target, ...self::FAILED], $targets), $this->events());
    }

    /** An audit trail that cannot be written does not turn a finished change into a failed one. */
    public function testAChangeStandsWhenTheAuditTrailIsUnavailable(): void
    {
        $this->audit->failing = true;
        $this->store->apply(42, 'disable', [4 => $this->store->find(4)->revision]);
        self::assertFalse($this->store->find(4)->enabled);
    }

    public function testAnEventThatCannotBeWrittenDoesNotLoseTheNextOne(): void
    {
        $audited = [];
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$audited): void {
            $audited[] = $event->targetId;
            if (count($audited) === 1) {
                throw new \RuntimeException('The audit trail is unavailable.');
            }
        });
        new DbalUserDomainStore($this->database, $audit)->apply(42, 'disable', array_column($this->store->select('disable', [3, 4]), 'revision', 'id'));
        self::assertSame(['3', '4'], $audited);
    }

    /** @return iterable<string, array{string, list<int>, string, string, ?string}> operation, ids, title format, message, field */
    public static function invalidActions(): iterable
    {
        $selection = 'Invalid User Domain selection.';
        yield 'operation' => ['promote', [3], '', $selection, null];
        yield 'no domain' => ['delete', [], '', $selection, null];
        yield 'too many domains' => ['delete', range(1, 101), '', $selection, null];
        yield 'two defaults' => ['make-default', [3, 4], '', 'Select a single User Domain to make default.', null];
        yield 'no title format' => ['duplicate', [3], ' ', 'Enter a title format.', 'title_format'];
    }

    /** @param list<int> $ids */
    #[DataProvider('invalidActions')]
    public function testAnInvalidActionIsRefusedBeforeItIsConfirmedAndAgainBeforeItIsApplied(string $operation, array $ids, string $format, string $message, ?string $field): void
    {
        $error = $this->refused(UserDomainRejected::class, fn() => $this->store->apply(42, $operation, array_fill_keys($ids, 'x'), $format));
        self::assertInstanceOf(UserDomainRejected::class, $error);
        self::assertSame([$message, $field], [$error->getMessage(), $error->field]);
        self::assertSame([], $this->audit->events);
        // The format is entered on the confirmation page, so a selection has none yet.
        if ($field === null) {
            self::assertSame($message, $this->refused(UserDomainRejected::class, fn() => $this->store->select($operation, $ids))->getMessage());
        }
    }

    public function testASelectionIsRefusedWholeWhenOneDomainIsGoneOrChanged(): void
    {
        $revisions = array_column($this->store->select('delete', [4, 3]), 'revision', 'id');
        self::assertSame([4, 3], array_keys($revisions));
        $this->refused(UserDomainNotFound::class, fn() => $this->store->select('delete', [3, 99]));
        $this->refused(UserDomainNotFound::class, fn() => $this->store->apply(42, 'delete', [3 => $revisions[3], 99 => 'x']));
        $this->refused(UserDomainConflict::class, fn() => $this->store->apply(42, 'delete', [3 => $revisions[3], 4 => 'x']));
        $gone = ['user_domain.delete', '99', ...self::DENIED];
        $kept = static fn(string $id): array => ['user_domain.delete', $id, ...self::DENIED];
        self::assertSame([$kept('3'), $gone, $kept('3'), $kept('4')], $this->events());
    }

    /** An action on several domains leaves an audit event for each of them. */
    public function testAnActionChangesAndAuditsEverySelectedDomain(): void
    {
        $revisions = array_column($this->store->select('disable', [3, 4]), 'revision', 'id');
        $this->store->apply(42, 'disable', $revisions);
        self::assertSame(['', ''], $this->database->fetchFirstColumn('SELECT enabled FROM user_domains'));

        $revisions = array_column($this->store->select('duplicate', [3, 4]), 'revision', 'id');
        $this->store->apply(42, 'duplicate', $revisions, ' <domain_title> 2 ');
        $copy = $this->database->fetchAssociative("SELECT l.* FROM user_domains d JOIN user_domains_ldap l USING (domain_id) WHERE d.domain_name = 'Corp <LDAP> 2' AND d.enabled = '' AND d.defdomain = 0");
        $source = $this->database->fetchAssociative('SELECT * FROM user_domains_ldap WHERE domain_id = 3');
        self::assertIsArray($copy);
        self::assertIsArray($source);
        self::assertSame(['domain_id' => 5] + $source, $copy);

        $this->store->apply(42, 'delete', $revisions);
        self::assertSame(['Corp <LDAP> 2', 'Lab 2'], $this->database->fetchFirstColumn('SELECT domain_name FROM user_domains'));
        self::assertSame([5, 6], $this->database->fetchFirstColumn('SELECT domain_id FROM user_domains_ldap'));

        $events = [];
        foreach (['disable', 'duplicate', 'delete'] as $operation) {
            array_push($events, ['user_domain.' . $operation, '3', ...self::SUCCEEDED], ['user_domain.' . $operation, '4', ...self::SUCCEEDED]);
        }
        self::assertSame($events, $this->events());
        self::assertCount(3, array_unique(array_column($this->audit->events, 'correlationId')));
    }

    /** The name column holds 20 characters, and one copy that does not fit refuses them all. */
    public function testACopyWhoseNameDoesNotFitIsRefused(): void
    {
        $revisions = array_column($this->store->select('duplicate', [4, 3]), 'revision', 'id');
        $error = $this->refused(UserDomainRejected::class, fn() => $this->store->apply(42, 'duplicate', $revisions, '<domain_title> copied it'));
        self::assertInstanceOf(UserDomainRejected::class, $error);
        self::assertSame(['Duplicated Domain Name must be between 1 and %max% characters.', 'title_format', ['%max%' => 20]], [$error->getMessage(), $error->field, $error->parameters]);
        self::assertSame([['user_domain.duplicate', '4', ...self::DENIED], ['user_domain.duplicate', '3', ...self::DENIED]], $this->events());
    }

    public function testADomainWithoutADirectoryRowShowsTheSiteDefaultsAndGetsItsRowOnSave(): void
    {
        $this->database->executeStatement('DELETE FROM user_domains_ldap WHERE domain_id = 4');
        $this->database->executeStatement('DELETE FROM user_auth WHERE id = 7');
        $this->database->executeStatement("UPDATE settings SET value = '70000' WHERE name = 'ldap_port'");
        $this->database->executeStatement("INSERT INTO settings VALUES ('ldap_version', '2'), ('ldap_encryption', '9'), ('ldap_referrals', '1'), ('ldap_mode', '2')");

        $state = $this->store->find(4);
        self::assertSame(['ldap.default.test', 389, 636, 2, 0, 1, 2], [$state->server, $state->port, $state->portSsl, $state->protoVersion, $state->encryption, $state->referrals, $state->mode]);
        self::assertFalse($state->hasStoredPassword);
        // The template account was deleted: the page names it by its id instead of showing another one.
        self::assertSame([0 => 'No User', 42 => 'admin', 7 => '#7'], $state->templateUsers);

        $this->store->save(42, 4, self::edit(['server' => 'ad.lab.test']), $state->revision);
        self::assertSame('ad.lab.test', $this->database->fetchOne('SELECT server FROM user_domains_ldap WHERE domain_id = 4'));
        $this->expectException(UserDomainNotFound::class);
        $this->store->find(99);
    }

    /** @return array<string, array{string, int}> column => property, limit */
    private static function textLimits(): array
    {
        return [
            'dn' => ['dn', 128], 'group_dn' => ['groupDn', 128], 'group_attrib' => ['groupAttrib', 128], 'search_base' => ['searchBase', 128], 'search_filter' => ['searchFilter', 512],
            'specific_dn' => ['specificDn', 128], 'specific_password' => ['specificPassword', 128], 'cn_full_name' => ['cnFullName', 50], 'cn_email' => ['cnEmail', 50],
        ];
    }

    /**
     * Runs a write that must be refused, and checks that every record is as it was.
     *
     * @param class-string<\Throwable> $expected
     * @param \Closure(): mixed $write
     */
    private function refused(string $expected, \Closure $write): \Throwable
    {
        $before = $this->userDomainRecords($this->database);
        try {
            $write();
        } catch (\Throwable $error) {
            self::assertInstanceOf($expected, $error);
            self::assertSame($before, $this->userDomainRecords($this->database));
            self::assertFalse($this->database->isTransactionActive());

            return $error;
        }
        self::fail('The write was not refused.');
    }

    /** @return list<array{string, string, string, string}> action, target, decision, outcome */
    private function events(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->decision, $event->outcome], $this->audit->events);
    }
}
