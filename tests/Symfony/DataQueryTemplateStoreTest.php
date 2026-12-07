<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\TestCase;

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

/** The data query writes data_queries.php made, on SQLite with the cacti.sql columns. */
final class DataQueryTemplateStoreTest extends TestCase
{
    private UnconfirmedInsertConnection $database;
    private DbalDataQueryTemplateStore $store;
    private bool $revoked = false;
    /** @var list<bool> */
    private array $checkedInTransaction = [];
    /** @var list<AuditEvent> */
    private array $audit = [];

    protected function setUp(): void
    {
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
    }

    public function testReadersReportUsageAssociationsAndChoices(): void
    {
        $queries = $this->store->findQueries([3, 1, 99]);
        self::assertSame([1, 3], array_keys($queries));
        self::assertSame([1, 0], [$queries[1]->graphs, $queries[3]->graphs]);
        self::assertSame([], $this->store->findQueries([]));
        self::assertSame(['id' => 2, 'name' => 'Disks <b>', 'description' => '', 'xml_path' => 'x.xml', 'data_input_name' => 'Get SNMP Data (Indexed)'], $this->store->findQuery(2));
        self::assertNull($this->store->findQuery(99));
        self::assertSame([['id' => 5, 'name' => 'In/Out Bits', 'graph_template_name' => 'Interface - Traffic', 'graphs' => 1]], $this->store->graphs(1));
        // Only graph templates fed by a data query input method are offered.
        self::assertSame([10 => 'Interface - Traffic'], $this->store->graphTemplateChoices());
        self::assertSame([['id' => 20, 'name' => 'Interface - Traffic', 'sources' => [['id' => 200, 'name' => 'traffic_in'], ['id' => 201, 'name' => 'traffic_out']]]], $this->store->dataTemplates(10));
        self::assertSame([], $this->store->dataTemplates(12));
        $graph = $this->store->findGraph(1, 5);
        self::assertNotNull($graph);
        self::assertSame(['In/Out Bits', 10, 'ifInOctets', null], [$graph->name, $graph->graphTemplateId, $graph->fieldOf(20, 200), $graph->fieldOf(20, 299)]);
        // An association is reached only through its own data query.
        self::assertNull($this->store->findGraph(2, 5));
        self::assertSame(1, $this->store->graphsUsing(5));
        self::assertSame(0, $this->store->graphsUsing(6));
        $suggestions = $this->store->suggestions(5);
        self::assertSame(['title', 'title', 'vertical_label'], array_map(static fn(Suggestion $value): string => $value->field, $suggestions['graph']));
        self::assertSame([20], array_keys($suggestions['data']));
    }

    public function testDeleteRemovesTheQueriesWithEveryChildAndKeepsOthers(): void
    {
        $revisions = $this->revisions([2, 3]);
        $this->store->deleteQueries(7, [2, 3], $revisions);
        self::assertSame(['1'], $this->column('SELECT id FROM snmp_query'));
        self::assertSame(['5'], $this->column('SELECT id FROM snmp_query_graph'));
        self::assertSame(['5', '5'], $this->column('SELECT snmp_query_graph_id FROM snmp_query_graph_rrd'));
        self::assertSame(['5'], $this->column('SELECT snmp_query_graph_id FROM snmp_query_graph_rrd_sv'));
        foreach (['host_template_snmp_query', 'host_snmp_query', 'host_snmp_cache'] as $table) {
            self::assertSame(['1'], $this->column("SELECT snmp_query_id FROM $table"), $table);
        }
        self::assertSame(1, strlen((string) $this->database->fetchOne("SELECT value FROM settings WHERE name = 'poller_replicate_snmp_query_crc'")) > 0 ? 1 : 0);
        self::assertSame('data_query.delete', $this->audit[0]->action);
        self::assertSame('succeeded', $this->audit[0]->outcome);
        self::assertSame([true], $this->checkedInTransaction);
    }

