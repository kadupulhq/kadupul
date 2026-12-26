<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SnmpOptionStore;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\SnmpOptionEntry;
use Kadupul\Automation\Domain\SnmpOptionEntryChange;
use Kadupul\Automation\Domain\SnmpOptionSet;
use Kadupul\Automation\Infrastructure\Persistence\DbalSnmpOptionStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Psr\Log\AbstractLogger;

const V2 = ['snmp_version' => 2, 'snmp_port' => 161, 'snmp_timeout' => 500, 'snmp_retries' => 3, 'max_oids' => 10, 'bulk_walk_size' => -1,
    'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_context' => '', 'snmp_engine_id' => ''];
const NO_CREDENTIALS = ['snmp_community' => '', 'snmp_username' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];
const V3_SECRETS = ['snmp_username' => 'copy-user', 'snmp_password' => 'copy-auth-pass', 'snmp_priv_passphrase' => 'copy-priv-pass'];

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $statements = new class extends AbstractLogger {
        /** @var list<string> */
        public array $sql = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if (is_string($context['sql'] ?? null)) {
                $this->sql[] = $context['sql'];
            }
        }
    };
    $this->statements = $statements;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => IdentityLessConnection::class], (new Configuration())->setMiddlewares([new Middleware($statements)]));
    foreach ([
        "CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, snmp_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0,
                snmp_version INT NOT NULL DEFAULT 1, snmp_community TEXT NOT NULL, snmp_port INT NOT NULL DEFAULT 161, snmp_timeout INT NOT NULL DEFAULT 500,
                snmp_retries INT NOT NULL DEFAULT 3, max_oids INT DEFAULT 10, bulk_walk_size INT DEFAULT -1, snmp_username TEXT DEFAULT NULL,
                snmp_password TEXT DEFAULT NULL, snmp_auth_protocol TEXT DEFAULT '', snmp_priv_passphrase TEXT DEFAULT '', snmp_priv_protocol TEXT DEFAULT '',
                snmp_context TEXT DEFAULT '', snmp_engine_id TEXT DEFAULT '')",
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE automation_networks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, snmp_id INT)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new AutomationTemplateAccessDenied();
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalSnmpOptionStore($this->database, $access, $audit, $configuration, 'test-revision-key');
});

test('sets are created renamed and refuse stale or invalid names', function (): void {
    $id = $this->store->saveSet(7, null, 'Core <b> & "edge"', null);
    $set = $this->store->findSet($id);
    // Stored as entered: legacy neither trimmed nor encoded the name.
    expect($set->name)->toBe('Core <b> & "edge"');
    $this->store->saveSet(7, $id, 'Renamed', $set->revision);
    expect($this->database->fetchOne('SELECT name FROM automation_snmp WHERE id = ?', [$id]))->toBe('Renamed');
    foreach ([$set->revision, null, ''] as $stale) {
        expect(fn() => $this->store->saveSet(7, $id, 'Stale', $stale))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('changed since');
        }, message: 'A stale SNMP Option Set edit was accepted.');
    }
    foreach (['', "a\0b", "\xff", str_repeat('n', 101)] as $name) {
        expect(fn() => $this->store->saveSet(7, null, $name, null))->toThrow(\InvalidArgumentException::class, message: 'Accepted an invalid name.');
    }
    $this->store->saveSet(7, null, str_repeat('é', 100), null);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(2)
        ->and([$this->audit[0]->action, $this->audit[1]->action])->toBe(['automation.snmp_option.create', 'automation.snmp_option.edit'])
        ->and(array_slice($this->checkedInTransaction, 0, 2))->toBe([true, true]);
});

