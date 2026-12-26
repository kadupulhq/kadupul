<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\NotificationReceiverStore;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\NotificationReceiver;
use Kadupul\Platform\Domain\NotificationReceiverChange;
use Kadupul\Platform\Infrastructure\Persistence\DbalNotificationReceiverAccess;
use Kadupul\Platform\Infrastructure\Persistence\DbalNotificationReceiverStore;

const V2 = ['description' => 'NOC', 'hostname' => 'trap.example.net', 'disabled' => false, 'max_log_size' => 31, 'snmp_version' => 2,
    'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_engine_id' => '', 'snmp_port' => 162, 'snmp_message_type' => 1, 'notes' => ''];
const NO_CREDENTIALS = ['snmp_community' => '', 'snmp_username' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    // The cacti.sql columns, with their nullability and defaults.
    foreach ([
        "CREATE TABLE snmpagent_managers (id INTEGER PRIMARY KEY AUTOINCREMENT, hostname TEXT NOT NULL, description TEXT NOT NULL, disabled TEXT DEFAULT NULL,
                max_log_size INT NOT NULL, snmp_version INT NOT NULL DEFAULT 1, snmp_community TEXT NOT NULL DEFAULT '', snmp_username TEXT NOT NULL,
                snmp_password TEXT NOT NULL, snmp_auth_protocol TEXT NOT NULL, snmp_priv_passphrase TEXT NOT NULL, snmp_priv_protocol TEXT NOT NULL,
                snmp_engine_id TEXT DEFAULT NULL, snmp_port INT NOT NULL DEFAULT 161, snmp_message_type INT NOT NULL, notes TEXT)",
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(NotificationReceiverAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new NotificationReceiverAccessDenied(false);
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalNotificationReceiverStore($this->database, $access, $audit, $configuration, 'test-revision-key');
});

test('receivers are created with the legacy column values and never return credentials', function (): void {
    $id = $this->store->save(7, null, new NotificationReceiverChange(
        ['disabled' => true, 'notes' => "a\nb", 'description' => '  NOC <b>  '] + V2,
        false,
        ['snmp_community' => 'secret-community'] + NO_CREDENTIALS
    ), null);
    $row = $this->database->fetchAssociative('SELECT * FROM snmpagent_managers WHERE id = ?', [$id]);
    // Legacy trimmed description and hostname, stored 'on' for disabled, and empty SNMPv3 fields for other versions.
    expect([
        $row['description'], $row['disabled'], $row['snmp_community'], $row['snmp_username'], $row['snmp_password'], $row['snmp_auth_protocol'],
        $row['snmp_priv_passphrase'], $row['snmp_priv_protocol'], $row['snmp_engine_id'], $row['notes'],
        (string) $row['snmp_port'], (string) $row['snmp_version'], (string) $row['snmp_message_type'], (string) $row['max_log_size'],
    ])->toBe(['NOC <b>', 'on', 'secret-community', '', '', '', '', '', '', "a\nb", '162', '2', '1', '31']);
    $receiver = $this->store->find($id);
    expect($receiver)->not->toBeNull()
        ->and([$receiver->description, $receiver->disabled, $receiver->authProtocol, $receiver->privProtocol])->toBe(['NOC <b>', true, '[None]', '[None]'])
        ->and(serialize($receiver))->not->toContain('secret-community')
        ->and($this->store->find($id + 1))->toBeNull()
        ->and($this->audit[0]->action)->toBe('utilities.notification_receiver.create')
        ->and($this->checkedInTransaction)->toBe([true]);
});

test('revisions are keyed and cover credentials', function (): void {
    $id = $this->store->save(7, null, new NotificationReceiverChange(V2, false, ['snmp_community' => 'public'] + NO_CREDENTIALS), null);
    $stored = $this->database->fetchAssociative('SELECT * FROM snmpagent_managers WHERE id = ?', [$id]);
    $revision = $this->store->find($id)->revision;
    // The revision reaches the page, so it must not be a digest anyone can recompute from guessed credentials.
    $values = array_map(static fn(string $column): ?string => $stored[$column] === null ? null : (string) $stored[$column], ['id', ...NotificationReceiverChange::COLUMNS]);
    expect($revision)->not->toBe(hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)))
        ->toBe(NotificationReceiver::revisionOf($stored, 'test-revision-key'))
        ->not->toBe(NotificationReceiver::revisionOf($stored, 'another-key'));
    // Another administrator replacing only the community makes an open editor stale.
    $this->database->update('snmpagent_managers', ['snmp_community' => 'private'], ['id' => $id]);
    foreach ([$revision, null, ''] as $stale) {
        try {
            $this->store->save(7, $id, new NotificationReceiverChange(V2, true, NO_CREDENTIALS), $stale);
            $this->fail('A stale notification receiver edit was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('changed since');
        }
    }
    expect(fn() => $this->store->save(7, $id + 1, new NotificationReceiverChange(V2, true, NO_CREDENTIALS), $revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Notification receiver not found.');
    }, message: 'A missing receiver was edited.');
    $this->expectException(\LogicException::class);
    new DbalNotificationReceiverStore($this->database, $this->createMock(NotificationReceiverAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class), '');
});

