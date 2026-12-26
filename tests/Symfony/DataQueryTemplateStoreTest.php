<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataQueryTemplateStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Port\DataQueryTemplateStore;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Kadupul\Graphing\Domain\DataQuery\DataQueryMapping;
use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Kadupul\Graphing\Domain\DataQuery\Suggestion;
use Kadupul\Graphing\Domain\DataQuery\SuggestionKind;
use Kadupul\Graphing\Infrastructure\Persistence\DataQueryMappingRequired;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataQueryTemplateStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;

// The data query writes data_queries.php made, on SQLite with the cacti.sql columns.

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => UnconfirmedInsertConnection::class]);
    foreach ([
        "CREATE TABLE snmp_query (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', xml_path TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '',
                description TEXT DEFAULT NULL, graph_template_id INT NOT NULL DEFAULT 0, data_input_id INT NOT NULL DEFAULT 0)",
        "CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', snmp_query_id INT NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '', graph_template_id INT NOT NULL DEFAULT 0)",
        "CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INT NOT NULL DEFAULT 0, data_template_id INT NOT NULL DEFAULT 0, data_template_rrd_id INT NOT NULL DEFAULT 0,
                snmp_field_name TEXT NOT NULL DEFAULT '0', PRIMARY KEY (snmp_query_graph_id, data_template_id, data_template_rrd_id))",
        "CREATE TABLE snmp_query_graph_rrd_sv (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', snmp_query_graph_id INT NOT NULL DEFAULT 0,
                data_template_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0, field_name TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE snmp_query_graph_sv (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', snmp_query_graph_id INT NOT NULL DEFAULT 0,
                sequence INT NOT NULL DEFAULT 0, field_name TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE host_template_snmp_query (host_template_id INT, snmp_query_id INT)',
        'CREATE TABLE host_snmp_query (host_id INT, snmp_query_id INT)',
        'CREATE TABLE host_snmp_cache (host_id INT, snmp_query_id INT, field_name TEXT)',
        'CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INT, snmp_query_id INT, snmp_query_graph_id INT)',
        'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INT, local_graph_id INT, task_item_id INT)',
        'CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, data_template_id INT, local_data_id INT, data_source_name TEXT)',
        'CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INT, local_data_id INT, data_input_id INT)',
        'CREATE TABLE data_input (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        "INSERT INTO data_input VALUES (2, 'Get SNMP Data (Indexed)')",
        "INSERT INTO snmp_query VALUES (1, 'h1', '<path_cacti>/resource/snmp_queries/interface.xml', 'Interfaces', 'Stored', 0, 2), (2, 'h2', 'x.xml', 'Disks <b>', NULL, 0, 2), (3, 'h3', 'y.xml', 'Unused', '', 0, 2)",
        // Graph template 10 draws in/out from data template 20; 11 draws a data template whose input is not a data query; 12 has no data sources.
        "INSERT INTO graph_templates VALUES (10, 'Interface - Traffic'), (11, 'Unix - Load'), (12, 'Empty')",
        "INSERT INTO data_template VALUES (20, 'Interface - Traffic'), (21, 'Unix - Load')",
        "INSERT INTO data_template_rrd VALUES (200, 20, 0, 'traffic_in'), (201, 20, 0, 'traffic_out'), (210, 21, 0, 'load'), (299, 20, 5, 'instance')",
        'INSERT INTO data_template_data VALUES (1, 20, 0, 2), (2, 21, 0, 1)',
        'INSERT INTO graph_templates_item VALUES (1, 10, 0, 200), (2, 10, 0, 201), (3, 11, 0, 210), (4, 10, 9, 299)',
        "INSERT INTO snmp_query_graph VALUES (5, 'g5', 1, 'In/Out Bits', 10), (6, 'g6', 2, 'Disk Space', 10)",
        "INSERT INTO snmp_query_graph_rrd VALUES (5, 20, 200, 'ifInOctets'), (5, 20, 201, 'ifOutOctets'), (6, 20, 200, 'dskUsed')",
        "INSERT INTO snmp_query_graph_sv (id, hash, snmp_query_graph_id, sequence, field_name, text) VALUES (1, 's1', 5, 1, 'title', '|host_description| - Traffic'), (2, 's2', 5, 2, 'title', 'second'), (3, 's3', 5, 1, 'vertical_label', 'bits')",
        "INSERT INTO snmp_query_graph_rrd_sv (id, hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES (1, 'r1', 5, 20, 1, 'name', '|host_description| - In'), (2, 'r2', 6, 20, 1, 'name', 'disk')",
        'INSERT INTO host_template_snmp_query VALUES (1, 2), (1, 1)',
        'INSERT INTO host_snmp_query VALUES (7, 2), (7, 1)',
        "INSERT INTO host_snmp_cache VALUES (7, 2, 'dskPath'), (7, 1, 'ifIndex')",
        // A graph created from data query 1 through association 5.
        'INSERT INTO graph_local VALUES (40, 10, 1, 5)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(DataQueryTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new DataQueryTemplateAccessDenied(false);
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalDataQueryTemplateStore($this->database, $access, $audit, $configuration);
});