test('entries append keep or replace credentials and never return them', function (): void {
    $set = $this->store->saveSet(7, null, 'Core', null);
    // The installer and legacy saves leave ties and gaps in real tables.
    $this->database->insert('automation_snmp_items', ['snmp_id' => $set, 'sequence' => 4, 'snmp_version' => 1, 'snmp_community' => 'legacy', 'snmp_auth_protocol' => '']);
    $created = $this->store->saveEntry(7, $set, null, new SnmpOptionEntryChange(V2, false, ['snmp_community' => 'secret-community'] + NO_CREDENTIALS), null);
    $row = $this->database->fetchAssociative('SELECT * FROM automation_snmp_items WHERE id = ?', [$created]);
    expect([(string) $row['sequence'], $row['snmp_community'], (string) $row['snmp_version']])->toBe(['5', 'secret-community', '2']);

    $entry = $this->store->findEntry($set, $created);
    expect(serialize($entry))->not->toContain('secret-community')
        ->and(serialize($this->store->entries($set)))->not->toContain('secret-community');
    // The revision reaches the page, so it must not be a digest anyone can recompute from guessed credentials.
    $stored = $this->database->fetchAssociative('SELECT * FROM automation_snmp_items WHERE id = ?', [$created]);
    $values = array_map(static fn(string $column): ?string => $stored[$column] === null ? null : (string) $stored[$column], ['id', 'snmp_id', ...SnmpOptionEntryChange::COLUMNS]);
    expect($entry->revision)->not->toBe(hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)))
        ->toBe(SnmpOptionEntry::revisionOf($stored, 'test-revision-key'))
        ->not->toBe(SnmpOptionEntry::revisionOf($stored, 'another-key'))
        ->and($this->store->entries($set)->entries[0]->authProtocol)->toBe('[None]');

    $v3 = ['snmp_version' => 3, 'snmp_auth_protocol' => 'SHA256', 'snmp_priv_protocol' => 'AES128'] + V2;
    $this->store->saveEntry(7, $set, $created, new SnmpOptionEntryChange($v3, false, ['snmp_community' => '', 'snmp_username' => 'ops', 'snmp_password' => 'authpass1', 'snmp_priv_passphrase' => 'privpass1']), $entry->revision);
    $entry = $this->store->findEntry($set, $created);
    // Keeping credentials changes only the settings.
    $this->store->saveEntry(7, $set, $created, new SnmpOptionEntryChange(['snmp_port' => 1161] + $v3, true, NO_CREDENTIALS), $entry->revision);
    $row = $this->database->fetchAssociative('SELECT snmp_port, snmp_username, snmp_password, snmp_priv_passphrase, snmp_auth_protocol FROM automation_snmp_items WHERE id = ?', [$created]);
    expect(array_map('strval', array_values($row)))->toBe(['1161', 'ops', 'authpass1', 'privpass1', 'SHA256']);

    // Leaving SNMPv3 clears its credentials and protocol settings; a kept community is required.
    $entry = $this->store->findEntry($set, $created);
    expect(fn() => $this->store->saveEntry(7, $set, $created, new SnmpOptionEntryChange(V2, true, NO_CREDENTIALS), $entry->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('SNMP versions 1 and 2 require a community.');
    }, message: 'A version 2 entry without a community was stored.');
    $this->store->saveEntry(7, $set, $created, new SnmpOptionEntryChange(V2, false, ['snmp_community' => 'again'] + NO_CREDENTIALS), $entry->revision);
    $row = $this->database->fetchAssociative('SELECT snmp_community, snmp_username, snmp_password, snmp_priv_passphrase, snmp_auth_protocol, snmp_priv_protocol FROM automation_snmp_items WHERE id = ?', [$created]);
    expect(array_values($row))->toBe(['again', '', '', '', '[None]', '[None]'])
        ->and($this->audit[array_key_last($this->audit)]->action)->toBe('automation.snmp_option.entry_edit');
    // Audit events name the change but never carry credential values.
    $recorded = serialize($this->audit);
    foreach (['secret-community', 'authpass1', 'privpass1', 'again'] as $secret) {
        expect($recorded)->not->toContain($secret);
    }
});