test('credentials are kept or replaced and leaving version three clears them', function (): void {
    $v3 = ['snmp_version' => 3, 'snmp_auth_protocol' => 'SHA256', 'snmp_priv_protocol' => 'AES128', 'snmp_engine_id' => '0x80001f88'] + V2;
    $secrets = ['snmp_community' => '', 'snmp_username' => 'ops', 'snmp_password' => 'authpass1', 'snmp_priv_passphrase' => 'privpass1'];
    $id = $this->store->save(7, null, new NotificationReceiverChange($v3, false, $secrets), null);
    // Keeping credentials changes only the settings.
    $this->store->save(7, $id, new NotificationReceiverChange(['snmp_port' => 1162] + $v3, true, NO_CREDENTIALS), $this->store->find($id)->revision);
    $columns = 'SELECT snmp_port, snmp_username, snmp_password, snmp_priv_passphrase, snmp_auth_protocol, snmp_priv_protocol, snmp_engine_id FROM snmpagent_managers WHERE id = ?';
    expect(array_map('strval', array_values($this->database->fetchAssociative($columns, [$id]))))->toBe(['1162', 'ops', 'authpass1', 'privpass1', 'SHA256', 'AES128', '0x80001f88']);
    // A kept secret still has to match the submitted protocol.
    expect(fn() => $this->store->save(7, $id, new NotificationReceiverChange(['snmp_priv_protocol' => '[None]'] + $v3, true, NO_CREDENTIALS), $this->store->find($id)->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('together with its passphrase');
    }, message: 'A kept privacy passphrase without a protocol was stored.');
    // Leaving SNMPv3 clears its credentials and settings even when the rest are kept.
    $this->store->save(7, $id, new NotificationReceiverChange(V2, true, NO_CREDENTIALS), $this->store->find($id)->revision);
    expect(array_map('strval', array_values($this->database->fetchAssociative($columns, [$id]))))->toBe(['162', '', '', '', '', '', '']);
    // Audit events name the change but never carry credential values.
    $recorded = serialize($this->audit);
    foreach (['authpass1', 'privpass1'] as $secret) {
        expect($recorded)->not->toContain($secret);
    }
    expect($this->audit[array_key_last($this->audit)]->action)->toBe('utilities.notification_receiver.edit');
});

test('legacy control characters in kept credentials must be replaced', function (): void {
    // Legacy before the stripping fix could store these; they reach the snmptrap command line.
    $this->database->insert('snmpagent_managers', ['hostname' => 'h', 'description' => 'd', 'max_log_size' => 31, 'snmp_version' => 2, 'snmp_community' => "pub\nlic",
        'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_message_type' => 1]);
    $id = (int) $this->database->lastInsertId();
    $receiver = $this->store->find($id);
    // NULL legacy columns read as empty values.
    expect([$receiver->engineId, $receiver->notes, $receiver->disabled])->toBe(['', '', false]);
    expect(fn() => $this->store->save(7, $id, new NotificationReceiverChange(V2, true, NO_CREDENTIALS), $receiver->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('control characters');
    }, message: 'A kept control character was stored.');
    $this->store->save(7, $id, new NotificationReceiverChange(V2, false, ['snmp_community' => 'public'] + NO_CREDENTIALS), $receiver->revision);
    expect($this->database->fetchOne('SELECT snmp_community FROM snmpagent_managers WHERE id = ?', [$id]))->toBe('public');
});

