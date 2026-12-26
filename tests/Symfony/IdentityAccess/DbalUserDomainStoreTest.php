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
use PHPUnit\Framework\TestCase;

/** What the User Domain store refuses, and that a refused or failed change leaves every record as it was. */
abstract class DbalUserDomainStoreFixture extends TestCase
{
    use UserDomainRecords;

    protected const array DENIED = [AuditEvent::DENIED, AuditEvent::DENIED];

    protected const array FAILED = [AuditEvent::ALLOWED, AuditEvent::FAILED];

    protected const array SUCCEEDED = [AuditEvent::ALLOWED, AuditEvent::SUCCEEDED];

    protected Connection $database;

    protected RecordingAuditTrail $audit;

    protected DbalUserDomainStore $store;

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

    /** @return iterable<string, array{list<string>}> */
    public static function authorizedActors(): iterable
    {
        yield 'console through a group' => [['DELETE FROM user_auth_realm WHERE realm_id = 8', "INSERT INTO user_auth_group (id, name, enabled) VALUES (5, 'Operators', 'on')",
            'INSERT INTO user_auth_group_members (group_id, user_id) VALUES (5, 42)', 'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (5, 8)']];
        foreach (['no guest' => '0', 'empty guest' => '', 'another guest' => '7', 'another guest by name' => 'ldap_template'] as $case => $guest) {
            yield $case => [["INSERT INTO settings VALUES ('guest_user', '$guest')"]];
        }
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

    /** @return array<string, array{string, int}> column => property, limit */
    protected static function textLimits(): array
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
    protected function refused(string $expected, \Closure $write): \Throwable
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
    protected function events(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->decision, $event->outcome], $this->audit->events);
    }
}

pest()->extend(DbalUserDomainStoreFixture::class);

dataset('invalid edits', DbalUserDomainStoreFixture::invalidEdits(...));

dataset('unauthorized actors', DbalUserDomainStoreFixture::unauthorizedActors(...));

dataset('authorized actors', DbalUserDomainStoreFixture::authorizedActors(...));

dataset('interrupted writes', DbalUserDomainStoreFixture::interruptedWrites(...));

dataset('invalid actions', DbalUserDomainStoreFixture::invalidActions(...));

/**
 * @param array<string, mixed> $changes
 * @param array<string, int> $parameters
 */
test('an invalid edit names its field and changes nothing', function (array $changes, string $field, string $message, array $parameters): void {
    $revision = $this->store->find(3)->revision;
    foreach ([0, 3] as $id) {
        $error = $this->refused(UserDomainRejected::class, fn() => $this->store->save(42, $id, self::edit($changes), $revision));
        expect($error)->toBeInstanceOf(UserDomainRejected::class);
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, $field, $parameters]);
    }
    expect($this->audit->events)->toBe([]);
})->with('invalid edits');

/** The limits count characters, as the columns do. */
test('the longest values are stored whole', function (): void {
    $limits = self::textLimits();
    $changes = ['domainName' => str_repeat('é', 20), 'server' => str_repeat('é', 128), 'port' => 65535, 'portSsl' => 1];
    foreach ($limits as [$property, $max]) {
        $changes[$property] = str_repeat('é', $max);
    }
    $id = $this->store->save(42, 0, self::edit($changes), null);

    expect($this->database->fetchOne('SELECT domain_name FROM user_domains WHERE domain_id = ?', [$id]))->toBe($changes['domainName']);
    $row = $this->database->fetchAssociative('SELECT * FROM user_domains_ldap WHERE domain_id = ?', [$id]);
    expect($row)->toBeArray();
    expect([$row['server'], $row['port'], $row['port_ssl']])->toBe([$changes['server'], 65535, 1]);
    foreach ($limits as $field => [, $max]) {
        expect($row[$field])->toBe(str_repeat('é', $max), $field);
    }
    expect($this->events())->toBe([['user_domain.create', (string) $id, ...self::SUCCEEDED]]);
});

/** @param list<string> $changes */
test('an actor who may no longer manage users changes nothing', function (array $changes, int $actor): void {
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
    expect($this->events())->toBe($actor === 0 ? [] : $events);
})->with('unauthorized actors');

/** @param list<string> $changes */
test('an actor who may manage users is not refused', function (array $changes): void {
    foreach ($changes as $change) {
        $this->database->executeStatement($change);
    }
    expect($this->store->save(42, 3, self::edit(['domainName' => 'Renamed']), $this->store->find(3)->revision))->toBe(3);
    expect($this->store->find(3)->domainName)->toBe('Renamed');
    expect($this->events())->toBe([['user_domain.save', '3', ...self::SUCCEEDED]]);
})->with('authorized actors');

