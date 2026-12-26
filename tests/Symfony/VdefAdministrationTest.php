<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\VdefAdministration;

use Doctrine\DBAL\DriverManager;
use Kadupul\GraphDefinition\Domain\VdefListCriteria;
use Kadupul\GraphDefinition\Infrastructure\Legacy\LegacyVdefEditor;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DoctrineVdefCatalog;
use Kadupul\Platform\Contract\LegacyConfiguration;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'INSERT INTO settings VALUES (\'auth_method\', \'1\'), (\'guest_user\', \'guest\')',
        'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT)',
        "INSERT INTO user_auth VALUES (42, 'operator', 'on', '', '', '')",
        'CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)',
        'INSERT INTO user_auth_realm VALUES (42, 8), (42, 14)',
        'CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)',
        'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
        'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)',
        'CREATE TABLE vdef (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, name TEXT)',
        'CREATE TABLE vdef_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, vdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)',
        'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, vdef_id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER)',
        "INSERT INTO vdef VALUES (1, 'hash-one', 'Traffic <peak>'), (2, 'hash-two', 'Unused')",
        "INSERT INTO vdef_items VALUES (11, 'item-one', 1, 1, 4, 'CURRENT_DATA_SOURCE'), (12, 'item-two', 1, 2, 1, '8'), (21, 'item-three', 2, 1, 6, 'custom')",
        'INSERT INTO graph_templates_item VALUES (1, 1, 5, 0), (2, 1, 0, 7), (3, 1, 5, 0)',
    ] as $sql) {
        $this->database->executeStatement($sql);
    }
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->editor = new LegacyVdefEditor($this->database, $configuration);
    $this->catalog = new DoctrineVdefCatalog($this->database);
});

test('bulk selection reads five hundred revisions in two queries', function (): void {
    $logger = new class extends \Psr\Log\AbstractLogger {
        public array $queries = [];
        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if (isset($context['sql'])) {
                $this->queries[] = $context['sql'];
            }
        }
    };
    $config = new \Doctrine\DBAL\Configuration();
    $config->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
    $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    $database->executeStatement('CREATE TABLE vdef (id INTEGER PRIMARY KEY, name TEXT)');
    $database->executeStatement('CREATE TABLE vdef_items (id INTEGER PRIMARY KEY, vdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');
    $ids = range(1, 500);
    foreach ($ids as $id) {
        $database->insert('vdef', ['id' => $id, 'name' => 'Selected ' . $id]);
        $database->insert('vdef_items', ['id' => $id, 'vdef_id' => $id, 'sequence' => 1, 'type' => 5, 'value' => '999']);
    }
    $catalog = new DoctrineVdefCatalog($database);
    $logger->queries = [];
    $selected = $catalog->selected($ids);
    expect($logger->queries)->toHaveCount(2)
        ->and($selected)->toHaveCount(500);
    foreach ($selected as $id => $record) {
        expect($record['id'])->toBe($id)
            ->and($record['name'])->toBe('Selected ' . $id)
            ->and($record['revision'])->toBe(\Kadupul\GraphDefinition\Domain\VdefRevision::fromState($record['name'], [['id' => $id, 'sequence' => 1, 'type' => 5, 'value' => '999']]));
    }
    $database->executeStatement('DELETE FROM vdef WHERE id = 500');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(500, $catalog->selected($ids));
    $database->close();
});

test('in use definition can be duplicated but cannot be deleted', function (): void {
    $this->editor->act(42, 'duplicate', [1], '<vdef_title> copy', [1 => revision(1)]);
    expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 3'))->toBe('Traffic <peak> copy')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id = 3'))->toBe(2);
    $this->expectExceptionMessage('VDEFs in use cannot be deleted.');
    $this->editor->act(42, 'delete', [1], '', [1 => revision(1)]);
});

