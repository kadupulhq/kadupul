<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CdefStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Query\CdefAccessDenied;
use Kadupul\GraphDefinition\Domain\CdefFilters;
use Kadupul\GraphDefinition\Domain\CdefFunctions;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DbalCdefPreferences;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DbalCdefStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\CdefReferenceReadiness;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalJsonFilterPreferences;

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE cdef (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT \'\', `system` INT NOT NULL DEFAULT 0, name TEXT NOT NULL)',
        'CREATE TABLE cdef_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT \'\', cdef_id INT NOT NULL, sequence INT NOT NULL, type INT NOT NULL, value TEXT NOT NULL)',
        'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, cdef_id INT, graph_template_id INT, local_graph_id INT)',
        'CREATE TABLE aggregate_graph_templates_item (id INTEGER PRIMARY KEY, cdef_id INT)',
        'CREATE TABLE aggregate_graphs_graph_item (id INTEGER PRIMARY KEY, cdef_id INT)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(CdefAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $native = $this->database->getNativeConnection();
        $this->checkedInTransaction[] = $native instanceof \PDO && $native->inTransaction();
        if ($this->revoked) {
            throw new CdefAccessDenied();
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalCdefStore($this->database, $access, $audit, $configuration, $this->createMock(CdefReferenceReadiness::class));
});

test('create and edit store the name as entered and refuse stale forms', function (): void {
    $id = $this->store->save(7, null, '<b>Bits & "bytes"</b>', null);
    $cdef = $this->store->find($id);
    expect($cdef->name)->toBe('<b>Bits & "bytes"</b>')
        ->and((string) $this->database->fetchOne('SELECT hash FROM cdef'))->toMatch('/\A[a-f0-9]{32}\z/');

    $this->store->save(7, $id, 'Fresh', $cdef->revision);
    foreach ([$cdef->revision, null, ''] as $stale) {
        expect(fn() => $this->store->save(7, $id, 'Stale', $stale))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('changed since');
        }, message: 'A stale CDEF edit was accepted.');
    }
    expect($this->store->find($id)->name)->toBe('Fresh');
    foreach (['', '   ', str_repeat('n', 256), "line\nbreak", "\xff"] as $invalid) {
        expect(fn() => $this->store->save(7, null, $invalid, null))->toThrow(\InvalidArgumentException::class, message: 'An invalid CDEF name was accepted.');
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM cdef'))->toBe(1)
        ->and(array_slice($this->checkedInTransaction, 0, 2))->toBe([true, true])
        ->and($this->audit[0]->action)->toBe('graph_definition.cdef.create');
});

test('items validate their type and render the legacy preview', function (): void {
    $inner = $this->store->save(7, null, 'Inner', null);
    item($inner, CdefFunctions::SPECIAL_DATA_SOURCE, 'CURRENT_DATA_SOURCE');
    $outer = $this->store->save(7, null, 'Outer', null);
    item($outer, CdefFunctions::CDEF, (string) $inner);
    item($outer, CdefFunctions::CUSTOM_STRING, '8');
    item($outer, CdefFunctions::OPERATOR, '3');
    item($outer, CdefFunctions::FUNCTION, '42');

    $cdef = $this->store->find($outer);
    expect($cdef->preview)->toBe('CURRENT_DATA_SOURCE,8,*,ABS')
        ->and(array_map(static fn($item): string => $item->label, $cdef->items))->toBe(['Inner', '8', '*', 'ABS'])
        ->and(array_map(static fn($item): int => $item->sequence, $cdef->items))->toBe([1, 2, 3, 4])
        ->and($this->store->find($inner)->items[0]->label)->toBe('Current Graph Item Data Source');

    foreach ([
        [CdefFunctions::FUNCTION, '59'], [CdefFunctions::OPERATOR, '6'], [CdefFunctions::SPECIAL_DATA_SOURCE, 'current_data_source'],
        [CdefFunctions::CDEF, '999'], [CdefFunctions::CDEF, '0' . $inner], [CdefFunctions::CUSTOM_STRING, ''],
        [CdefFunctions::CUSTOM_STRING, str_repeat('x', 151)], [3, '1'],
    ] as [$type, $value]) {
        expect(fn() => item($outer, $type, $value))->toThrow(\InvalidArgumentException::class, message: "Item type $type accepted '$value'.");
    }
    expect($this->store->find($outer)->items)->toHaveCount(4);

    $this->database->insert('settings', ['name' => 'rrdtool_version', 'value' => 'rrd-1.8.x']);
    expect($this->store->functions()['59'])->toBe('ROUND');
    item($outer, CdefFunctions::FUNCTION, '59');
    expect($this->store->find($outer)->preview)->toEndWith(',ROUND');
});