/** Domain logins copy the template account, which is disabled for that: it must be a local one. */
test('only a local account can be the template', function (): void {
    $this->database->insert('user_auth', ['id' => 8, 'username' => 'directory', 'realm' => 3, 'enabled' => 'on', 'locked' => '']);
    foreach ([8, 99] as $userId) {
        $error = $this->refused(UserDomainRejected::class, fn() => $this->store->save(42, 0, self::edit(['userId' => $userId]), null));
        expect($error)->toBeInstanceOf(UserDomainRejected::class);
        expect([$error->getMessage(), $error->field])->toBe(['Select a valid local User Template.', 'user_id']);
    }
    expect($this->events())->toBe(array_fill(0, 2, ['user_domain.create', '0', ...self::DENIED]));
});

test('a changed or deleted domain is not saved', function (): void {
    $revision = $this->store->find(3)->revision;
    foreach ([null, '', $this->store->find(4)->revision] as $other) {
        $this->refused(UserDomainConflict::class, fn() => $this->store->save(42, 3, self::edit(), $other));
    }
    $this->database->executeStatement('DELETE FROM user_domains WHERE domain_id = 3');
    $this->refused(UserDomainNotFound::class, fn() => $this->store->save(42, 3, self::edit(), $revision));
    expect($this->events())->toBe(array_fill(0, 4, ['user_domain.save', '3', ...self::DENIED]));
});

/** A change to any stored value, the hidden search password included, makes an open page stale. */
test('the revision covers every stored value', function (): void {
    $seen = [$this->store->find(4)->revision];
    foreach (['user_domains', 'user_domains_ldap'] as $table) {
        $row = $this->database->fetchAssociative('SELECT * FROM ' . $table . ' WHERE domain_id = 4');
        expect($row)->toBeArray();
        unset($row['domain_id']);
        foreach ($row as $column => $value) {
            $this->database->update($table, [$column => is_int($value) ? $value + 1 : $value . 'x'], ['domain_id' => 4]);
            $revision = $this->store->find(4)->revision;
            self::assertNotContains($revision, $seen, $column);
            $seen[] = $revision;
        }
    }
    expect($seen)->toHaveCount(24);
});

/**
 * @param \Closure(DbalUserDomainStore, array<int, string>): mixed $write
 * @param list<array{string, string}> $targets
 */
test('a write that fails halfway is rolled back and audited as failed', function (string $statement, \Closure $write, array $targets): void {
    $revisions = [3 => $this->store->find(3)->revision, 4 => $this->store->find(4)->revision];
    [$event, $condition] = explode(' WHEN ', $statement) + [1 => '1'];
    $this->database->executeStatement("CREATE TRIGGER interruption BEFORE $event WHEN $condition BEGIN SELECT RAISE(ABORT, 'interrupted'); END");

    $error = $this->refused(\Doctrine\DBAL\Exception::class, fn() => $write($this->store, $revisions));
    expect($error->getMessage())->toContain('interrupted');
    expect($this->events())->toBe(array_map(static fn(array $target): array => [...$target, ...self::FAILED], $targets));
})->with('interrupted writes');

/** An audit trail that cannot be written does not turn a finished change into a failed one. */
test('a change stands when the audit trail is unavailable', function (): void {
    $this->audit->failing = true;
    $this->store->apply(42, 'disable', [4 => $this->store->find(4)->revision]);
    expect($this->store->find(4)->enabled)->toBeFalse();
});

test('an event that cannot be written does not lose the next one', function (): void {
    $audited = [];
    $audit = $this->createStub(AuditTrail::class);
    $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$audited): void {
        $audited[] = $event->targetId;
        if (count($audited) === 1) {
            throw new \RuntimeException('The audit trail is unavailable.');
        }
    });
    new DbalUserDomainStore($this->database, $audit)->apply(42, 'disable', array_column($this->store->select('disable', [3, 4]), 'revision', 'id'));
    expect($audited)->toBe(['3', '4']);
});

/** @param list<int> $ids */
test('an invalid action is refused before it is confirmed and again before it is applied', function (string $operation, array $ids, string $format, string $message, ?string $field): void {
    $error = $this->refused(UserDomainRejected::class, fn() => $this->store->apply(42, $operation, array_fill_keys($ids, 'x'), $format));
    expect($error)->toBeInstanceOf(UserDomainRejected::class);
    expect([$error->getMessage(), $error->field])->toBe([$message, $field]);
    expect($this->audit->events)->toBe([]);
    // The format is entered on the confirmation page, so a selection has none yet.
    if ($field === null) {
        expect($this->refused(UserDomainRejected::class, fn() => $this->store->select($operation, $ids))->getMessage())->toBe($message);
    }
})->with('invalid actions');