test('changes reject unsupported values before any write', function (): void {
    $credentials = ['snmp_username' => 'ops', 'snmp_password' => 'authpass1', 'snmp_priv_passphrase' => '', 'snmp_community' => ''];
    $v3 = ['snmp_version' => 3, 'snmp_auth_protocol' => 'SHA', 'snmp_engine_id' => '0x80'] + V2;
    $cases = [
        [['hostname' => str_repeat('h', 101)] + V2, false, NO_CREDENTIALS],
        [['description' => str_repeat('é', 256)] + V2, false, NO_CREDENTIALS],
        [['hostname' => "\xff"] + V2, false, NO_CREDENTIALS],
        [['notes' => "a\0b"] + V2, false, NO_CREDENTIALS],
        [['max_log_size' => 0] + V2, false, NO_CREDENTIALS],
        [['snmp_port' => 0] + V2, false, NO_CREDENTIALS],
        [['snmp_message_type' => 3] + V2, false, NO_CREDENTIALS],
        [['snmp_auth_protocol' => 'SHA1'] + V2, false, NO_CREDENTIALS],
        // snmptrap receives the protocols as arguments, so only exact names pass.
        [['snmp_auth_protocol' => 'SHA256 -X x'] + $v3, false, $credentials],
        [['snmp_auth_protocol' => 'xMD5'] + $v3, false, $credentials],
        [['snmp_priv_protocol' => 'DES; x', 'snmp_priv_passphrase' => 'privpass1'] + $v3, false, ['snmp_priv_passphrase' => 'privpass1'] + $credentials],
        [array_diff_key(V2, ['notes' => true]), false, NO_CREDENTIALS],
        [['extra' => 1] + V2, false, NO_CREDENTIALS],
        [V2, false, ['snmp_community' => str_repeat('c', 101)] + NO_CREDENTIALS],
        [V2, true, ['snmp_community' => 'typed'] + NO_CREDENTIALS],
        [['snmp_engine_id' => ''] + $v3, false, $credentials],
        [$v3, false, ['snmp_username' => ''] + $credentials],
        [$v3, false, ['snmp_password' => 'short'] + $credentials],
        [['snmp_priv_protocol' => 'AES'] + $v3, false, $credentials],
    ];
    foreach ($cases as $index => [$settings, $keep, $secrets]) {
        expect(fn() => new NotificationReceiverChange($settings, $keep, $secrets))->toThrow(\InvalidArgumentException::class, message: 'Accepted invalid case ' . $index . '.');
    }
    // Keeping credentials is meaningless for a receiver that has none.
    expect(fn() => $this->store->save(7, null, new NotificationReceiverChange(V2, true, NO_CREDENTIALS), null))->toThrow(\InvalidArgumentException::class, message: 'A new receiver kept credentials.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_managers'))->toBe(0);
});

test('revocation inside the transaction writes nothing and is audited', function (): void {
    $this->revoked = true;
    expect(fn() => $this->store->save(7, null, new NotificationReceiverChange(V2, false, NO_CREDENTIALS), null))->toThrow(NotificationReceiverAccessDenied::class, message: 'A revoked actor wrote.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_managers'))->toBe(0)
        ->and($this->audit[0]->outcome)->toBe(AuditEvent::DENIED);
});

test('access delegates to the utilities policy and keeps the denial kind', function (): void {
    $utilities = $this->createMock(RrdCheckAccess::class);
    $utilities->method('authorize')->willReturnOnConsecutiveCalls(new Actor(7, 'admin'), $this->throwException(new RrdCheckAccessDenied(true)));
    $utilities->method('assertCurrent')->willThrowException(new RrdCheckAccessDenied(false));
    $access = new DbalNotificationReceiverAccess($utilities);
    expect($access->authorize()->id)->toBe(7);
    foreach ([[fn() => $access->authorize(), true], [fn() => $access->assertCurrent(7), false]] as [$call, $unauthenticated]) {
        expect(fn() => $call())->toThrow(function (NotificationReceiverAccessDenied $error) use (&$unauthenticated): void {
            expect($error->unauthenticated)->toBe($unauthenticated);
        }, message: 'Access was granted.');
    }
});

test('defaults come from the legacy settings and fall back when unsupported', function (): void {
    expect($this->store->defaults())->toBe(['description' => '', 'hostname' => '', 'disabled' => false, 'max_log_size' => 31, 'snmp_version' => 2, 'snmp_auth_protocol' => '[None]',
        'snmp_priv_protocol' => '[None]', 'snmp_engine_id' => '', 'snmp_port' => 161, 'snmp_message_type' => 1, 'notes' => '']);
    foreach (['snmp_version' => '3', 'snmp_port' => '1161', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES', 'snmp_community' => 'never-a-default'] as $name => $value) {
        $this->database->insert('settings', ['name' => $name, 'value' => $value]);
    }
    $defaults = $this->store->defaults();
    expect([$defaults['snmp_version'], $defaults['snmp_port'], $defaults['snmp_auth_protocol'], $defaults['snmp_priv_protocol']])->toBe([3, 1161, 'SHA', 'AES'])
        ->and(serialize($defaults))->not->toContain('never-a-default');
    $this->database->executeStatement("UPDATE settings SET value = '0' WHERE name IN ('snmp_version', 'snmp_port')");
    expect([$this->store->defaults()['snmp_version'], $this->store->defaults()['snmp_port']])->toBe([2, 161]);
});