test('references cannot form a cycle', function (): void {
    $a = $this->store->save(7, null, 'A', null);
    $b = $this->store->save(7, null, 'B', null);
    $c = $this->store->save(7, null, 'C', null);
    item($a, CdefFunctions::CDEF, (string) $b);
    item($b, CdefFunctions::CDEF, (string) $c);
    foreach ([[$c, $a], [$a, $a], [$c, $c]] as [$owner, $target]) {
        expect(fn() => item($owner, CdefFunctions::CDEF, (string) $target))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('cannot include itself');
        }, message: "A reference from $owner to $target closed a cycle.");
    }
    expect(array_map('strval', array_keys($this->store->references($a))))->toBe([(string) $b, (string) $c]);
    // An existing self-reference from legacy data does not loop the preview.
    $this->database->insert('cdef_items', ['cdef_id' => $c, 'sequence' => 1, 'type' => 5, 'value' => (string) $c]);
    expect($this->store->find($c)->preview)->toBe('[recursive CDEF]');
});

test('items move and delete against the displayed revision', function (): void {
    $id = $this->store->save(7, null, 'Order', null);
    foreach (['1', '2', '3'] as $value) {
        item($id, CdefFunctions::CUSTOM_STRING, $value);
    }
    $cdef = $this->store->find($id);
    [$first, $second, $third] = array_map(static fn($item): int => $item->id, $cdef->items);
    $this->store->moveItem(7, $id, $third, -1, $cdef->revision);
    expect($this->store->find($id)->preview)->toBe('1,3,2');
    foreach ([[$third, -1, $cdef->revision], [$first, -1, $this->store->find($id)->revision], [$second, 1, $this->store->find($id)->revision]] as [$item, $offset, $revision]) {
        expect(fn() => $this->store->moveItem(7, $id, $item, $offset, $revision))->toThrow(\InvalidArgumentException::class, message: 'A stale or impossible move was accepted.');
    }
    $revision = $this->store->find($id)->revision;
    $this->store->saveItem(7, $id, $second, CdefFunctions::OPERATOR, '1', $revision);
    expect($this->store->find($id)->preview)->toBe('1,3,+');
    $this->store->deleteItem(7, $id, $first, $this->store->find($id)->revision);
    expect($this->store->find($id)->preview)->toBe('3,+');
    expect(fn() => $this->store->deleteItem(7, $id, $first, $this->store->find($id)->revision))->toThrow(\InvalidArgumentException::class, message: 'A missing item was deleted.');
});

test('duplicate copies every item or nothing', function (): void {
    $source = $this->store->save(7, null, 'Source', null);
    item($source, CdefFunctions::CUSTOM_STRING, '1');
    item($source, CdefFunctions::OPERATOR, '2');
    $other = $this->store->save(7, null, str_repeat('n', 251), null);
    $revisions = [$source => $this->store->find($source)->revision, $other => $this->store->find($other)->revision];
    expect(fn() => $this->store->duplicate(7, [$source, $other], $revisions, '<cdef_title> copy'))->toThrow(\InvalidArgumentException::class, message: 'An over-long duplicate name was accepted.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM cdef'))->toBe(2);

    $this->store->duplicate(7, [$source], [$source => $revisions[$source]], '<cdef_title> (1)');
    $copy = (int) $this->database->fetchOne("SELECT id FROM cdef WHERE name = 'Source (1)'");
    expect($this->store->find($copy)->preview)->toBe('1,-');
    expect(fn() => $this->store->duplicate(7, [$source], [$source => 'stale'], '<cdef_title> (2)'))->toThrow(\InvalidArgumentException::class, message: 'A stale duplicate was accepted.');
});