    public function testDeleteRefusesAQueryAGraphUsesAndStaleOrMissingSelections(): void
    {
        $before = $this->snapshot();
        foreach ([
            [[1, 3], $this->revisions([1, 3]), DataQueryTemplateStore::IN_USE],
            [[2], [2 => 'stale'], DataQueryTemplateStore::STALE],
            [[2, 99], [2 => $this->revisions([2])[2], 99 => 'x'], DataQueryTemplateStore::MISSING],
            [[3, 2], $this->revisions([2, 3]), 'Invalid Data Query selection.'],
            [[], [], 'Invalid Data Query selection.'],
        ] as [$ids, $revisions, $message]) {
            try {
                $this->store->deleteQueries(7, $ids, $revisions);
                self::fail('A refused delete was applied: ' . $message);
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        $this->revoked = true;
        try {
            $this->store->deleteQueries(7, [3], $this->revisions([3]));
            self::fail('A revoked administrator deleted a data query.');
        } catch (DataQueryTemplateAccessDenied) {
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame('denied', end($this->audit)->outcome);
    }

    public function testDuplicateCopiesAssociationsMappingsAndSuggestedValues(): void
    {
        $created = $this->store->duplicateQueries(7, [1, 2], $this->revisions([1, 2]), '<dataquery_name> (1)');
        self::assertCount(2, $created);
        self::assertSame(['Interfaces (1)', 'Disks  (1)'], $this->column('SELECT name FROM snmp_query WHERE id IN (' . implode(',', $created) . ') ORDER BY id'));
        $row = $this->database->fetchAssociative('SELECT * FROM snmp_query WHERE id = ?', [$created[0]]);
        self::assertSame(['<path_cacti>/resource/snmp_queries/interface.xml', 'Stored', '2'], [$row['xml_path'], $row['description'], (string) $row['data_input_id']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', (string) $row['hash']);
        $copy = (int) $this->database->fetchOne('SELECT id FROM snmp_query_graph WHERE snmp_query_id = ?', [$created[0]]);
        self::assertSame(['ifInOctets', 'ifOutOctets'], $this->column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $copy . ' ORDER BY data_template_rrd_id'));
        self::assertSame(['|host_description| - Traffic', 'second', 'bits'], $this->column('SELECT text FROM snmp_query_graph_sv WHERE snmp_query_graph_id = ' . $copy . ' ORDER BY id'));
        self::assertSame(['|host_description| - In'], $this->column('SELECT text FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = ' . $copy));
        // The originals and device links are unchanged.
        self::assertSame(['1', '2'], $this->column('SELECT snmp_query_id FROM host_snmp_query ORDER BY snmp_query_id'));
        self::assertSame('data_query.duplicate', $this->audit[0]->action);
        foreach (['', str_repeat('x', 101), "a\nb", '<b></b>'] as $format) {
            try {
                $this->store->duplicateQueries(7, [3], $this->revisions([3]), $format);
                self::fail('An invalid name format was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testCopyNamesStripTagsAsLegacyDid(): void
    {
        self::assertSame('Copy of Disks', DataQueryRecord::copyName('Copy of <dataquery_name>', 'Disks <b>'));
        self::assertSame('x', DataQueryRecord::copyName('<i>x</i>', 'ignored'));
    }

    public function testAssociationsAreCreatedRetargetedAndMapped(): void
    {
        $id = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange(' Traffic ', 10, []), null);
        self::assertSame(['3', 'Traffic', '10'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT snmp_query_id, name, graph_template_id FROM snmp_query_graph WHERE id = ?', [$id]))));
        $graph = $this->store->findGraph(3, $id);
        self::assertNotNull($graph);
        // Every data source the graph template draws must be mapped; a data source it does not draw may stay unmapped.
        $this->database->executeStatement("INSERT INTO data_template_rrd VALUES (202, 20, 0, 'traffic_unused')");
        try {
            $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic', 10, [new DataQueryMapping(20, 200, 'ifInOctets')]), $graph->revision);
            self::fail('A partly mapped association was saved.');
        } catch (DataQueryMappingRequired $error) {
            self::assertSame('traffic_out', $error->dataSource);
        }
        $mappings = [new DataQueryMapping(20, 200, 'ifHCInOctets'), new DataQueryMapping(20, 201, 'ifHCOutOctets')];
        self::assertSame($id, $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $mappings), $graph->revision));
        self::assertSame(['ifHCInOctets', 'ifHCOutOctets'], $this->column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $id . ' ORDER BY data_template_rrd_id'));
        $optional = [...$mappings, new DataQueryMapping(20, 202, 'ifSpeed')];
        self::assertSame($id, $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $optional), (string) $this->store->findGraph(3, $id)?->revision));
        self::assertSame(['ifHCInOctets', 'ifHCOutOctets', 'ifSpeed'], $this->column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ' . $id . ' ORDER BY data_template_rrd_id'));
        $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('Traffic 64', 10, $mappings), (string) $this->store->findGraph(3, $id)?->revision);
        // The old revision is stale now, and a data source of another template is refused.
        foreach ([[$graph->revision, $mappings], [$this->store->findGraph(3, $id)?->revision, [...$mappings, new DataQueryMapping(21, 210, 'load')]]] as [$revision, $given]) {
            try {
                $this->store->saveGraph(7, 3, $id, new DataQueryGraphChange('x', 10, $given), $revision);
                self::fail('A stale or foreign mapping was saved.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame(DataQueryTemplateStore::STALE, $error->getMessage());
            }
        }
        // A graph template that no data query feeds is not offered.
        try {
            $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Load', 11, []), null);
            self::fail('A graph template without data query data sources was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Choose a Graph Template.', $error->getMessage());
        }
    }

    public function testAUsedAssociationKeepsItsTemplateAndCannotBeDeleted(): void
    {
        $graph = $this->store->findGraph(1, 5);
        self::assertNotNull($graph);
        $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
        $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
        foreach ([fn() => $this->store->saveGraph(7, 1, 5, new DataQueryGraphChange('x', 13, []), $graph->revision), fn() => $this->store->deleteGraph(7, 1, 5, $graph->revision)] as $write) {
            try {
                $write();
                self::fail('A used association was changed.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame(DataQueryTemplateStore::GRAPH_IN_USE, $error->getMessage());
            }
        }
        self::assertSame('10', (string) $this->database->fetchOne('SELECT graph_template_id FROM snmp_query_graph WHERE id = 5'));
        // Any graph that references the association blocks its removal, even one whose own template differs.
        $graph = $this->store->findGraph(2, 6);
        self::assertNotNull($graph);
        $this->database->executeStatement('INSERT INTO graph_local VALUES (41, 13, 0, 6)');
        try {
            $this->store->deleteGraph(7, 2, 6, $graph->revision);
            self::fail('A referenced association was deleted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DataQueryTemplateStore::GRAPH_IN_USE, $error->getMessage());
        }
        // Deleting the data query would delete that association too, so it is refused as well.
        try {
            $this->store->deleteQueries(7, [2], $this->revisions([2]));
            self::fail('A data query whose association a graph references was deleted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DataQueryTemplateStore::IN_USE, $error->getMessage());
        }
        self::assertSame('1', (string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph WHERE id = 6'));
    }

    public function testRetargetingDropsMappingsAndSuggestedValuesAndDeleteRemovesChildren(): void
    {
        $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
        $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
        $graph = $this->store->findGraph(2, 6);
        self::assertNotNull($graph);
        $this->store->saveGraph(7, 2, 6, new DataQueryGraphChange('Disk', 13, []), $graph->revision);
        self::assertSame([], $this->column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = 6'));
        self::assertSame([], $this->column('SELECT id FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = 6'));
        $this->store->deleteGraph(7, 2, 6, (string) $this->store->findGraph(2, 6)?->revision);
        self::assertSame(['5'], $this->column('SELECT id FROM snmp_query_graph'));
        try {
            $this->store->deleteGraph(7, 2, 6, 'x');
            self::fail('A missing association was deleted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DataQueryTemplateStore::GRAPH_MISSING, $error->getMessage());
        }
    }

    public function testSuggestedValuesAreAddedMovedWithinTheirFieldAndDeleted(): void
    {
        $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, 'title', 'third');
        self::assertSame(['1', '2', '3'], $this->column("SELECT sequence FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"));
        $this->store->addSuggestion(7, 1, 5, SuggestionKind::DataSource, 20, 'name', 'out');
        self::assertSame(['1', '2'], $this->column('SELECT sequence FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = 5 ORDER BY sequence'));
        // Zero and repeated sequences are renumbered when a value moves.
        $this->database->executeStatement("UPDATE snmp_query_graph_sv SET sequence = 0 WHERE field_name = 'title'");
        $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 2, true);
        self::assertSame(['second', '|host_description| - Traffic', 'third'], $this->column("SELECT text FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"));
        // The first value of a field does not move up; the only value of another field does not move at all.
        $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 2, true);
        $this->store->moveSuggestion(7, 1, 5, SuggestionKind::Graph, 3, false);
        self::assertSame(['second', '|host_description| - Traffic', 'third'], $this->column("SELECT text FROM snmp_query_graph_sv WHERE field_name = 'title' ORDER BY sequence"));
        self::assertSame('1', (string) $this->database->fetchOne('SELECT sequence FROM snmp_query_graph_sv WHERE id = 3'));
        $this->store->deleteSuggestion(7, 1, 5, SuggestionKind::Graph, 2);
        self::assertSame([], $this->column('SELECT id FROM snmp_query_graph_sv WHERE id = 2'));
        foreach ([
            fn() => $this->store->deleteSuggestion(7, 2, 6, SuggestionKind::Graph, 1),
            fn() => $this->store->moveSuggestion(7, 1, 5, SuggestionKind::DataSource, 2, true),
            fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::DataSource, 21, 'name', 'x'),
            fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, 20, 'name', 'x'),
            fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, '', 'x'),
            fn() => $this->store->addSuggestion(7, 1, 5, SuggestionKind::Graph, null, 'title', str_repeat('x', 256)),
            fn() => $this->store->addSuggestion(7, 2, 5, SuggestionKind::Graph, null, 'title', 'x'),
        ] as $refused) {
            try {
                $refused();
                self::fail('A suggested value change outside its association was applied.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(['1', '3'], $this->column('SELECT id FROM snmp_query_graph_sv WHERE id IN (1, 3) ORDER BY id'));
    }

    public function testWritesThatTheDatabaseDoesNotConfirmAreRolledBack(): void
    {
        $before = $this->snapshot();
        // A row that survives its own DELETE, as a concurrent writer or trigger could leave it.
        $this->database->executeStatement('CREATE TRIGGER keep_query BEFORE DELETE ON snmp_query BEGIN SELECT RAISE(IGNORE); END');
        try {
            $this->store->deleteQueries(7, [3], $this->revisions([3]));
            self::fail('An unconfirmed data query deletion was accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('Data Query deletion was not confirmed.', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $graph = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Traffic', 10, []), null);
        $this->database->executeStatement('CREATE TRIGGER keep_graph BEFORE DELETE ON snmp_query_graph BEGIN SELECT RAISE(IGNORE); END');
        try {
            $this->store->deleteGraph(7, 3, $graph, (string) $this->store->findGraph(3, $graph)?->revision);
            self::fail('An unconfirmed association deletion was accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('Association deletion was not confirmed.', $error->getMessage());
        }
        self::assertNotNull($this->store->findGraph(3, $graph));
        $this->database->unconfirmed = true;
        $count = (string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph');
        try {
            $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Lost', 10, []), null);
            self::fail('An insert without a row ID was accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('The new row was not confirmed.', $error->getMessage());
        }
        $this->database->unconfirmed = false;
        self::assertSame($count, (string) $this->database->fetchOne('SELECT COUNT(*) FROM snmp_query_graph'));
    }

    public function testAssociationSavesRefuseMissingQueriesMappingsWithoutAGraphAndStaleRetargets(): void
    {
        try {
            $this->store->saveGraph(7, 99, null, new DataQueryGraphChange('x', 10, []), null);
            self::fail('An association was saved on a missing data query.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Data query not found.', $error->getMessage());
        }
        try {
            $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('x', 10, [new DataQueryMapping(20, 200, 'ifInOctets')]), null);
            self::fail('Mappings were saved for an association that does not exist.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DataQueryTemplateStore::GRAPH_MISSING, $error->getMessage());
        }
        // A retarget drops every mapping, so a submission that still carries some was built from another revision.
        $this->database->executeStatement("INSERT INTO graph_templates VALUES (13, 'Other')");
        $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (9, 13, 0, 200)');
        $graph = $this->store->findGraph(2, 6);
        self::assertNotNull($graph);
        try {
            $this->store->saveGraph(7, 2, 6, new DataQueryGraphChange('Disk', 13, [new DataQueryMapping(20, 200, 'dskUsed')]), $graph->revision);
            self::fail('A retarget kept its mappings.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DataQueryTemplateStore::STALE, $error->getMessage());
        }
        self::assertSame(['dskUsed'], $this->column('SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = 6'));
    }

    public function testAGraphTemplateWhoseDataTemplateVanishedCannotBeMapped(): void
    {
        // The choice list reads the rows the graph template draws; the editor reads the data template itself, which this one lacks.
        $this->database->executeStatement("INSERT INTO graph_templates VALUES (14, 'Orphan')");
        $this->database->executeStatement("INSERT INTO data_template_rrd VALUES (300, 22, 0, 'orphan')");
        $this->database->executeStatement('INSERT INTO data_template_data VALUES (3, 22, 0, 2)');
        $this->database->executeStatement('INSERT INTO graph_templates_item VALUES (10, 14, 0, 300)');
        $graph = $this->store->saveGraph(7, 3, null, new DataQueryGraphChange('Orphan', 14, []), null);
        try {
            $this->store->saveGraph(7, 3, $graph, new DataQueryGraphChange('Orphan', 14, []), (string) $this->store->findGraph(3, $graph)?->revision);
            self::fail('An association was mapped without data templates.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Your Graph Template has no Data Templates in use.  Please correct your Graph Template', $error->getMessage());
        }
    }

    public function testDomainValidationRefusesMalformedInput(): void
    {
        foreach ([fn() => new DataQueryGraphChange('', 10, []), fn() => new DataQueryGraphChange(str_repeat('é', 101), 10, []), fn() => new DataQueryGraphChange("a\tb", 10, []),
            fn() => new DataQueryGraphChange('x', 0, []), fn() => new DataQueryMapping(20, 200, ''), fn() => new DataQueryMapping(0, 200, 'x'),
            fn() => new DataQueryMapping(20, 200, str_repeat('x', 51)), fn() => Suggestion::validate('a', "b\0")] as $invalid) {
            try {
                $invalid();
                self::fail('Malformed input was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(100, mb_strlen((new DataQueryGraphChange(str_repeat('é', 100), 10, []))->name));
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function revisions(array $ids): array
    {
        return array_map(static fn(DataQueryRecord $query): string => $query->revision, $this->store->findQueries($ids));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map('strval', $this->database->fetchFirstColumn($sql));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $tables = [];
        foreach (['snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv', 'host_snmp_query', 'host_snmp_cache', 'host_template_snmp_query'] as $table) {
            $tables[$table] = $this->database->fetchAllAssociative("SELECT * FROM $table");
        }
        return $tables;
    }
}