test('caller owned transaction is preserved when mutation is refused', function (): void {
    $this->database->beginTransaction();
    $this->database->executeStatement("UPDATE vdef SET name='caller-private' WHERE id=2");
    expect(fn() => $this->editor->save(42, 2, 'should-not-save', revision(2)))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('VDEF writes require their own transaction.');
    }, message: 'Caller-owned transaction was accepted.');
    expect($this->database->isTransactionActive())->toBeTrue()
        ->and($this->database->fetchOne('SELECT name FROM vdef WHERE id=2'))->toBe('caller-private');
    $this->database->rollBack();
    expect($this->database->fetchOne('SELECT name FROM vdef WHERE id=2'))->toBe('Unused');
});

test('native caller transaction and doctrine nesting remain untouched', function (): void {
    $native = $this->database->getNativeConnection();
    expect($native)->toBeInstanceOf(\PDO::class);
    $native->beginTransaction();
    $this->database->executeStatement("UPDATE vdef SET name='caller-native' WHERE id=2");
    $nesting = $this->database->getTransactionNestingLevel();
    expect($nesting)->toBe(0);
    expect(fn() => $this->editor->save(42, 2, 'should-not-save', revision(2)))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('VDEF writes require their own transaction.');
    }, message: 'Native caller-owned transaction was accepted.');
    expect($native->inTransaction())->toBeTrue()
        ->and($this->database->getTransactionNestingLevel())->toBe($nesting)
        ->and($this->database->fetchOne('SELECT name FROM vdef WHERE id=2'))->toBe('caller-native');
    $native->rollBack();
    expect($this->database->fetchOne('SELECT name FROM vdef WHERE id=2'))->toBe('Unused');
});

test('list counts graph and template references and escapes search wildcards', function (): void {
    $page = $this->catalog->list(new VdefListCriteria('Traffic <', 1, 30, 'name', 'asc'));

    expect($page)->toHaveCount(1)
        ->and($page[0]->name)->toBe('Traffic <peak>')
        ->and($page[0]->graphs)->toBe(1)
        ->and($page[0]->templates)->toBe(1)
        ->and($this->catalog->count(new VdefListCriteria('Traffic <')))->toBe(1)
        ->and($this->catalog->list(new VdefListCriteria('', 1, 30, 'graphs', 'desc'))[0]->id)->toBe(1);
});

test('deleting referenced definition is rejected and whole bulk action rolls back', function (): void {
    expect(fn() => $this->editor->act(42, 'delete', [2, 1], '<vdef_title> (1)', [2 => revision(2), 1 => revision(1)]))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('VDEFs in use cannot be deleted.');
    }, message: 'A referenced VDEF must not be deleted.');

    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id = 2'))->toBe(1);
});

test('delete unused definition removes items but usage protects referenced ones', function (): void {
    $this->editor->act(42, 'delete', [2], '<vdef_title> (1)', [2 => revision(2)]);

    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef WHERE id = 2'))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id = 2'))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef WHERE id = 1'))->toBe(1);
});

test('references within the whole deletion selection do not block deletion', function (): void {
    $this->database->executeStatement("INSERT INTO vdef VALUES (3, 'hash-three', 'Nested target')");
    $this->database->executeStatement("INSERT INTO vdef_items VALUES (31, 'nested-ref', 2, 2, 5, '3 '), (32, 'return-ref', 3, 1, 5, '02')");
    $this->editor->act(42, 'delete', [2, 3], '<vdef_title> (1)', [2 => revision(2), 3 => revision(3)]);
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM vdef ORDER BY id')))->toBe([1])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id IN (2, 3)'))->toBe(0);
});