test('a selection is refused whole when one domain is gone or changed', function (): void {
    $revisions = array_column($this->store->select('delete', [4, 3]), 'revision', 'id');
    expect(array_keys($revisions))->toBe([4, 3]);
    $this->refused(UserDomainNotFound::class, fn() => $this->store->select('delete', [3, 99]));
    $this->refused(UserDomainNotFound::class, fn() => $this->store->apply(42, 'delete', [3 => $revisions[3], 99 => 'x']));
    $this->refused(UserDomainConflict::class, fn() => $this->store->apply(42, 'delete', [3 => $revisions[3], 4 => 'x']));
    $gone = ['user_domain.delete', '99', ...self::DENIED];
    $kept = static fn(string $id): array => ['user_domain.delete', $id, ...self::DENIED];
    expect($this->events())->toBe([$kept('3'), $gone, $kept('3'), $kept('4')]);
});

/** An action on several domains leaves an audit event for each of them. */
test('an action changes and audits every selected domain', function (): void {
    $revisions = array_column($this->store->select('disable', [3, 4]), 'revision', 'id');
    $this->store->apply(42, 'disable', $revisions);
    expect($this->database->fetchFirstColumn('SELECT enabled FROM user_domains'))->toBe(['', '']);

    $revisions = array_column($this->store->select('duplicate', [3, 4]), 'revision', 'id');
    $this->store->apply(42, 'duplicate', $revisions, ' <domain_title> 2 ');
    $copy = $this->database->fetchAssociative("SELECT l.* FROM user_domains d JOIN user_domains_ldap l USING (domain_id) WHERE d.domain_name = 'Corp <LDAP> 2' AND d.enabled = '' AND d.defdomain = 0");
    $source = $this->database->fetchAssociative('SELECT * FROM user_domains_ldap WHERE domain_id = 3');
    expect($copy)->toBeArray();
    expect($source)->toBeArray();
    expect($copy)->toBe(['domain_id' => 5] + $source);

    $this->store->apply(42, 'delete', $revisions);
    expect($this->database->fetchFirstColumn('SELECT domain_name FROM user_domains'))->toBe(['Corp <LDAP> 2', 'Lab 2']);
    expect($this->database->fetchFirstColumn('SELECT domain_id FROM user_domains_ldap'))->toBe([5, 6]);

    $events = [];
    foreach (['disable', 'duplicate', 'delete'] as $operation) {
        array_push($events, ['user_domain.' . $operation, '3', ...self::SUCCEEDED], ['user_domain.' . $operation, '4', ...self::SUCCEEDED]);
    }
    expect($this->events())->toBe($events);
    expect(array_unique(array_column($this->audit->events, 'correlationId')))->toHaveCount(3);
});

/** The name column holds 20 characters, and one copy that does not fit refuses them all. */
test('a copy whose name does not fit is refused', function (): void {
    $revisions = array_column($this->store->select('duplicate', [4, 3]), 'revision', 'id');
    $error = $this->refused(UserDomainRejected::class, fn() => $this->store->apply(42, 'duplicate', $revisions, '<domain_title> copied it'));
    expect($error)->toBeInstanceOf(UserDomainRejected::class);
    expect([$error->getMessage(), $error->field, $error->parameters])->toBe(['Duplicated Domain Name must be between 1 and %max% characters.', 'title_format', ['%max%' => 20]]);
    expect($this->events())->toBe([['user_domain.duplicate', '4', ...self::DENIED], ['user_domain.duplicate', '3', ...self::DENIED]]);
});

test('a domain without a directory row shows the site defaults and gets its row on save', function (): void {
    $this->database->executeStatement('DELETE FROM user_domains_ldap WHERE domain_id = 4');
    $this->database->executeStatement('DELETE FROM user_auth WHERE id = 7');
    $this->database->executeStatement("UPDATE settings SET value = '70000' WHERE name = 'ldap_port'");
    $this->database->executeStatement("INSERT INTO settings VALUES ('ldap_version', '2'), ('ldap_encryption', '9'), ('ldap_referrals', '1'), ('ldap_mode', '2')");

    $state = $this->store->find(4);
    expect([$state->server, $state->port, $state->portSsl, $state->protoVersion, $state->encryption, $state->referrals, $state->mode])->toBe(['ldap.default.test', 389, 636, 2, 0, 1, 2]);
    expect($state->hasStoredPassword)->toBeFalse();
    // The template account was deleted: the page names it by its id instead of showing another one.
    expect($state->templateUsers)->toBe([0 => 'No User', 42 => 'admin', 7 => '#7']);

    $this->store->save(42, 4, self::edit(['server' => 'ad.lab.test']), $state->revision);
    expect($this->database->fetchOne('SELECT server FROM user_domains_ldap WHERE domain_id = 4'))->toBe('ad.lab.test');
    $this->expectException(UserDomainNotFound::class);
    $this->store->find(99);
});
