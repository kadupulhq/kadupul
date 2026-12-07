<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Port\DataQueryTemplateStore;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraph;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Kadupul\Graphing\Domain\DataQuery\DataQueryMapping;
use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Kadupul\Graphing\Domain\DataQuery\Suggestion;
use Kadupul\Graphing\Domain\DataQuery\SuggestionKind;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * snmp_query and its graph template associations. lib/data_query.php reads
 * snmp_query_graph_rrd when it creates data sources from a data query, and
 * the two suggested value tables when it names the graphs and data sources.
 * Graphs record the association in graph_local.snmp_query_graph_id, so an
 * association or data query that a graph uses is not deleted or retargeted.
 */
#[AsAlias(DataQueryTemplateStore::class)]
final readonly class DbalDataQueryTemplateStore implements DataQueryTemplateStore
{
    private const array WRITE_TABLES = ['snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv',
        'host_template_snmp_query', 'host_snmp_query', 'host_snmp_cache', 'graph_local', 'graph_templates', 'graph_templates_item', 'data_template', 'data_template_rrd',
        'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private const string INVALID = 'Invalid Data Query selection.';
    private const string UNMAPPED = "You must select an XML output column for Data Source '%name%' and toggle the checkbox to its right";
    private const string NO_DATA_TEMPLATES = 'Your Graph Template has no Data Templates in use.  Please correct your Graph Template';
    private const string VALUE_MISSING = 'Suggested value not found.';
    /** The Data Input Methods of data query data templates: Get SNMP Data (Indexed), Get Script Data (Indexed) and Get Script Server Data (Indexed). */
    private const array QUERY_INPUTS = [2, 11, 12];

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        DataQueryTemplateAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        $this->writes = new AuditedPrimaryWrite(
            $database,
            $audit,
            $configuration,
            $access->assertCurrent(...),
            self::WRITE_TABLES,
            'Data Query',
            'Data Queries',
            'data_query',
            'data_query'
        );
    }

    public function findQueries(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $graphs = $this->graphCounts($ids, '');
        $queries = [];
        foreach ($this->database->fetchAllAssociative('SELECT ' . implode(', ', DataQueryRecord::COLUMNS) . ' FROM snmp_query WHERE id IN (?) ORDER BY id', [$ids], [ArrayParameterType::INTEGER]) as $row) {
            $id = self::int($row['id']);
            $queries[$id] = new DataQueryRecord($id, self::text($row['name']), $graphs[$id] ?? 0, DataQueryRecord::revisionOf($row));
        }
        return $queries;
    }

    public function deleteQueries(int $actorId, array $ids, array $revisions): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, DataQueryRecord::MAX_ID, self::INVALID, self::STALE);
        $this->writes->run($actorId, 'delete', 'data_query', function () use ($ids, $revisions): void {
            $this->lockQueries($ids, $revisions);
            // A locking read takes next-key locks on graph_local.snmp_query_id, so a graph
            // created from these queries waits for this transaction instead of racing it.
            $associations = 'SELECT id FROM snmp_query_graph WHERE snmp_query_id IN (?)';
            // A graph can also reference one of the associations deleted below through
            // graph_local.snmp_query_graph_id; that would leave it pointing at nothing.
            if (array_sum($this->graphCounts($ids, $this->shareLock())) > 0
                || $this->database->fetchOne(
                    "SELECT id FROM graph_local WHERE snmp_query_graph_id IN ($associations) LIMIT 1" . $this->shareLock(),
                    [$ids],
                    [ArrayParameterType::INTEGER]
                ) !== false) {
                throw new \InvalidArgumentException(self::IN_USE);
            }
            foreach (['snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'] as $table) {
                $this->database->executeStatement("DELETE FROM $table WHERE snmp_query_graph_id IN ($associations)", [$ids], [ArrayParameterType::INTEGER]);
            }
            foreach (['snmp_query_graph', 'host_template_snmp_query', 'host_snmp_query', 'host_snmp_cache'] as $table) {
                $this->database->executeStatement("DELETE FROM $table WHERE snmp_query_id IN (?)", [$ids], [ArrayParameterType::INTEGER]);
            }
            if ($this->database->executeStatement('DELETE FROM snmp_query WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]) !== count($ids)) {
                throw new \RuntimeException('Data Query deletion was not confirmed.');
            }
            $this->touchReplication();
        });
    }

    public function duplicateQueries(int $actorId, array $ids, array $revisions, string $nameFormat): array
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, DataQueryRecord::MAX_ID, self::INVALID, self::STALE);
        DataQueryRecord::copyName($nameFormat, 'x');
        return $this->writes->run($actorId, 'duplicate', 'data_query', function () use ($ids, $revisions, $nameFormat): array {
            $created = [];
            foreach ($this->lockQueries($ids, $revisions) as $row) {
                $copy = $this->insert('snmp_query', ['hash' => self::hash(), 'name' => DataQueryRecord::copyName($nameFormat, self::text($row['name']))]
                    + array_intersect_key($row, array_flip(['xml_path', 'description', 'graph_template_id', 'data_input_id'])));
                foreach ($this->database->fetchAllAssociative('SELECT id, name, graph_template_id FROM snmp_query_graph WHERE snmp_query_id = ? ORDER BY id', [$row['id']]) as $graph) {
                    $graphCopy = $this->insert('snmp_query_graph', ['hash' => self::hash(), 'snmp_query_id' => $copy, 'name' => $graph['name'], 'graph_template_id' => $graph['graph_template_id']]);
                    $this->database->executeStatement('INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name)
                        SELECT ?, data_template_id, data_template_rrd_id, snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ?', [$graphCopy, $graph['id']]);
                    $this->copySuggestions(SuggestionKind::Graph, self::int($graph['id']), $graphCopy);
                    $this->copySuggestions(SuggestionKind::DataSource, self::int($graph['id']), $graphCopy);
                }
                $created[] = $copy;
            }
            $this->touchReplication();
            return $created;
        });
    }

    public function findQuery(int $id): ?array
    {
        $row = $this->database->fetchAssociative('SELECT sq.id, sq.name, sq.description, sq.xml_path, di.name AS data_input_name
            FROM snmp_query sq LEFT JOIN data_input di ON di.id = sq.data_input_id WHERE sq.id = ?', [$id]);
        return $row === false ? null : ['id' => self::int($row['id']), 'name' => self::text($row['name']), 'description' => self::text($row['description']),
            'xml_path' => self::text($row['xml_path']), 'data_input_name' => $row['data_input_name'] === null ? null : self::text($row['data_input_name'])];
    }

    public function graphs(int $queryId): array
    {
        $rows = $this->database->fetchAllAssociative('SELECT sqg.id, sqg.name, gt.name AS graph_template_name, COUNT(gl.id) AS graphs
            FROM snmp_query_graph sqg
            LEFT JOIN graph_templates gt ON gt.id = sqg.graph_template_id
            LEFT JOIN graph_local gl ON gl.snmp_query_graph_id = sqg.id AND gl.graph_template_id = sqg.graph_template_id
            WHERE sqg.snmp_query_id = ?
            GROUP BY sqg.id, sqg.name, gt.name
            ORDER BY sqg.name, sqg.id', [$queryId]);
        return array_map(static fn(array $row): array => ['id' => self::int($row['id']), 'name' => self::text($row['name']),
            'graph_template_name' => $row['graph_template_name'] === null ? null : self::text($row['graph_template_name']), 'graphs' => self::int($row['graphs'])], $rows);
    }

    public function graphTemplateChoices(): array
    {
        $choices = [];
        foreach ($this->database->fetchAllAssociative('SELECT DISTINCT gt.id, gt.name FROM graph_templates gt
            INNER JOIN graph_templates_item gti ON gti.graph_template_id = gt.id AND gti.local_graph_id = 0
            INNER JOIN data_template_rrd dtr ON dtr.id = gti.task_item_id AND dtr.local_data_id = 0
            INNER JOIN data_template_data dtd ON dtd.data_template_id = dtr.data_template_id AND dtd.local_data_id = 0
            WHERE dtd.data_input_id IN (?)
            ORDER BY gt.name, gt.id', [self::QUERY_INPUTS], [ArrayParameterType::INTEGER]) as $row) {
            $choices[self::int($row['id'])] = self::text($row['name']);
        }
        return $choices;
    }

    public function findGraph(int $queryId, int $graphId): ?DataQueryGraph
    {
        return $this->graph($queryId, $graphId, '');
    }

    public function graphsUsing(int $graphId): int
    {
        return self::int($this->database->fetchOne('SELECT COUNT(gl.id) FROM graph_local gl INNER JOIN snmp_query_graph sqg
            ON sqg.id = gl.snmp_query_graph_id AND sqg.graph_template_id = gl.graph_template_id WHERE sqg.id = ?', [$graphId]));
    }

    public function dataTemplates(int $graphTemplateId): array
    {
        $templates = [];
        foreach ($this->database->fetchAllAssociative('SELECT dt.id AS template_id, dt.name AS template_name, dtr.id, dtr.data_source_name
            FROM data_template dt INNER JOIN data_template_rrd dtr ON dtr.data_template_id = dt.id AND dtr.local_data_id = 0
            WHERE dt.id IN (SELECT r.data_template_id FROM data_template_rrd r INNER JOIN graph_templates_item gti ON gti.task_item_id = r.id
                WHERE r.local_data_id = 0 AND gti.local_graph_id = 0 AND gti.graph_template_id = ?)
            ORDER BY dt.name, dt.id, dtr.data_source_name, dtr.id', [$graphTemplateId]) as $row) {
            $id = self::int($row['template_id']);
            $templates[$id] ??= ['id' => $id, 'name' => self::text($row['template_name']), 'sources' => []];
            $templates[$id]['sources'][] = ['id' => self::int($row['id']), 'name' => self::text($row['data_source_name'])];
        }
        return array_values($templates);
    }

    public function suggestions(int $graphId): array
    {
        $graph = array_map(self::suggestion(...), $this->database->fetchAllAssociative(
            'SELECT id, field_name, text, sequence FROM snmp_query_graph_sv WHERE snmp_query_graph_id = ? ORDER BY field_name, sequence, id',
            [$graphId]
        ));
        $data = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, data_template_id, field_name, text, sequence FROM snmp_query_graph_rrd_sv
            WHERE snmp_query_graph_id = ? ORDER BY data_template_id, field_name, sequence, id', [$graphId]) as $row) {
            $data[self::int($row['data_template_id'])][] = self::suggestion($row);
        }
        return ['graph' => $graph, 'data' => $data];
    }

    public function saveGraph(int $actorId, int $queryId, ?int $graphId, DataQueryGraphChange $change, ?string $revision): int
    {
        return $this->writes->run($actorId, $graphId === null ? 'graph_create' : 'graph_edit', $queryId . ':' . ($graphId ?? 'new'), function () use ($queryId, $graphId, $change, $revision): int {
            $this->lockQuery($queryId);
            if ($this->database->fetchOne('SELECT id FROM graph_templates WHERE id = ?' . $this->shareLock(), [$change->graphTemplateId]) === false
                || !array_key_exists($change->graphTemplateId, $this->graphTemplateChoices())) {
                throw new \InvalidArgumentException('Choose a Graph Template.');
            }
            if ($graphId === null) {
                if ($change->mappings !== []) {
                    throw new \InvalidArgumentException(self::GRAPH_MISSING);
                }
                return $this->insert('snmp_query_graph', ['hash' => self::hash(), 'snmp_query_id' => $queryId, 'name' => $change->name, 'graph_template_id' => $change->graphTemplateId]);
            }
            $stored = $this->lockGraph($queryId, $graphId, $revision);
            $retarget = $stored->graphTemplateId !== $change->graphTemplateId;
            if ($retarget) {
                // Graphs keep the association's ID, so a used association keeps its graph template.
                if ($this->referenced($graphId)) {
                    throw new \InvalidArgumentException(self::GRAPH_IN_USE);
                }
                if ($change->mappings !== []) {
                    throw new \InvalidArgumentException(self::STALE);
                }
                foreach (['snmp_query_graph_rrd_sv', 'snmp_query_graph_sv', 'snmp_query_graph_rrd'] as $table) {
                    $this->database->executeStatement("DELETE FROM $table WHERE snmp_query_graph_id = ?", [$graphId]);
                }
            } else {
                $this->assertMappings($change);
                $this->database->executeStatement('DELETE FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = ?', [$graphId]);
                foreach ($change->mappings as $mapping) {
                    $this->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => $graphId, 'data_template_id' => $mapping->dataTemplateId,
                        'data_template_rrd_id' => $mapping->dataSourceId, 'snmp_field_name' => $mapping->field]);
                }
            }
            $this->database->update('snmp_query_graph', ['name' => $change->name, 'graph_template_id' => $change->graphTemplateId], ['id' => $graphId]);
            return $graphId;
        });
    }

    public function deleteGraph(int $actorId, int $queryId, int $graphId, string $revision): void
    {
        $this->writes->run($actorId, 'graph_delete', $queryId . ':' . $graphId, function () use ($queryId, $graphId, $revision): void {
            $this->lockQuery($queryId);
            $this->lockGraph($queryId, $graphId, $revision);
            if ($this->referenced($graphId)) {
                throw new \InvalidArgumentException(self::GRAPH_IN_USE);
            }
            foreach (['snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'] as $table) {
                $this->database->executeStatement("DELETE FROM $table WHERE snmp_query_graph_id = ?", [$graphId]);
            }
            if ($this->database->executeStatement('DELETE FROM snmp_query_graph WHERE id = ?', [$graphId]) !== 1) {
                throw new \RuntimeException('Association deletion was not confirmed.');
            }
        });
    }

    public function addSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, ?int $dataTemplateId, string $field, string $text): void
    {
        Suggestion::validate($field, $text);
        $this->writes->run($actorId, 'suggestion_add', $queryId . ':' . $graphId, function () use ($queryId, $graphId, $kind, $dataTemplateId, $field, $text): void {
            $graph = $this->lockGraph($queryId, $graphId, null);
            $scope = ['snmp_query_graph_id' => $graphId];
            if ($kind === SuggestionKind::DataSource) {
                if ($dataTemplateId === null || !in_array($dataTemplateId, array_column($this->dataTemplates($graph->graphTemplateId), 'id'), true)) {
                    throw new \InvalidArgumentException(self::GRAPH_MISSING);
                }
                $scope['data_template_id'] = $dataTemplateId;
            } elseif ($dataTemplateId !== null) {
                throw new \InvalidArgumentException(self::GRAPH_MISSING);
            }
            $scope['field_name'] = $field;
            [$where, $values] = self::where($scope);
            $sequence = self::int($this->database->fetchOne('SELECT COALESCE(MAX(sequence), 0) + 1 FROM ' . $kind->table() . ' WHERE ' . $where, $values));
            $this->database->insert($kind->table(), ['hash' => self::hash(), 'sequence' => $sequence, 'text' => $text] + $scope);
        });
    }

    public function moveSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, int $valueId, bool $up): void
    {
        $this->writes->run($actorId, $up ? 'suggestion_up' : 'suggestion_down', $queryId . ':' . $graphId . ':' . $valueId, function () use ($queryId, $graphId, $kind, $valueId, $up): void {
            $this->lockGraph($queryId, $graphId, null);
            $value = $this->value($kind, $graphId, $valueId);
            $scope = ['snmp_query_graph_id' => $graphId, 'field_name' => $value['field_name']] + ($kind === SuggestionKind::DataSource ? ['data_template_id' => $value['data_template_id']] : []);
            [$where, $values] = self::where($scope);
            $ids = array_map(self::int(...), $this->database->fetchFirstColumn('SELECT id FROM ' . $kind->table() . ' WHERE ' . $where . ' ORDER BY sequence, id' . $this->updateLock(), $values));
            $position = (int) array_search($valueId, $ids, true);
            $neighbour = $position + ($up ? -1 : 1);
            if ($neighbour < 0 || $neighbour >= count($ids)) {
                return;
            }
            [$ids[$position], $ids[$neighbour]] = [$ids[$neighbour], $ids[$position]];
            // Renumbering the field's values also repairs the zero and repeated sequences that
            // data_queries.php repaired while it displayed them.
            foreach ($ids as $index => $id) {
                $this->database->update($kind->table(), ['sequence' => $index + 1], ['id' => $id]);
            }
        });
    }

    public function deleteSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, int $valueId): void
    {
        $this->writes->run($actorId, 'suggestion_delete', $queryId . ':' . $graphId . ':' . $valueId, function () use ($queryId, $graphId, $kind, $valueId): void {
            $this->lockGraph($queryId, $graphId, null);
            $this->value($kind, $graphId, $valueId);
            $this->database->delete($kind->table(), ['id' => $valueId]);
        });
    }

    /** @return array<string, mixed> */
    private function value(SuggestionKind $kind, int $graphId, int $valueId): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM ' . $kind->table() . ' WHERE id = ? AND snmp_query_graph_id = ?' . $this->updateLock(), [$valueId, $graphId]);
        if ($row === false) {
            throw new \InvalidArgumentException(self::VALUE_MISSING);
        }
        return $row;
    }

    /** Every data source of the graph template's data templates must be mapped, as api_data_query_errors() required. */
    private function assertMappings(DataQueryGraphChange $change): void
    {
        $templates = $this->dataTemplates($change->graphTemplateId);
        if ($templates === []) {
            throw new \InvalidArgumentException(self::NO_DATA_TEMPLATES);
        }
        $offered = [];
        foreach ($templates as $template) {
            foreach ($template['sources'] as $source) {
                $offered[$template['id'] . ':' . $source['id']] = $source['name'];
            }
        }
        $given = [];
        foreach ($change->mappings as $mapping) {
            $key = $mapping->dataTemplateId . ':' . $mapping->dataSourceId;
            if (!isset($offered[$key]) || isset($given[$key])) {
                throw new \InvalidArgumentException(self::STALE);
            }
            $given[$key] = true;
        }
        // Only the data sources the graph template draws must be mapped, as
        // api_data_query_errors() required; the others may stay unmapped.
        foreach ($this->database->fetchAllAssociative('SELECT DISTINCT r.data_template_id, r.id FROM data_template_rrd r
            INNER JOIN graph_templates_item gti ON gti.task_item_id = r.id
            WHERE r.local_data_id = 0 AND gti.local_graph_id = 0 AND gti.graph_template_id = ? ORDER BY r.data_template_id, r.id', [$change->graphTemplateId]) as $row) {
            $key = self::int($row['data_template_id']) . ':' . self::int($row['id']);
            if (!isset($given[$key])) {
                throw new DataQueryMappingRequired(self::UNMAPPED, $offered[$key] ?? '');
            }
        }
    }

    /**
     * Whether any graph references the association, read with a share lock so
     * a graph being created from it waits for this transaction instead of
     * racing it. Stricter than graphsUsing(), which counts for display only
     * the graphs that still share the association's graph template.
     */
    private function referenced(int $graphId): bool
    {
        return $this->database->fetchOne('SELECT id FROM graph_local WHERE snmp_query_graph_id = ? LIMIT 1' . $this->shareLock(), [$graphId]) !== false;
    }

    private function graph(int $queryId, int $graphId, string $lock): ?DataQueryGraph
    {
        $row = $this->database->fetchAssociative('SELECT id, snmp_query_id, name, graph_template_id FROM snmp_query_graph WHERE id = ? AND snmp_query_id = ?' . $lock, [$graphId, $queryId]);
        if ($row === false) {
            return null;
        }
        $mappings = array_map(
            static fn(array $mapping): DataQueryMapping => new DataQueryMapping(self::int($mapping['data_template_id']), self::int($mapping['data_template_rrd_id']), self::text($mapping['snmp_field_name'])),
            $this->database->fetchAllAssociative("SELECT data_template_id, data_template_rrd_id, snmp_field_name FROM snmp_query_graph_rrd
                WHERE snmp_query_graph_id = ? AND snmp_field_name <> '' ORDER BY data_template_id, data_template_rrd_id" . $lock, [$graphId])
        );
        return new DataQueryGraph(self::int($row['id']), self::int($row['snmp_query_id']), self::text($row['name']), self::int($row['graph_template_id']), $mappings);
    }

    private function lockGraph(int $queryId, int $graphId, ?string $revision): DataQueryGraph
    {
        $graph = $this->graph($queryId, $graphId, $this->updateLock());
        if ($graph === null) {
            throw new \InvalidArgumentException(self::GRAPH_MISSING);
        }
        if ($revision !== null && !hash_equals($graph->revision, $revision)) {
            throw new \InvalidArgumentException(self::STALE);
        }
        return $graph;
    }

    /** A shared lock keeps the data query from being deleted before the association change commits. */
    private function lockQuery(int $queryId): void
    {
        if ($this->database->fetchOne('SELECT id FROM snmp_query WHERE id = ?' . $this->shareLock(), [$queryId]) === false) {
            throw new \InvalidArgumentException('Data query not found.');
        }
    }

    /**
     * @param non-empty-list<int> $ids
     * @param array<int, string> $revisions
     * @return array<int, array<string, mixed>>
     */
    private function lockQueries(array $ids, array $revisions): array
    {
        $rows = [];
        foreach ($this->database->fetchAllAssociative('SELECT ' . implode(', ', DataQueryRecord::COLUMNS) . ' FROM snmp_query WHERE id IN (?) ORDER BY id' . $this->updateLock(), [$ids], [ArrayParameterType::INTEGER]) as $row) {
            $id = self::int($row['id']);
            if (!hash_equals(DataQueryRecord::revisionOf($row), $revisions[$id] ?? '')) {
                throw new \InvalidArgumentException(self::STALE);
            }
            $rows[$id] = $row;
        }
        if (count($rows) !== count($ids)) {
            throw new \InvalidArgumentException(self::MISSING);
        }
        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array<int, int> graphs using each data query
     */
    private function graphCounts(array $ids, string $lock): array
    {
        $counts = [];
        foreach ($this->database->fetchAllAssociative('SELECT snmp_query_id, id FROM graph_local WHERE snmp_query_id IN (?)' . $lock, [$ids], [ArrayParameterType::INTEGER]) as $row) {
            $query = self::int($row['snmp_query_id']);
            $counts[$query] = ($counts[$query] ?? 0) + 1;
        }
        return $counts;
    }

    private function copySuggestions(SuggestionKind $kind, int $from, int $to): void
    {
        $columns = $kind === SuggestionKind::DataSource ? ['data_template_id', 'sequence', 'field_name', 'text'] : ['sequence', 'field_name', 'text'];
        foreach ($this->database->fetchAllAssociative('SELECT ' . implode(', ', $columns) . ' FROM ' . $kind->table() . ' WHERE snmp_query_graph_id = ? ORDER BY id', [$from]) as $row) {
            $this->database->insert($kind->table(), ['hash' => self::hash(), 'snmp_query_graph_id' => $to] + $row);
        }
    }

    /** @param array<string, mixed> $columns */
    private function insert(string $table, array $columns): int
    {
        $this->database->insert($table, $columns);
        $id = (int) $this->database->lastInsertId();
        if ($id < 1) {
            throw new \RuntimeException('The new row was not confirmed.');
        }
        return $id;
    }

    /**
     * As update_replication_crc() did, so remote collectors notice the change.
     * Collectors only compare the value, so 40 random hex characters, the
     * length of the legacy ripemd160 digest, serve the same purpose.
     */
    private function touchReplication(): void
    {
        $this->database->executeStatement('REPLACE INTO settings (name, value) VALUES (?, ?)', ['poller_replicate_snmp_query_crc', bin2hex(random_bytes(20))]);
    }

    private function updateLock(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    private function shareLock(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
    }

    /**
     * @param array<string, mixed> $scope column => value, the columns fixed in this class
     * @return array{string, list<mixed>}
     */
    private static function where(array $scope): array
    {
        return [implode(' AND ', array_map(static fn(string $column): string => $column . ' = ?', array_keys($scope))), array_values($scope)];
    }

    /** @param array<string, mixed> $row */
    private static function suggestion(array $row): Suggestion
    {
        return new Suggestion(self::int($row['id']), self::text($row['field_name']), self::text($row['text']), self::int($row['sequence']));
    }

    /** generate_hash(): 32 hexadecimal characters. */
    private static function hash(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