test('delete protects definitions referenced by another vdef item', function (): void {
    $this->database->executeStatement("INSERT INTO vdef VALUES (3, 'hash-three', 'Nested target')");
    $this->database->executeStatement("INSERT INTO vdef_items VALUES (31, 'nested-ref', 2, 2, 5, '3')");
    $row = $this->catalog->list(new VdefListCriteria('', 1, 30, 'name', 'asc'))[0];
    expect($row->id)->toBe(3)
        ->and($row->inUse())->toBeTrue()
        ->and($row->referencingVdefs)->toBe(1);

    expect(fn() => $this->editor->act(42, 'delete', [3], '<vdef_title> (1)', [3 => revision(3)]))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('VDEFs in use cannot be deleted.');
    }, message: 'A VDEF referenced by another VDEF must not be deleted.');

    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef WHERE id = 3'))->toBe(1)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id = 2'))->toBe(2);
});

test('legacy reference identity matches preview and deletion', function (string $value): void {
    $this->database->executeStatement("INSERT INTO vdef VALUES (3, 'hash-three', 'Nested target')");
    $this->database->insert('vdef_items', ['hash' => 'nested', 'vdef_id' => 2, 'sequence' => 2, 'type' => 5, 'value' => $value]);
    $this->database->insert('vdef_items', ['hash' => 'same-owner-alias', 'vdef_id' => 2, 'sequence' => 3, 'type' => 5, 'value' => '3']);
    $target = array_values(array_filter($this->catalog->list(new VdefListCriteria()), static fn($row): bool => $row->id === 3))[0];
    expect($target->referencingVdefs)->toBe(1, 'Distinct owners use the same PHP numeric identity as preview.')
        ->and($target->inUse())->toBeTrue();
    $this->database->executeStatement("DELETE FROM vdef_items WHERE hash = 'same-owner-alias'");
    $before = $this->database->fetchAllAssociative('SELECT * FROM vdef_items ORDER BY id');
    expect(fn() => $this->editor->act(42, 'delete', [3], '<vdef_title> (1)', [3 => revision(3)]))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('VDEFs in use cannot be deleted.');
    }, message: 'A preserved legacy reference was not protected.');
    expect($this->database->fetchAllAssociative('SELECT * FROM vdef_items ORDER BY id'))->toBe($before)
        ->and($this->database->fetchOne('SELECT name FROM vdef WHERE id = 3'))->toBe('Nested target');
})->with('legacy reference values');

test('self reference does not count as external usage', function (string $value): void {
    $this->database->insert('vdef', ['id' => 3, 'hash' => 'self-parent', 'name' => 'Self reference']);
    $this->database->insert('vdef_items', ['hash' => 'self-item', 'vdef_id' => 3, 'sequence' => 1, 'type' => 5, 'value' => $value]);
    $rows = array_values(array_filter($this->catalog->list(new VdefListCriteria()), static fn($row): bool => $row->id === 3));
    expect($rows[0]->referencingVdefs)->toBe(0)
        ->and($rows[0]->inUse())->toBeFalse();
})->with('legacy reference values');

test('deleting self reference removes owned items atomically', function (string $value): void {
    $this->database->insert('vdef', ['id' => 3, 'hash' => 'self-parent', 'name' => 'Self reference']);
    $this->database->insert('vdef_items', ['hash' => 'self-item', 'vdef_id' => 3, 'sequence' => 1, 'type' => 5, 'value' => $value]);
    $this->editor->act(42, 'delete', [3], '', [3 => revision(3)]);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef WHERE id = 3'))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef_items WHERE vdef_id = 3'))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM vdef'))->toBe(2);
})->with('legacy reference values');

dataset('legacy reference values', function (): array {
    return array_map(static fn(string $value): array => [$value], ['03', '3 ', ' 3', '+3', '3tail', '3.9', '3e0', '30e-1']);
});

test('duplicate rejects invalid names without partial copies', function (string $format): void {
    $parents = $this->database->fetchAllAssociative('SELECT * FROM vdef ORDER BY id');
    $items = $this->database->fetchAllAssociative('SELECT * FROM vdef_items ORDER BY id');
    expect(fn() => $this->editor->act(42, 'duplicate', [2], $format, [2 => revision(2)]))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Enter a valid VDEF name.');
    }, message: 'A duplicate name outside the save invariant was accepted.');
    expect($this->database->fetchAllAssociative('SELECT * FROM vdef ORDER BY id'))->toBe($parents)
        ->and($this->database->fetchAllAssociative('SELECT * FROM vdef_items ORDER BY id'))->toBe($items)
        ->and($this->database->isTransactionActive())->toBeFalse();
})->with('invalid duplicate titles');