test('entries are scoped to their set and refuse stale or new kept credentials', function (): void {
    $first = $this->store->saveSet(7, null, 'First', null);
    $second = $this->store->saveSet(7, null, 'Second', null);
    $entry = $this->store->saveEntry(7, $first, null, new SnmpOptionEntryChange(V2, false, ['snmp_community' => 'c'] + NO_CREDENTIALS), null);
    $revision = $this->store->findEntry($first, $entry)->revision;
    expect($this->store->findEntry($second, $entry))->toBeNull();
    foreach ([
        'edit through another set' => fn() => $this->store->saveEntry(7, $second, $entry, new SnmpOptionEntryChange(V2, true, NO_CREDENTIALS), $revision),
        'delete through another set' => fn() => $this->store->deleteEntry(7, $second, $entry, $revision),
        'missing set' => fn() => $this->store->saveEntry(7, 99, null, new SnmpOptionEntryChange(V2, false, ['snmp_community' => 'c'] + NO_CREDENTIALS), null),
        'stale edit' => fn() => $this->store->saveEntry(7, $first, $entry, new SnmpOptionEntryChange(V2, true, NO_CREDENTIALS), 'stale'),
        'kept credentials for a new entry' => fn() => $this->store->saveEntry(7, $first, null, new SnmpOptionEntryChange(V2, true, NO_CREDENTIALS), null),
    ] as $case => $write) {
        expect(fn() => $write())->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . $case);
    }
    // Another administrator replacing the credentials makes an open editor stale.
    $this->database->update('automation_snmp_items', ['snmp_community' => 'rotated'], ['id' => $entry]);
    expect(fn() => $this->store->deleteEntry(7, $first, $entry, $revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('changed since');
    }, message: 'A stale delete was accepted.');
    $this->store->deleteEntry(7, $first, $entry, $this->store->findEntry($first, $entry)->revision);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe(0);
});

test('moves swap neighbours renumber densely and refuse boundaries and stale orders', function (): void {
    $set = $this->store->saveSet(7, null, 'Core', null);
    $other = $this->store->saveSet(7, null, 'Other', null);
    foreach ([[10, $set, 7], [11, $set, 0], [12, $set, 0], [13, $set, 3], [14, $other, 1]] as [$id, $snmpId, $sequence]) {
        $this->database->insert('automation_snmp_items', ['id' => $id, 'snmp_id' => $snmpId, 'sequence' => $sequence, 'snmp_community' => 'c']);
    }
    $entries = $this->store->entries($set);
    expect(array_map(static fn($entry): int => $entry->id, $entries->entries))->toBe([11, 12, 13, 10])
        ->and([$entries->first(), $entries->last()])->toBe([11, 10]);
    $this->store->moveEntry(7, $set, 12, 1, $entries->order);
    expect(sequences($set))->toBe([[11, 1], [13, 2], [12, 3], [10, 4]])
        ->and(sequences($other))->toBe([[14, 1]]);
    foreach ([[11, -1], [10, 1], [14, 1], [12, 2]] as [$id, $offset]) {
        expect(fn() => $this->store->moveEntry(7, $set, $id, $offset, $this->store->entries($set)->order))->toThrow(\InvalidArgumentException::class, message: 'Accepted a move past the boundary or from another set.');
    }
    expect(fn() => $this->store->moveEntry(7, $set, 13, -1, $entries->order))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('order changed');
    }, message: 'A stale order was accepted.');
    expect(sequences($set))->toBe([[11, 1], [13, 2], [12, 3], [10, 4]]);
});

