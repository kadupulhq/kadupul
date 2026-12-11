<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\DataQuery\DataQueryGraph;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Kadupul\Graphing\Domain\DataQuery\Suggestion;
use Kadupul\Graphing\Domain\DataQuery\SuggestionKind;

/**
 * What data_queries.php wrote besides a data query's own settings: deleting
 * and duplicating data queries, their graph template associations, the data
 * source mappings, and the suggested values. Every write rechecks the actor
 * inside its transaction and is audited.
 */
interface DataQueryTemplateStore
{
    /** A bulk selection travels in the confirmation URL, so it stays well under common URL limits. */
    public const int MAX_SELECTION = 100;
    public const string STALE = 'The data query changed since you opened this form. Reload before saving.';
    public const string MISSING = 'One or more selected Data Queries no longer exist.';
    public const string IN_USE = 'Data Queries that are in use cannot be Deleted. In use is defined as being referenced by a Graph.';
    public const string GRAPH_IN_USE = 'Mapped Graph Templates with Graphs are read only';
    public const string GRAPH_MISSING = 'Associated graph template not found.';

    /**
     * @param list<int> $ids
     * @return array<int, DataQueryRecord> keyed by ID in ID order, only for IDs that exist
     */
    public function findQueries(array $ids): array;

    /**
     * Deletes the data queries with their associations, mappings, suggested
     * values and device and device template links, as data_query_remove() did.
     * Refuses the whole selection when a graph uses any of them.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions
     */
    public function deleteQueries(int $actorId, array $ids, array $revisions): void;

    /**
     * Copies the data queries with their associations, mappings and suggested values, as data_query_duplicate() did.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions
     * @return list<int> the new IDs, in the order of $ids
     */
    public function duplicateQueries(int $actorId, array $ids, array $revisions, string $nameFormat): array;

    /** @return ?array{id: int, name: string, description: string, xml_path: string, data_input_name: ?string} */
    public function findQuery(int $id): ?array;

    /** @return list<array{id: int, name: string, graph_template_name: ?string, graphs: int}> ordered by name */
    public function graphs(int $queryId): array;

    /**
     * Graph templates whose data sources come from a data query input method,
     * the choices data_queries.php offered.
     *
     * @return array<int, string> ID => name, ordered by name
     */
    public function graphTemplateChoices(): array;

    public function findGraph(int $queryId, int $graphId): ?DataQueryGraph;

    /** The number of graphs created from the association; such an association is read only. */
    public function graphsUsing(int $graphId): int;

    /**
     * The template data templates of a graph template, each with its template data sources.
     *
     * @return list<array{id: int, name: string, sources: list<array{id: int, name: string}>}> ordered by name
     */
    public function dataTemplates(int $graphTemplateId): array;

    /** @return array{graph: list<Suggestion>, data: array<int, list<Suggestion>>} data keyed by data template ID, each ordered by field name and sequence */
    public function suggestions(int $graphId): array;

    /**
     * Creates the association when $graphId is null; otherwise replaces it
     * when it still matches $revision. Changing the graph template drops its
     * suggested values, as data_queries.php did.
     *
     * @throws \InvalidArgumentException when the association is missing, stale or in use, or the change does not fit the graph template
     */
    public function saveGraph(int $actorId, int $queryId, ?int $graphId, DataQueryGraphChange $change, ?string $revision): int;

    public function deleteGraph(int $actorId, int $queryId, int $graphId, string $revision): void;

    /** $dataTemplateId is null for a graph suggestion and names a data template of the graph template otherwise. */
    public function addSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, ?int $dataTemplateId, string $field, string $text): void;

    /** Swaps the value with its neighbour among the values of the same field; at either end nothing changes. */
    public function moveSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, int $valueId, bool $up): void;

    public function deleteSuggestion(int $actorId, int $queryId, int $graphId, SuggestionKind $kind, int $valueId): void;
}