test('delete goes through the reference contract and rechecks inside its transaction', function (): void {
    $free = $this->store->save(7, null, 'Free', null);
    $mutual = $this->store->save(7, null, 'Mutual', null);
    item($free, CdefFunctions::CDEF, (string) $mutual);
    $graph = $this->store->save(7, null, 'Graph', null);
    $nested = $this->store->save(7, null, 'Nested', null);
    $owner = $this->store->save(7, null, 'Owner', null);
    item($owner, CdefFunctions::CDEF, (string) $nested);
    $aggregate = $this->store->save(7, null, 'Aggregate', null);
    $this->database->executeStatement("INSERT INTO graph_templates_item VALUES (1, $graph, 3, 0)");
    $this->database->executeStatement("INSERT INTO aggregate_graphs_graph_item VALUES (1, $aggregate)");

    $listed = $this->store->findMany([$free, $mutual, $graph, $nested, $aggregate]);
    expect(array_map(static fn(array $entry): bool => $entry['summary']->isDeletable(), array_values($listed)))->toBe([true, true, false, false, false]);
    foreach ([$graph, $nested, $aggregate] as $used) {
        try {
            $this->store->delete(7, [$used], [$used => $listed[$used]['revision']]);
            $this->fail('An in-use CDEF was deleted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('cannot be deleted');
        }
    }

    $this->revoked = true;
    expect(fn() => $this->store->delete(7, [$free, $mutual], [$free => $listed[$free]['revision'], $mutual => $listed[$mutual]['revision']]))->toThrow(CdefAccessDenied::class, message: 'A revoked actor deleted CDEFs.');
    $this->revoked = false;
    expect(fn() => $this->store->delete(7, [$free, $mutual], [$free => 'stale', $mutual => $listed[$mutual]['revision']]))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('changed since');
    }, message: 'A stale deletion was accepted.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM cdef'))->toBe(6);

    $this->checkedInTransaction = [];
    $this->store->delete(7, [$free, $mutual], [$free => $listed[$free]['revision'], $mutual => $listed[$mutual]['revision']]);
    expect($this->checkedInTransaction)->toBe([true])
        ->and($this->store->find($free))->toBeNull()
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM cdef_items WHERE cdef_id = $free"))->toBe(0)
        ->and(end($this->audit)->outcome)->toBe(AuditEvent::SUCCEEDED);
    foreach ([[], [$graph, $graph], [2, 1], range(1, 101)] as $invalid) {
        expect(fn() => $this->store->delete(7, $invalid, array_fill_keys($invalid, 'x')))->toThrow(\InvalidArgumentException::class, message: 'An invalid selection was accepted.');
    }
});

test('list filters sorts and counts distinct uses', function (): void {
    $names = ['Alpha_1', 'Alpha%2', 'Beta'];
    $ids = array_map(fn(string $name): int => $this->store->save(7, null, $name, null), $names);
    $this->database->executeStatement('INSERT INTO cdef (name, `system`) VALUES (\'System\', 1)');
    $this->database->executeStatement("INSERT INTO graph_templates_item VALUES (1, {$ids[2]}, 3, 0), (2, {$ids[2]}, 3, 0), (3, {$ids[2]}, 3, 9), (4, {$ids[0]}, 4, 0)");
    $page = $this->store->list(CdefFilters::fromQuery(['sort_column' => 'graphs', 'sort_direction' => 'DESC'], 25));
    expect($page->total)->toBe(3)
        ->and(array_map(static fn($cdef): string => $cdef->name, $page->cdefs))->toBe(['Beta', 'Alpha_1', 'Alpha%2'])
        ->and([$page->cdefs[0]->graphs, $page->cdefs[0]->templates])->toBe([1, 1])
        ->and(array_map(static fn($cdef): string => $cdef->name, $this->store->list(CdefFilters::fromQuery(['filter' => '%'], 25))->cdefs))->toBe(['Alpha%2'])
        ->and(array_map(static fn($cdef): string => $cdef->name, $this->store->list(CdefFilters::fromQuery(['has_graphs' => 'true'], 25))->cdefs))->toBe(['Beta']);
    $paged = $this->store->list(CdefFilters::fromQuery(['rows' => '1', 'page' => '2'], 25));
    expect(array_map(static fn($cdef): string => $cdef->name, $paged->cdefs))->toBe(['Alpha_1'])
        ->and($paged->hasPrevious() && $paged->hasNext())->toBeTrue()
        ->and($this->store->find((int) $this->database->fetchOne("SELECT id FROM cdef WHERE name = 'System'")))->toBeNull();
});