test('bulk delete removes sets with their entries and leaves network references', function (): void {
    [$core, $edge, $kept] = sets(['Core', 'Edge', 'Kept']);
    $this->database->insert('automation_networks', ['name' => 'Office', 'snmp_id' => $core]);
    $revisions = revisions([$core, $edge]);
    expect(array_keys($this->store->findSets([$edge, 999, $core])))->toBe([$core, $edge])
        ->and($this->store->findSets([]))->toBe([]);

    $before = count($this->statements->sql);
    $this->store->deleteSets(7, [$core, $edge], $revisions);
    $two = count($this->statements->sql) - $before;
    expect(array_map('strval', $this->database->fetchFirstColumn('SELECT id FROM automation_snmp')))->toBe([(string) $kept])
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT DISTINCT snmp_id FROM automation_snmp_items')))->toBe([(string) $kept]);
    // Legacy left a network pointing at a deleted set; that is unchanged.
    expect((string) $this->database->fetchOne('SELECT snmp_id FROM automation_networks'))->toBe((string) $core);
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.snmp_option.delete', AuditEvent::SUCCEEDED])
        ->and($this->checkedInTransaction[array_key_last($this->checkedInTransaction)])->toBeTrue();

    // Fifty sets cost the same statements as two: nothing runs per selected row.
    $many = sets(array_map(static fn(int $number): string => 'Set ' . $number, range(1, 50)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->deleteSets(7, $many, $revisions);
    expect(count($this->statements->sql) - $before)->toBe($two)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(1);
});

test('bulk delete refuses stale missing and malformed selections without writing', function (): void {
    [$core, $edge] = sets(['Core', 'Edge']);
    $revisions = revisions([$core, $edge]);
    $checks = count($this->checkedInTransaction);
    foreach ([
        'empty' => [[], []],
        'unsorted' => [[$edge, $core], $revisions],
        'repeated' => [[$core, $core], [$core => $revisions[$core]]],
        'zero' => [[0], [0 => 'x']],
        'beyond the column' => [[4294967296], [4294967296 => 'x']],
        'text id' => [['1'], [1 => 'x']],
        'too many' => [range(1, 101), array_fill(1, 101, 'x')],
        'missing revision' => [[$core, $edge], [$core => $revisions[$core]]],
        'non-text revision' => [[$core], [$core => 1]],
    ] as $case => [$ids, $given]) {
        expect(fn() => $this->store->deleteSets(7, $ids, $given))->toThrow(\InvalidArgumentException::class, message: 'Accepted selection: ' . $case);
    }
    // A malformed selection is refused before a transaction or an actor check starts.
    expect($this->checkedInTransaction)->toHaveCount($checks);

    $this->database->update('automation_snmp', ['name' => 'Renamed'], ['id' => $edge]);
    foreach ([[[$core, $edge], $revisions, 'changed since'], [[$core, 999], [$core => $revisions[$core], 999 => 'x'], 'no longer exist']] as [$ids, $given, $message]) {
        try {
            $this->store->deleteSets(7, $ids, $given);
            $this->fail('Accepted a selection that should report: ' . $message);
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain($message);
        }
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe(4);

    // The entries go first; when the set rows cannot be removed, they come back.
    $this->database->executeStatement("CREATE TRIGGER refuse_set_delete BEFORE DELETE ON automation_snmp BEGIN SELECT RAISE(ABORT, 'refused'); END");
    try {
        $this->store->deleteSets(7, [$core], [$core => $revisions[$core]]);
        $this->fail('A failed deletion reported success.');
    } catch (\InvalidArgumentException $error) {
        $this->fail('A database failure was reported as a correctable refusal: ' . $error->getMessage());
    } catch (\Throwable) {
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe(4)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    $this->revoked = true;
    expect(fn() => $this->store->deleteSets(7, [$core], [$core => $revisions[$core]]))->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked actor deleted.');
    expect($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::DENIED);
});

test('unconfirmed deletion and duplication roll back and are audited', function (): void {
    [$core, $edge] = sets(['Core', 'Edge']);
    $revisions = revisions([$core, $edge]);
    $items = (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items');

    // A set row that survives its DELETE leaves the count short of the selection.
    $this->database->executeStatement('CREATE TRIGGER keep_core BEFORE DELETE ON automation_snmp WHEN OLD.id = ' . $core . ' BEGIN SELECT RAISE(IGNORE); END');
    try {
        $this->store->deleteSets(7, [$core, $edge], $revisions);
        $this->fail('An unconfirmed deletion was reported as done.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('SNMP Option Set deletion was not confirmed.');
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe($items)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    // MySQL answers 0 when an insert generated no ID; that is not a copy.
    $this->database->executeStatement('DROP TRIGGER keep_core');
    expect($this->database)->toBeInstanceOf(IdentityLessConnection::class);
    $this->database->identityLess = true;
    expect(fn() => $this->store->duplicateSets(7, [$core], [$core => $revisions[$core]], '<name> (1)'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('SNMP Option Set duplication was not confirmed.');
    }, message: 'An unconfirmed duplication was reported as done.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe($items)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);
});

test('duplicate copies entries with stored credentials inside the database', function (): void {
    [$core, $empty] = sets(['Core', 'Empty']);
    $this->database->executeStatement('DELETE FROM automation_snmp_items WHERE snmp_id = ?', [$empty]);
    $this->database->update('automation_snmp_items', ['bulk_walk_size' => 25, 'sequence' => 9], ['snmp_id' => $core, 'snmp_version' => 3]);
    $source = entryRows($core);

    $revisions = revisions([$core, $empty]);
    $before = count($this->statements->sql);
    $this->store->duplicateSets(7, [$core, $empty], $revisions, SnmpOptionSet::NAME_FORMAT);
    $two = array_slice($this->statements->sql, $before);
    $copies = $this->database->fetchAllKeyValue('SELECT name, id FROM automation_snmp WHERE id NOT IN (?, ?)', [$core, $empty]);
    expect(array_keys($copies))->toBe(['Core (1)', 'Empty (1)']);
    // Every column but the entry ID and its set is carried over, bulk_walk_size included.
    expect(entryRows((int) $copies['Core (1)']))->toBe($source)
        ->and(entryRows($core))->toBe($source)
        ->and(entryRows((int) $copies['Empty (1)']))->toBe([]);

    // The credentials never pass through PHP: no statement selects them, and one statement copies every entry.
    $copying = array_values(array_filter($two, static fn(string $sql): bool => str_contains($sql, 'INSERT INTO automation_snmp_items')));
    expect($copying)->toHaveCount(1);
    foreach ($two as $sql) {
        if ($sql !== $copying[0]) {
            expect($sql)->not->toContain('snmp_password')
                ->not->toContain('snmp_community');
        }
    }
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.snmp_option.duplicate', AuditEvent::SUCCEEDED]);
    foreach (['copy-community', ...array_values(V3_SECRETS)] as $secret) {
        expect(serialize($this->audit))->not->toContain($secret);
    }

    // One insert per copied set, and nothing else grows with the selection.
    $many = sets(array_map(static fn(int $number): string => 'Set ' . $number, range(1, 40)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->duplicateSets(7, $many, $revisions, '<name> copy');
    // Lock, one copy statement for all entries, and one insert per set.
    expect($two)->toHaveCount(4)
        ->and(count($this->statements->sql) - $before)->toBe(42)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_snmp WHERE name LIKE 'Set % copy'"))->toBe(40)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_snmp_items i INNER JOIN automation_snmp s ON s.id = i.snmp_id WHERE s.name LIKE 'Set % copy'"))->toBe(80);
});

test('duplicate names follow the legacy format and must fit the column', function (): void {
    expect(SnmpOptionSet::copyName('<name> (1)', 'Core'))->toBe('Core (1)')
        ->and(SnmpOptionSet::copyName('<name>/<name>', 'Core'))->toBe('Core/Core');
    // Without the token every copy gets the same name, as on the legacy page; other tokens are literal text.
    expect(SnmpOptionSet::copyName('Fixed <nom>', 'Core'))->toBe('Fixed <nom>')
        ->and(SnmpOptionSet::copyName('<name> (1)', str_repeat('é', 96)))->toBe(str_repeat('é', 96) . ' (1)');
    foreach ([['<name> (1)', str_repeat('n', 97)], ['', 'Core'], ['<name>', ''], [str_repeat('x', 256), 'Core'], ["<name>\n", 'Core'], ["<name>\0", 'Core'], ["\xff<name>", 'Core']] as [$format, $name]) {
        expect(fn() => SnmpOptionSet::copyName($format, $name))->toThrow(\InvalidArgumentException::class, message: 'Accepted the name format ' . json_encode($format, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    [$short, $long] = sets(['Short', str_repeat('n', 97)]);
    $revisions = revisions([$short, $long]);
    $sets = (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp');
    $entries = (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items');
    foreach ([
        'one name too long for the column' => fn() => $this->store->duplicateSets(7, [$short, $long], $revisions, '<name> (1)'),
        'empty format' => fn() => $this->store->duplicateSets(7, [$short], [$short => $revisions[$short]], ''),
        'stale' => fn() => $this->store->duplicateSets(7, [$short], [$short => 'stale'], '<name> (1)'),
        'missing' => fn() => $this->store->duplicateSets(7, [$short, 999], [$short => $revisions[$short], 999 => 'x'], '<name> (1)'),
        'unsorted' => fn() => $this->store->duplicateSets(7, [$long, $short], $revisions, '<name> (1)'),
    ] as $case => $write) {
        expect(fn() => $write())->toThrow(\InvalidArgumentException::class, message: 'Duplicated with ' . $case);
    }
    // A refusal for one set leaves no copy of another.
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe($sets)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp_items'))->toBe($entries);
});

test('revocation inside the transaction writes nothing and is audited', function (): void {
    $this->revoked = true;
    expect(fn() => $this->store->saveSet(7, null, 'Core', null))->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked actor wrote.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_snmp'))->toBe(0)
        ->and($this->audit[0]->outcome)->toBe(AuditEvent::DENIED);
});

test('defaults come from the legacy settings and fall back when unsupported', function (): void {
    expect($this->store->entryDefaults())->toBe(['snmp_version' => 2, 'snmp_port' => 161, 'snmp_timeout' => 500, 'snmp_retries' => 3, 'max_oids' => 10, 'bulk_walk_size' => 0,
        'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_context' => '', 'snmp_engine_id' => '']);
    foreach (['snmp_version' => '3', 'snmp_port' => '1161', 'snmp_timeout' => '900', 'snmp_retries' => '300', 'max_get_size' => '7', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES', 'snmp_community' => 'never-a-default'] as $name => $value) {
        $this->database->insert('settings', ['name' => $name, 'value' => $value]);
    }
    $defaults = $this->store->entryDefaults();
    expect([$defaults['snmp_version'], $defaults['snmp_port'], $defaults['snmp_timeout'], $defaults['snmp_retries'], $defaults['max_oids'], $defaults['snmp_auth_protocol'], $defaults['snmp_priv_protocol']])->toBe([3, 1161, 900, 3, 10, 'SHA', 'AES'])
        ->and(serialize($defaults))->not->toContain('never-a-default');
});

/**
 * Each set gets a community entry and an SNMPv3 entry holding credentials.
 *
 * @param list<string> $names
 * @return list<int>
 */
function sets(array $names): array
{
    $ids = [];
    foreach ($names as $name) {
        test()->database->insert('automation_snmp', ['name' => $name]);
        $ids[] = $id = (int) test()->database->lastInsertId();
        test()->database->insert('automation_snmp_items', ['snmp_id' => $id, 'sequence' => 1, 'snmp_version' => 2, 'snmp_community' => 'copy-community']);
        test()->database->insert('automation_snmp_items', ['snmp_id' => $id, 'sequence' => 2, 'snmp_version' => 3, 'snmp_community' => '', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES', 'snmp_context' => 'ctx', 'snmp_engine_id' => '80001f88'] + V3_SECRETS);
    }
    return $ids;
}

/**
 * @param list<int> $ids
 * @return array<int, string>
 */
function revisions(array $ids): array
{
    return array_map(static fn(SnmpOptionSet $set): string => $set->revision, test()->store->findSets($ids));
}

/** @return list<array<string, string|null>> a set's entries without their ID and set */
function entryRows(int $set): array
{
    return array_map(
        static fn(array $row): array => array_map(static fn(mixed $value): ?string => $value === null ? null : (string) $value, array_diff_key($row, ['id' => true, 'snmp_id' => true])),
        test()->database->fetchAllAssociative('SELECT * FROM automation_snmp_items WHERE snmp_id = ? ORDER BY sequence, id', [$set]),
    );
}

/** @return list<array{int, int}> */
function sequences(int $set): array
{
    return array_map(static fn(array $row): array => [(int) $row['id'], (int) $row['sequence']], test()->database->fetchAllAssociative('SELECT id, sequence FROM automation_snmp_items WHERE snmp_id = ? ORDER BY sequence, id', [$set]));
}

/** A connection whose last insert ID can be made to read 0, as MySQL reports an insert that generated none. */
final class IdentityLessConnection extends Connection
{
    public bool $identityLess = false;

    public function lastInsertId(): int|string
    {
        return $this->identityLess ? 0 : parent::lastInsertId();
    }
}