test('readers report usage associations and choices', function (): void {
    $queries = $this->store->findQueries([3, 1, 99]);
    expect(array_keys($queries))->toBe([1, 3])
        ->and([$queries[1]->graphs, $queries[3]->graphs])->toBe([1, 0])
        ->and($this->store->findQueries([]))->toBe([])
        ->and($this->store->findQuery(2))->toBe(['id' => 2, 'name' => 'Disks <b>', 'description' => '', 'xml_path' => 'x.xml', 'data_input_name' => 'Get SNMP Data (Indexed)'])
        ->and($this->store->findQuery(99))->toBeNull()
        ->and($this->store->graphs(1))->toBe([['id' => 5, 'name' => 'In/Out Bits', 'graph_template_name' => 'Interface - Traffic', 'graphs' => 1]]);
    // Only graph templates fed by a data query input method are offered.
    expect($this->store->graphTemplateChoices())->toBe([10 => 'Interface - Traffic'])
        ->and($this->store->dataTemplates(10))->toBe([['id' => 20, 'name' => 'Interface - Traffic', 'sources' => [['id' => 200, 'name' => 'traffic_in'], ['id' => 201, 'name' => 'traffic_out']]]])
        ->and($this->store->dataTemplates(12))->toBe([]);
    $graph = $this->store->findGraph(1, 5);
    expect($graph)->not->toBeNull()
        ->and([$graph->name, $graph->graphTemplateId, $graph->fieldOf(20, 200), $graph->fieldOf(20, 299)])->toBe(['In/Out Bits', 10, 'ifInOctets', null]);
    // An association is reached only through its own data query.
    expect($this->store->findGraph(2, 5))->toBeNull()
        ->and($this->store->graphsUsing(5))->toBe(1)
        ->and($this->store->graphsUsing(6))->toBe(0);
    $suggestions = $this->store->suggestions(5);
    expect(array_map(static fn(Suggestion $value): string => $value->field, $suggestions['graph']))->toBe(['title', 'title', 'vertical_label'])
        ->and(array_keys($suggestions['data']))->toBe([20]);
});

test('delete removes the queries with every child and keeps others', function (): void {
    $revisions = revisions([2, 3]);
    $this->store->deleteQueries(7, [2, 3], $revisions);
    expect(column('SELECT id FROM snmp_query'))->toBe(['1'])
        ->and(column('SELECT id FROM snmp_query_graph'))->toBe(['5'])
        ->and(column('SELECT snmp_query_graph_id FROM snmp_query_graph_rrd'))->toBe(['5', '5'])
        ->and(column('SELECT snmp_query_graph_id FROM snmp_query_graph_rrd_sv'))->toBe(['5']);
    foreach (['host_template_snmp_query', 'host_snmp_query', 'host_snmp_cache'] as $table) {
        expect(column("SELECT snmp_query_id FROM $table"))->toBe(['1'], $table);
    }
    expect(strlen((string) $this->database->fetchOne("SELECT value FROM settings WHERE name = 'poller_replicate_snmp_query_crc'")) > 0 ? 1 : 0)->toBe(1)
        ->and($this->audit[0]->action)->toBe('data_query.delete')
        ->and($this->audit[0]->outcome)->toBe('succeeded')
        ->and($this->checkedInTransaction)->toBe([true]);
});