test('preview expands each definition once and stays bounded', function (): void {
    $leaf = $this->store->save(7, null, 'Level 0', null);
    $this->database->insert('cdef_items', ['cdef_id' => $leaf, 'sequence' => 1, 'type' => 6, 'value' => '1']);
    $previous = $leaf;
    for ($level = 1; $level <= 30; $level++) {
        $current = $this->store->save(7, null, 'Level ' . $level, null);
        // Each level includes the one below twice: 2^30 leaves if expanded per path.
        $this->database->insert('cdef_items', ['cdef_id' => $current, 'sequence' => 1, 'type' => 5, 'value' => (string) $previous]);
        $this->database->insert('cdef_items', ['cdef_id' => $current, 'sequence' => 2, 'type' => 5, 'value' => (string) $previous]);
        $previous = $current;
    }
    // Measure this preview, not the high-water mark of preceding suite tests.
    memory_reset_peak_usage();
    $started = hrtime(true);
    $memory = memory_get_usage();
    $first = $this->store->find($previous)->preview;
    expect(hrtime(true) - $started)->toBeLessThan(2_000_000_000)
        ->and(memory_get_peak_usage() - $memory + strlen($first))->toBeLessThan(8 * 1024 * 1024)
        ->and($first)->toEndWith(' [preview truncated]')
        ->and(strlen($first))->toBe(16384 + strlen(' [preview truncated]'))
        ->and($first)->toStartWith('1,1,1,1')
        ->and($this->store->find($previous)->preview)->toBe($first)
        ->and($this->store->find($leaf + 5)->preview)->toBe(str_repeat('1,', 31) . '1');
});

test('cycle check reads committed references with a shared lock on mysql', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\MariaDBPlatform());
    $issued = [];
    $database->method('fetchAllAssociative')->willReturnCallback(function (string $sql) use (&$issued): array {
        $issued[] = $sql;
        return [['cdef_id' => 2, 'value' => '1']];
    });
    $store = new DbalCdefStore($database, $this->createMock(CdefAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class), $this->createMock(CdefReferenceReadiness::class));
    $reaches = new \ReflectionMethod($store, 'reaches');
    expect($reaches->invoke($store, 2, 1))->toBeTrue()
        ->and($issued)->toBe(['SELECT cdef_id, value FROM cdef_items WHERE type = 5 LOCK IN SHARE MODE']);
});

test('stored filters out of range are ignored instead of breaking the list', function (): void {
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INT, name TEXT, value TEXT, PRIMARY KEY (user_id, name))');
    $access = $this->createMock(CdefAccess::class);
    $access->method('authorize')->willReturn(new \Kadupul\IdentityAccess\Contract\Actor(7, 'operator'));
    $preferences = new DbalCdefPreferences($access, new DbalJsonFilterPreferences($this->database, $this->createMock(LegacyConfiguration::class)));
    foreach ([
        ['rows' => '0'], ['rows' => '9000'], ['page' => '0'], ['sort_column' => 'c.id'], ['has_graphs' => 'yes'], ['filter' => str_repeat('x', 201)],
    ] as $stored) {
        $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (7, ?, ?)', ['cdef_filters', json_encode($stored)]);
        expect($preferences->load())->toBeNull(json_encode($stored));
    }
    $valid = ['filter' => 'bits', 'rows' => '50', 'sort_column' => 'graphs', 'sort_direction' => 'DESC'];
    $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (7, ?, ?)', ['cdef_filters', json_encode($valid)]);
    expect($preferences->load())->toBe($valid);
});

function item(int $cdefId, int $type, string $value): void
{
    test()->store->saveItem(7, $cdefId, null, $type, $value, test()->store->find($cdefId)->revision);
}
