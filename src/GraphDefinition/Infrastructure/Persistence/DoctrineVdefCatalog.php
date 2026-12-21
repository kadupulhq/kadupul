<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\GraphDefinition\Application\Port\VdefCatalog;
use Kadupul\GraphDefinition\Domain\VdefFunctions;
use Kadupul\GraphDefinition\Domain\VdefListCriteria;
use Kadupul\GraphDefinition\Domain\VdefRevision;
use Kadupul\GraphDefinition\Domain\VdefSummary;

/** Reads VDEFs from the legacy vdef and vdef_items tables. */
final readonly class DoctrineVdefCatalog implements VdefCatalog
{
    /** Binds the catalog to the database connection. */
    public function __construct(private Connection $database) {}

    /** One page of VDEF summaries with graph, template and referencing-VDEF counts. */
    public function list(VdefListCriteria $criteria): array
    {
        $where = '1=1';
        $parameters = [];
        if ($criteria->search !== '') {
            $where .= " AND v.name LIKE ? ESCAPE '!'";
            $search = '%' . strtr($criteria->search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parameters[] = $search;
        }
        if ($criteria->hasGraphs) {
            $where .= ' AND vdef_usage.graphs > 0';
        }
        $order = ['name' => 'v.name', 'graphs' => 'vdef_usage.graphs', 'templates' => 'vdef_usage.templates'][$criteria->sort];
        $direction = strtoupper($criteria->direction);
        $rows = $this->database->fetchAllAssociative("SELECT v.id, v.name, vdef_usage.graphs, vdef_usage.templates FROM vdef v
            LEFT JOIN (SELECT usage_rows.vdef_id,
                SUM(CASE WHEN usage_rows.local_graph_id > 0 THEN 1 ELSE 0 END) AS graphs,
                SUM(CASE WHEN usage_rows.local_graph_id = 0 THEN 1 ELSE 0 END) AS templates
                FROM (SELECT vdef_id, graph_template_id, local_graph_id FROM graph_templates_item
                    WHERE vdef_id > 0 GROUP BY vdef_id, graph_template_id, local_graph_id) usage_rows
                GROUP BY usage_rows.vdef_id) vdef_usage ON vdef_usage.vdef_id = v.id
            WHERE $where ORDER BY $order $direction, v.id $direction LIMIT {$criteria->pageSize} OFFSET {$criteria->offset()}", $parameters);
        $references = [];
        foreach ($this->database->fetchAllAssociative('SELECT vdef_id, value FROM vdef_items WHERE type = 5') as $reference) {
            $target = self::intValue($reference['value'] ?? null);
            $owner = self::intValue($reference['vdef_id'] ?? null);
            if ($target !== $owner) {
                $references[$target][$owner] = true;
            }
        }
        return array_map(static function (array $row) use ($references): VdefSummary {
            $rowId = self::intValue($row['id'] ?? null);
            return new VdefSummary(
                $rowId,
                self::stringValue($row['name'] ?? null),
                self::intValue($row['graphs'] ?? 0),
                self::intValue($row['templates'] ?? 0),
                count($references[$rowId] ?? []),
            );
        }, $rows);
    }

    /** The number of VDEFs that match the criteria, ignoring paging. */
    public function count(VdefListCriteria $criteria): int
    {
        $where = '1=1';
        $parameters = [];
        if ($criteria->search !== '') {
            $where .= " AND v.name LIKE ? ESCAPE '!'";
            $parameters[] = '%' . strtr($criteria->search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($criteria->hasGraphs) {
            $where .= ' AND EXISTS (SELECT 1 FROM graph_templates_item i WHERE i.vdef_id = v.id AND i.local_graph_id > 0)';
        }
        return self::intValue($this->database->fetchOne("SELECT COUNT(*) FROM vdef v WHERE $where", $parameters));
    }

    /** The VDEF with its revision and labelled items, or null when it does not exist. */
    public function find(int $id): ?array
    {
        $vdef = $this->database->fetchAssociative('SELECT id, name FROM vdef WHERE id = ?', [$id]);
        if ($vdef === false) {
            return null;
        }
        $items = $this->database->fetchAllAssociative('SELECT id, sequence, type, value FROM vdef_items WHERE vdef_id = ? ORDER BY sequence, id', [$id]);
        $revisionItems = array_map(static fn(array $item): array => [
            'id' => self::intValue($item['id'] ?? null), 'sequence' => self::intValue($item['sequence'] ?? null),
            'type' => self::intValue($item['type'] ?? null), 'value' => self::stringValue($item['value'] ?? null),
        ], $items);
        $name = self::stringValue($vdef['name'] ?? null);
        return [
            'id' => self::intValue($vdef['id'] ?? null),
            'name' => $name,
            'revision' => VdefRevision::fromState($name, $revisionItems),
            'items' => array_map(fn(array $item): array => [
                'id' => $item['id'], 'sequence' => $item['sequence'],
                'type' => $item['type'], 'value' => $item['value'],
                'label' => $item['type'] === 5
                    ? self::resolvePreview($this->database, (int) $item['value'])
                    : VdefFunctions::itemLabel($item['type'], $item['value']),
            ], $revisionItems),
        ];
    }

    /**
     * The name and revision of each selected VDEF, keyed by id; ids that do not exist are left out.
     *
     * @param array<array-key, mixed> $ids
     * @throws \InvalidArgumentException when the selection is empty, over 500, repeated or holds an invalid id
     */
    public function selected(array $ids): array
    {
        if ($ids === [] || count($ids) > 500) {
            throw new \InvalidArgumentException('Invalid VDEF selection.');
        }
        $validIds = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || $id > 99999999) {
                throw new \InvalidArgumentException('Invalid VDEF selection.');
            }
            $validIds[] = $id;
        }
        if (count(array_unique($validIds)) !== count($validIds)) {
            throw new \InvalidArgumentException('Invalid VDEF selection.');
        }
        $placeholders = implode(',', array_fill(0, count($validIds), '?'));
        $parents = $this->database->fetchAllAssociative("SELECT id, name FROM vdef WHERE id IN ($placeholders)", $validIds);
        $itemsByParent = [];
        foreach ($this->database->fetchAllAssociative("SELECT vdef_id, id, sequence, type, value FROM vdef_items WHERE vdef_id IN ($placeholders) ORDER BY vdef_id, sequence, id", $validIds) as $item) {
            $itemsByParent[self::intValue($item['vdef_id'] ?? null)][] = [
                'id' => self::intValue($item['id'] ?? null), 'sequence' => self::intValue($item['sequence'] ?? null),
                'type' => self::intValue($item['type'] ?? null), 'value' => self::stringValue($item['value'] ?? null),
            ];
        }
        $selected = [];
        foreach ($parents as $parent) {
            $id = self::intValue($parent['id'] ?? null);
            $name = self::stringValue($parent['name'] ?? null);
            $selected[$id] = ['id' => $id, 'name' => $name, 'revision' => VdefRevision::fromState($name, $itemsByParent[$id] ?? [])];
        }
        return $selected;
    }

    /** The VDEF's expression as the text RRDtool receives, with nested VDEFs expanded. */
    public function preview(int $id): string
    {
        return self::resolvePreview($this->database, $id);
    }

    /**
     * Expands nested VDEFs recursively; a VDEF that includes itself is shown as "[recursive VDEF]".
     *
     * @param array<int, true> $visited
     */
    private static function resolvePreview(Connection $database, int $id, array $visited = []): string
    {
        if (isset($visited[$id])) {
            return '[recursive VDEF]';
        }
        $visited[$id] = true;
        $items = $database->fetchAllAssociative('SELECT id, type, value FROM vdef_items WHERE vdef_id = ? ORDER BY sequence, id', [$id]);
        $parts = [];
        foreach ($items as $item) {
            $type = self::intValue($item['type'] ?? null);
            $value = self::stringValue($item['value'] ?? null);
            $parts[] = $type === 5
                ? self::resolvePreview($database, (int) $value, $visited)
                : VdefFunctions::rrdValue($type, $value);
        }
        return implode(',', $parts);
    }

    private static function intValue(mixed $value): int
    {
        return is_scalar($value) ? (int) $value : 0;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