test('delete refuses a query a graph uses and stale or missing selections', function (): void {
    $before = snapshot();
    foreach ([
        [[1, 3], revisions([1, 3]), DataQueryTemplateStore::IN_USE],
        [[2], [2 => 'stale'], DataQueryTemplateStore::STALE],
        [[2, 99], [2 => revisions([2])[2], 99 => 'x'], DataQueryTemplateStore::MISSING],
        [[3, 2], revisions([2, 3]), 'Invalid Data Query selection.'],
        [[], [], 'Invalid Data Query selection.'],
    ] as [$ids, $revisions, $message]) {
        expect(fn() => $this->store->deleteQueries(7, $ids, $revisions))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
            expect($error->getMessage())->toBe($message);
        }, message: 'A refused delete was applied: ' . $message);
    }
    $this->revoked = true;
    expect(fn() => $this->store->deleteQueries(7, [3], revisions([3])))->toThrow(DataQueryTemplateAccessDenied::class, message: 'A revoked administrator deleted a data query.');
    expect(snapshot())->toBe($before)
        ->and(end($this->audit)->outcome)->toBe('denied');
});

test('duplicate copies associations mappings and suggested values', function (): void {
    $created = $this->store->duplicateQueries(7, [1, 2], revisions([1, 2]), '<dataquery_name> (1)');
    expect($created)->toHaveCount(2)
        ->and(column('SELECT name FROM snmp_query WHERE id IN (' . implode(',', $created) . ') ORDER BY id'))->toBe(['Interfaces (1)', 'Disks  (1)']);
    $row = $this->database->fetchAssociative('SELECT * FROM snmp_query WHERE id = ?', [$created[0]]);
    expect([$row['xml_path'], $row['description'], (string) $row['data_input_id']])->toBe(['<path_cacti>/resource/snmp_queries/interface.xml', 'Stored', '2'])
        ->and((string) $row['hash'])->toMatch('/\A[0-9a-f]{32}\z/');
    $copy = (int) $this->database->fetchOne('SELECT id FROM snmp_query_graph WHERE snmp_query_id = ?', [$created[0]]);
    expect(column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $copy . ' ORDER BY data_template_rrd_id'))->toBe(['ifInOctets', 'ifOutOctets'])
        ->and(column('SELECT text FROM snmp_query_graph_sv WHERE snmp_query_graph_id = ' . $copy . ' ORDER BY id'))->toBe(['|host_description| - Traffic', 'second', 'bits'])
        ->and(column('SELECT text FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = ' . $copy))->toBe(['|host_description| - In']);
    // The originals and device links are unchanged.
    expect(column('SELECT snmp_query_id FROM host_snmp_query ORDER BY snmp_query_id'))->toBe(['1', '2'])
        ->and($this->audit[0]->action)->toBe('data_query.duplicate');
    foreach (['', str_repeat('x', 101), "a\nb", '<b></b>'] as $format) {
        expect(fn() => $this->store->duplicateQueries(7, [3], revisions([3]), $format))->toThrow(\InvalidArgumentException::class, message: 'An invalid name format was accepted.');
    }
});

test('copy names strip tags as legacy did', function (): void {
    expect(DataQueryRecord::copyName('Copy of <dataquery_name>', 'Disks <b>'))->toBe('Copy of Disks')
        ->and(DataQueryRecord::copyName('<i>x</i>', 'ignored'))->toBe('x');
});