dataset('invalid duplicate titles', function (): array {
    return array_map(static fn(string $value): array => [$value], ['', '  ', "bad\nname", "bad\rname", "bad\0name", str_repeat('é', 256), '<vdef_title>' . str_repeat('x', 250)]);
});

test('duplicate preserves sequence type and value and substitutes title', function (): void {
    $this->editor->act(42, 'duplicate', [1], '<vdef_title> copy', [1 => revision(1)]);

    $copy = $this->database->fetchAssociative("SELECT id, name FROM vdef WHERE name = 'Traffic <peak> copy'");
    expect($copy)->not->toBeFalse()
        ->and(array_map(static fn(array $row): array => ['sequence' => (int) $row['sequence'], 'type' => (int) $row['type'], 'value' => $row['value']], $this->database->fetchAllAssociative('SELECT sequence, type, value FROM vdef_items WHERE vdef_id = ? ORDER BY sequence', [(int) $copy['id']])))->toBe([
            ['sequence' => 1, 'type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
            ['sequence' => 2, 'type' => 1, 'value' => '8'],
        ]);
});

test('item create update and complete reorder are transactional', function (): void {
    $this->editor->saveItem(42, 1, 0, 6, 'quoted "value" & 50%', revision(1));
    $newItem = (int) $this->database->fetchOne("SELECT id FROM vdef_items WHERE vdef_id = 1 AND value = 'quoted \"value\" & 50%'");
    expect($newItem)->toBeGreaterThan(0);
    $staleRevision = revision(1);
    $this->editor->reorder(42, 1, [$newItem, 12, 11], $staleRevision);
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM vdef_items WHERE vdef_id = 1 ORDER BY sequence')))->toBe([$newItem, 12, 11]);

    try {
        $this->editor->reorder(42, 1, [11, 12], $staleRevision);
        $this->fail('The item order must include every current item exactly once.');
    } catch (\InvalidArgumentException) {
        expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM vdef_items WHERE vdef_id = 1 ORDER BY sequence')))->toBe([$newItem, 12, 11]);
    }
});

test('mutation rechecks realm inside transaction', function (): void {
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 14');

    expect(fn() => $this->editor->save(42, 2, 'Unauthorized change'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Access denied.');
    }, message: 'Removed graph administration realm must block writes.');

    expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('Unused');
});

test('mutation rechecks forced password change inside transaction', function (): void {
    $this->database->executeStatement("UPDATE user_auth SET must_change_password = 'on', password_change = 'on' WHERE id = 42");

    expect(fn() => $this->editor->save(42, 2, 'Unauthorized change'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Access denied.');
    }, message: 'A session that requires a password change must not write.');

    expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('Unused');
});

test('mutation rechecks account and console access for stale session actor', function (): void {
    $revocations = [
        "UPDATE user_auth SET enabled = '' WHERE id = 42",
        "UPDATE user_auth SET locked = 'on' WHERE id = 42",
        "UPDATE settings SET value = 'operator' WHERE name = 'guest_user'",
        "UPDATE settings SET value = '99' WHERE name = 'auth_method'",
        'DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 8',
    ];

    foreach ($revocations as $revoke) {
        $this->database->executeStatement("UPDATE user_auth SET enabled = 'on', locked = '', must_change_password = '', password_change = '' WHERE id = 42");
        $this->database->executeStatement("UPDATE settings SET value = 'guest' WHERE name = 'guest_user'");
        $this->database->executeStatement("UPDATE settings SET value = '1' WHERE name = 'auth_method'");
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42');
        $this->database->executeStatement('INSERT INTO user_auth_realm VALUES (42, 8), (42, 14)');
        // Prove this boundary starts from an authorized actor. Previous
        // revocations must not mask the revocation being tested.
        $this->editor->save(42, 2, 'Unused', revision(2));
        expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('Unused');
        $revision = revision(2);
        $this->database->executeStatement($revoke);
        try {
            // This models a request whose ConsoleAccess snapshot was
            // acquired before the account or console grant was revoked.
            $this->editor->save(42, 2, 'Unauthorized change', $revision);
            $this->fail('A stale console actor must not retain write access.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Access denied.');
        }

        expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('Unused');
    }
});

test('revision rejects stale parent and item editors', function (): void {
    $parentRevision = revision(2);
    $this->editor->save(42, 2, 'First writer', $parentRevision);
    try {
        $this->editor->save(42, 2, 'Stale writer', $parentRevision);
        $this->fail('A stale VDEF editor must not overwrite a newer name.');
    } catch (\InvalidArgumentException) {
        expect($this->database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('First writer');
    }

    $itemRevision = revision(2);
    $this->editor->saveItem(42, 2, 21, 6, 'first item writer', $itemRevision);
    try {
        $this->editor->saveItem(42, 2, 21, 6, 'stale item writer', $itemRevision);
        $this->fail('A stale item editor must not overwrite a newer item value.');
    } catch (\InvalidArgumentException) {
        expect($this->database->fetchOne('SELECT value FROM vdef_items WHERE id = 21'))->toBe('first item writer');
    }
});

test('revision rejects stale same item set reorder', function (): void {
    $revision = revision(1);
    $ids = array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM vdef_items WHERE vdef_id = 1 ORDER BY sequence, id'));
    $reordered = array_reverse($ids);
    $this->editor->reorder(42, 1, $reordered, $revision);

    try {
        $this->editor->reorder(42, 1, $ids, $revision);
        $this->fail('A stale same-ID reorder must not overwrite a newer item order.');
    } catch (\InvalidArgumentException) {
        expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM vdef_items WHERE vdef_id = 1 ORDER BY sequence, id')))->toBe($reordered);
    }
});

function revision(int $id): string
{
    return (string) test()->catalog->find($id)['revision'];
}

dataset('malformed selections', function (): array {
    return [
        'an order with a text id' => ['reorder', ['11', 12], 'The VDEF item order is invalid.'],
        'an order with an id below one' => ['reorder', [0, 12], 'The VDEF item order is invalid.'],
        'an unknown action' => ['rename', [1], 'Invalid VDEF action.'],
        'an action on no VDEF' => ['delete', [], 'Invalid VDEF action.'],
        'an action with a text id' => ['delete', ['2'], 'Invalid VDEF action.'],
        'an action with an id past the column' => ['delete', [2, 100000000], 'Invalid VDEF action.'],
        'an action repeating an id' => ['delete', [2, 2], 'Invalid VDEF action.'],
        'a confirmation with a text id' => ['selected', ['2'], 'Invalid VDEF selection.'],
        'a confirmation repeating an id' => ['selected', [2, 2], 'Invalid VDEF selection.'],
    ];
});

test('a malformed selection is refused and nothing changes', function (string $operation, array $ids, string $message): void {
    $stored = fn(): array => [$this->database->fetchAllAssociative('SELECT * FROM vdef ORDER BY id'), $this->database->fetchAllAssociative('SELECT * FROM vdef_items ORDER BY id')];
    $before = $stored();
    $revision = revision(1);
    expect(fn() => match ($operation) {
        'reorder' => $this->editor->reorder(42, 1, $ids, $revision),
        'selected' => $this->catalog->selected($ids),
        default => $this->editor->act(42, $operation, $ids),
    })->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'A malformed selection was accepted.');
    expect($stored())->toBe($before);
})->with('malformed selections');