test('associations are created retargeted and mapped', function (): void {
    $id = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange(' Traffic ', 10, []), null);
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT snmp_query_id, name, graph_template_id FROM snmp_query_graph WHERE id = ?', [$id]))))->toBe(['3', 'Traffic', '10']);
    $graph = $this->store->findGraph(3, $id);
    expect($graph)->not->toBeNull();
    // Every data source the graph template draws must be mapped; a data source it does not draw may stay unmapped.
    $this->database->executeStatement("INSERT INTO data_template_rrd VALUES (202, 20, 0, 'traffic_unused')");
    try {
        $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic', 10, [new DataQueryMapping(20, 200, 'ifInOctets')]), $graph->revision);
        $this->fail('A partly mapped association was saved.');
    } catch (DataQueryMappingRequired $error) {
        expect($error->dataSource)->toBe('traffic_out');
    }
    $mappings = [new DataQueryMapping(20, 200, 'ifHCInOctets'), new DataQueryMapping(20, 201, 'ifHCOutOctets')];
    expect($this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $mappings), $graph->revision))->toBe($id)
        ->and(column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $id . ' ORDER BY data_template_rrd_id'))->toBe(['ifHCInOctets', 'ifHCOutOctets']);
    $optional = [...$mappings, new DataQueryMapping(20, 202, 'ifSpeed')];
    expect($this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $optional), (string) $this->store->findGraph(3, $id)?->revision))->toBe($id)
        ->and(column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $id . ' ORDER BY data_template_rrd_id'))->toBe(['ifHCInOctets', 'ifHCOutOctets', 'ifSpeed']);
    $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $mappings), (string) $this->store->findGraph(3, $id)?->revision);
    // The old revision is stale now, and a data source of another template is refused.
    foreach ([[$graph->revision, $mappings], [$this->store->findGraph(3, $id)?->revision, [...$mappings, new DataQueryMapping(21, 210, 'load')]]] as [$revision, $given]) {
        try {
            $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('x', 10, $given), $revision);
            $this->fail('A stale or foreign mapping was saved.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe(DataQueryTemplateStore::STALE);
        }
    }
    // A graph template that no data query feeds is not offered.
    expect(fn() => $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Load', 11, []), null))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Choose a Graph Template.');
    }, message: 'A graph template without data query data sources was accepted.');
});

test('a used association keeps its template and cannot be deleted', function (): void {
    $graph = $this->store->findGraph(1, 5);
    expect($graph)->not->toBeNull();
    $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
    $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
    foreach ([fn() => $this->store->saveGraph(7, 1, 5, new DataQueryGraphChange('x', 13, []), $graph->revision), fn() => $this->store->deleteGraph(7, 1, 5, $graph->revision)] as $write) {
        try {
            $write();
            $this->fail('A used association was changed.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe(DataQueryTemplateStore::GRAPH_IN_USE);
        }
    }
    expect((string) $this->database->fetchOne('SELECT graph_template_id FROM snmp_query_graph WHERE id = 5'))->toBe('10');
    // Any graph that references the association blocks its removal, even one whose own template differs.
    $graph = $this->store->findGraph(2, 6);
    expect($graph)->not->toBeNull();
    $this->database->executeStatement('INSERT INTO graph_local VALUES (41, 13, 0, 6)');
    try {
        $this->store->deleteGraph(7, 2, 6, $graph->revision);
        $this->fail('A referenced association was deleted.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toBe(DataQueryTemplateStore::GRAPH_IN_USE);
    }
    // Deleting the data query would delete that association too, so it is refused as well.
    expect(fn() => $this->store->deleteQueries(7, [2], revisions([2])))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(DataQueryTemplateStore::IN_USE);
    }, message: 'A data query whose association a graph references was deleted.');
    expect((string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph WHERE id = 6'))->toBe('1');
});

test('retargeting drops mappings and suggested values and delete removes children', function (): void {
    $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
    $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
    $graph = $this->store->findGraph(2, 6);
    expect($graph)->not->toBeNull();
    $this->store->saveGraph(7, 2, 6, new DataQueryGraphChange('Disk', 13, []), $graph->revision);
    expect(column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = 6'))->toBe([])
        ->and(column('SELECT id FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = 6'))->toBe([]);
    $this->store->deleteGraph(7, 2, 6, (string) $this->store->findGraph(2, 6)?->revision);
    expect(column('SELECT id FROM snmp_query_graph'))->toBe(['5']);
    expect(fn() => $this->store->deleteGraph(7, 2, 6, 'x'))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(DataQueryTemplateStore::GRAPH_MISSING);
    }, message: 'A missing association was deleted.');
});

test('suggested values are added moved within their field and deleted', function (): void {
    $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, 'title', 'third');
    expect(column("SELECT sequence FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"))->toBe(['1', '2', '3']);
    $this->store->addSuggestion(7, 1, 5, SuggestionKind::DataSource, 20, 'name', 'out');
    expect(column('SELECT sequence FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = 5 ORDER BY sequence'))->toBe(['1', '2']);
    // Zero and repeated sequences are renumbered when a value moves.
    $this->database->executeStatement("UPDATE snmp_query_graph_sv SET sequence = 0 WHERE field_name = 'title'");
    $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 2, true);
    expect(column("SELECT text FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"))->toBe(['second', '|host_description| - Traffic', 'third']);
    // The first value of a field does not move up; the only value of another field does not move at all.
    $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 2, true);
    $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 3, false);
    expect(column("SELECT text FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"))->toBe(['second', '|host_description| - Traffic', 'third'])
        ->and((string) $this->database->fetchOne('SELECT sequence FROM snmp_query_graph_sv WHERE id = 3'))->toBe('1');
    $this->store->deleteSuggestion(7, 1, 5, SuggestionKind::Graph, 2);
    expect(column('SELECT id FROM snmp_query_graph_sv WHERE id = 2'))->toBe([]);
    foreach ([
        fn() => $this->store->deleteSuggestion(7, 2, 6, SuggestionKind::Graph, 1),
        fn() => $this->store->moveSuggestion(7, 1, 5, SuggestionKind::DataSource, 2, true),
        fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::DataSource, 21, 'name', 'x'),
        fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, 20, 'name', 'x'),
        fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, '', 'x'),
        fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, 'title', str_repeat('x', 256)),
        fn() => $this->store->addSuggestion(7, 2, 5, SuggestionKind::Graph, null, 'title', 'x'),
    ] as $refused) {
        expect(fn() => $refused())->toThrow(\InvalidArgumentException::class, message: 'A suggested value change outside its association was applied.');
    }
    expect(column('SELECT id FROM snmp_query_graph_sv WHERE id IN (1, 3) ORDER BY id'))->toBe(['1', '3']);
});

test('writes that the database does not confirm are rolled back', function (): void {
    $before = snapshot();
    // A row that survives its own DELETE, as a concurrent writer or trigger could leave it.
    $this->database->executeStatement('CREATE TRIGGER keep_query BEFORE DELETE ON snmp_query BEGIN SELECT RAISE(IGNORE); END');
    try {
        $this->store->deleteQueries(7, [3], revisions([3]));
        $this->fail('An unconfirmed data query deletion was accepted.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Data Query deletion was not confirmed.');
    }
    expect(snapshot())->toBe($before);
    $graph = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Traffic', 10, []), null);
    $this->database->executeStatement('CREATE TRIGGER keep_graph BEFORE DELETE ON snmp_query_graph BEGIN SELECT RAISE(IGNORE); END');
    try {
        $this->store->deleteGraph(7, 3, $graph, (string) $this->store->findGraph(3, $graph)?->revision);
        $this->fail('An unconfirmed association deletion was accepted.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Association deletion was not confirmed.');
    }
    expect($this->store->findGraph(3, $graph))->not->toBeNull();
    $this->database->unconfirmed = true;
    $count = (string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph');
    expect(fn() => $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Lost', 10, []), null))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The new row was not confirmed.');
    }, message: 'An insert without a row ID was accepted.');
    $this->database->unconfirmed = false;
    expect((string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph'))->toBe($count);
});

test('association saves refuse missing queries mappings without a graph and stale retargets', function (): void {
    try {
        $this->store->saveGraph(7, 99, null, new DataQueryGraphChange('x', 10, []), null);
        $this->fail('An association was saved on a missing data query.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toBe('Data query not found.');
    }
    try {
        $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('x', 10, [new DataQueryMapping(20, 200, 'ifInOctets')]), null);
        $this->fail('Mappings were saved for an association that does not exist.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toBe(DataQueryTemplateStore::GRAPH_MISSING);
    }
    // A retarget drops every mapping, so a submission that still carries some was built from another revision.
    $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
    $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
    $graph = $this->store->findGraph(2, 6);
    expect($graph)->not->toBeNull();
    expect(fn() => $this->store->saveGraph(7, 2, 6, new DataQueryGraphChange('Disk', 13, [new DataQueryMapping(20, 200, 'dskUsed')]), $graph->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(DataQueryTemplateStore::STALE);
    }, message: 'A retarget kept its mappings.');
    expect(column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = 6'))->toBe(['dskUsed']);
});

test('a graph template whose data template vanished cannot be mapped', function (): void {
    // The choice list reads the rows the graph template draws; the editor reads the data template itself, which this one lacks.
    $this->database->executeStatement("INSERT INTO graph_templates VALUES (14, 'Orphan')");
    $this->database->executeStatement("INSERT INTO data_template_rrd VALUES (300, 22, 0, 'orphan')");
    $this->database->executeStatement('INSERT INTO data_template_data VALUES (3, 22, 0, 2)');
    $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (10, 14, 0, 300)');
    $graph = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Orphan', 14, []), null);
    expect(fn() => $this->store->saveGraph(7, 3, $graph, new DataQueryGraphChange('Orphan', 14, []), (string) $this->store->findGraph(3, $graph)?->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Your Graph Template has no Data Templates in use.  Please correct your Graph Template');
    }, message: 'An association was mapped without data templates.');
});

test('domain validation refuses malformed input', function (): void {
    foreach ([fn() => new DataQueryGraphChange('', 10, []), fn() => new DataQueryGraphChange(str_repeat('é', 101), 10, []), fn() => new DataQueryGraphChange("a\tb", 10, []),
        fn() => new DataQueryGraphChange('x', 0, []), fn() => new DataQueryMapping(20, 200, ''), fn() => new DataQueryMapping(0, 200, 'x'),
        fn() => new DataQueryMapping(20, 200, str_repeat('x', 51)), fn() => Suggestion::validate('a', "b\0")] as $invalid) {
        expect(fn() => $invalid())->toThrow(\InvalidArgumentException::class, message: 'Malformed input was accepted.');
    }
    expect(mb_strlen((new DataQueryGraphChange(str_repeat('é', 100), 10, []))->name))->toBe(100);
});

/**
 * @param list<int> $ids
 * @return array<int, string>
 */
function revisions(array $ids): array
{
    return array_map(static fn(DataQueryRecord $query): string => $query->revision, test()->store->findQueries($ids));
}

/** @return list<string> */
function column(string $sql): array
{
    return array_map('strval', test()->database->fetchFirstColumn($sql));
}

/** @return array<string, list<array<string, mixed>>> */
function snapshot(): array
{
    $tables = [];
    foreach (['snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv', 'host_snmp_query', 'host_snmp_cache', 'host_template_snmp_query'] as $table) {
        $tables[$table] = test()->database->fetchAllAssociative("SELECT * FROM $table");
    }
    return $tables;
}

/** A connection whose driver can be told to report that an insert produced no row ID. */
final class UnconfirmedInsertConnection extends Connection
{
    public bool $unconfirmed = false;

    #[\Override]
    public function lastInsertId(): int|string
    {
        return $this->unconfirmed ? 0 : parent::lastInsertId();
    }
}
