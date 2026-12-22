<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Port\CdefStore;
use Kadupul\GraphDefinition\Domain\Cdef;
use Kadupul\GraphDefinition\Domain\CdefFilters;
use Kadupul\GraphDefinition\Domain\CdefFunctions;
use Kadupul\GraphDefinition\Domain\CdefItem;
use Kadupul\GraphDefinition\Domain\CdefPage;
use Kadupul\GraphDefinition\Domain\CdefRevision;
use Kadupul\GraphDefinition\Domain\CdefSummary;
use Kadupul\GraphDefinition\Infrastructure\Legacy\LegacyCdefDeletion;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\CdefReferenceReadiness;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** CDEFs in the legacy cdef and cdef_items tables. Writes are audited, run on the primary collector, and require the revision the caller read. */
#[AsAlias(CdefStore::class)]
final readonly class DbalCdefStore implements CdefStore
{
    // Far longer than any usable RPN expression; keeps the editor page bounded.
    private const int PREVIEW_LIMIT = 16384;
    private const string PREVIEW_TRUNCATED = ' [preview truncated]';
    // Every table a write changes or locks, with the permission tables the actor recheck reads.
    private const array WRITE_TABLES = ['cdef', 'cdef_items', 'graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private const string STALE = 'The CDEF changed since you opened this form. Reload before saving.';
    // Legacy counts distinct graph/template uses, not graph items.
    private const string USAGE = 'SELECT c.id, c.name,
        (SELECT COUNT(*) FROM (SELECT DISTINCT cdef_id, graph_template_id, local_graph_id FROM graph_templates_item WHERE local_graph_id > 0) g WHERE g.cdef_id = c.id) AS graphs,
        (SELECT COUNT(*) FROM (SELECT DISTINCT cdef_id, graph_template_id, local_graph_id FROM graph_templates_item WHERE local_graph_id = 0) t WHERE t.cdef_id = c.id) AS templates
        FROM cdef c';

    private AuditedPrimaryWrite $writes;

    /** Wires the database, access check, audit trail, configuration and the CDEF reference readiness check. */
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private CdefAccess $access,
        AuditTrail $audit,
        private LegacyConfiguration $configuration,
        private CdefReferenceReadiness $readiness,
    ) {
        $this->writes = new AuditedPrimaryWrite($database, $audit, $configuration, $access->assertCurrent(...), self::WRITE_TABLES, 'CDEF', 'CDEFs', 'graph_definition.cdef', 'cdef');
    }

    /** The num_rows_table setting, or 25 when it is unset or outside 1 to 5000. */
    public function defaultRows(): int
    {
        $rows = filter_var($this->database->fetchOne("SELECT value FROM settings WHERE name = 'num_rows_table'"), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        return $rows === false ? 25 : $rows;
    }

    /** True when the default_has setting is on. */
    public function defaultHasGraphs(): bool
    {
        return $this->database->fetchOne("SELECT value FROM settings WHERE name = 'default_has'") === 'on';
    }

    /** One page of user CDEFs, counting the graphs and templates that use each. */
    public function list(CdefFilters $filters): CdefPage
    {
        $where = ' WHERE c.`system` = 0';
        $params = [];
        if ($filters->filter !== '') {
            $where .= " AND c.name LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($filters->filter, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($filters->hasGraphs) {
            $where .= ' AND EXISTS (SELECT 1 FROM graph_templates_item gi WHERE gi.cdef_id = c.id AND gi.local_graph_id > 0)';
        }
        $sort = ['name' => 'c.name', 'graphs' => 'graphs', 'templates' => 'templates'][$filters->sortColumn];
        $total = self::intValue($this->database->fetchOne('SELECT COUNT(*) FROM cdef c' . $where, $params));
        $rows = $this->database->fetchAllAssociative(
            self::USAGE . $where . ' ORDER BY ' . $sort . ' ' . $filters->sortDirection . ', c.id ASC LIMIT ? OFFSET ?',
            [...$params, $filters->rows, ($filters->page - 1) * $filters->rows],
            [...array_fill(0, count($params), ParameterType::STRING), ParameterType::INTEGER, ParameterType::INTEGER],
        );
        return new CdefPage($this->summaries($rows, ''), $total, $filters);
    }

    /** The user CDEF with labelled items and its expanded preview, or null. */
    public function find(int $id): ?Cdef
    {
        $parent = $this->database->fetchAssociative('SELECT id, hash, `system`, name FROM cdef WHERE id = ? AND `system` = 0', [$id]);
        if ($parent === false) {
            return null;
        }
        $rows = $this->items($id, '');
        $version = $this->rrdtoolVersion();
        $expanded = [];
        $items = [];
        foreach ($rows as $row) {
            $type = self::intValue($row['type'] ?? null);
            $value = self::stringValue($row['value'] ?? null);
            $label = match ($type) {
                CdefFunctions::SPECIAL_DATA_SOURCE => CdefFunctions::DATA_SOURCES[$value] ?? $value,
                CdefFunctions::CDEF => $this->referencedCdefLabel($value),
                default => CdefFunctions::rpn($type, $value, $version),
            };
            $items[] = new CdefItem(self::intValue($row['id'] ?? null), self::intValue($row['sequence'] ?? null), $type, $value, $label);
        }
        return new Cdef($id, self::stringValue($parent['name'] ?? null), CdefRevision::of($parent, $rows), $items, $this->preview($id, $expanded, [], $version));
    }

    /** Summaries and revisions for the user CDEFs among $ids, keyed by id; ids that do not exist are left out. */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $parents = $this->database->fetchAllAssociative("SELECT id, hash, `system`, name FROM cdef WHERE `system` = 0 AND id IN ($marks) ORDER BY id", $ids);
        $summaries = $this->summaries($this->database->fetchAllAssociative(self::USAGE . " WHERE c.`system` = 0 AND c.id IN ($marks) ORDER BY c.id", $ids), '', $ids);
        $result = [];
        foreach ($parents as $index => $parent) {
            $id = self::intValue($parent['id'] ?? null);
            $result[$id] = ['summary' => $summaries[$index], 'revision' => CdefRevision::of($parent, $this->items($id, ''))];
        }
        return $result;
    }

    /**
     * Function names RRDtool supports at the configured version, keyed by stored value.
     *
     * @return array<int|string, string>
     */
    public function functions(): array
    {
        return CdefFunctions::functions($this->rrdtoolVersion());
    }

    /**
     * Other user CDEFs that an item may reference, keyed by id and sorted by name.
     *
     * @return array<int|string, string>
     */
    public function references(int $excludeId): array
    {
        $choices = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, name FROM cdef WHERE `system` = 0 AND id <> ? ORDER BY name, id', [$excludeId]) as $row) {
            $choices[self::stringValue($row['id'] ?? null)] = self::stringValue($row['name'] ?? null);
        }
        return $choices;
    }

    /**
     * Creates a CDEF, or renames it after checking the revision, in an audited write.
     *
     * @throws \InvalidArgumentException when the name is invalid, the CDEF is missing or it changed since $revision
     */
    public function save(int $actorId, ?int $id, string $name, ?string $revision): int
    {
        self::validateName($name);
        return $this->writes->run($actorId, $id === null ? 'create' : 'edit', 'cdef', function () use ($id, $name, $revision): int {
            if ($id === null) {
                // A 32-digit hex hash, the shape get_hash_cdef() gives templates and exports.
                $this->database->insert('cdef', ['hash' => bin2hex(random_bytes(16)), '`system`' => 0, 'name' => $name]);
                $created = (int) $this->database->lastInsertId();
                if ($created < 1) {
                    throw new \RuntimeException('CDEF creation was not confirmed.');
                }
                return $created;
            }
            $this->lockRevision($id, $revision);
            $this->database->update('cdef', ['name' => $name], ['id' => $id]);
            return $id;
        });
    }

    /**
     * Appends an item, or changes the item in $itemId, in an audited write.
     * A CDEF-type item locks every CDEF and is refused if it would make a CDEF include itself.
     *
     * @throws \InvalidArgumentException when the type or value is invalid, the item is missing, or the CDEF changed since $revision
     */
    public function saveItem(int $actorId, int $cdefId, ?int $itemId, int $type, string $value, string $revision): void
    {
        if (!isset(CdefFunctions::TYPES[$type])) {
            throw new \InvalidArgumentException('Choose a valid CDEF item type.');
        }
        $this->writes->run($actorId, 'item', 'cdef', function () use ($cdefId, $itemId, $type, $value, $revision): void {
            if ($type === CdefFunctions::CDEF) {
                // Two writers adding edges between disjoint CDEFs can still close a
                // cycle together, so every reference write takes all parent locks.
                $this->database->fetchFirstColumn('SELECT id FROM cdef ORDER BY id' . $this->forUpdate());
            }
            $items = $this->lockRevision($cdefId, $revision);
            $this->validateItem($cdefId, $type, $value);
            if ($itemId === null) {
                $sequence = 1 + max([0, ...array_map(static fn(array $item): int => self::intValue($item['sequence'] ?? null), $items)]);
                $this->database->insert('cdef_items', ['hash' => bin2hex(random_bytes(16)), 'cdef_id' => $cdefId, 'sequence' => $sequence, 'type' => $type, 'value' => $value]);
                return;
            }
            if (!in_array($itemId, array_map(static fn(array $item): int => self::intValue($item['id'] ?? null), $items), true)) {
                throw new \InvalidArgumentException('CDEF item not found.');
            }
            $this->database->update('cdef_items', ['type' => $type, 'value' => $value], ['id' => $itemId, 'cdef_id' => $cdefId]);
        });
    }

    /**
     * Removes an item in an audited write.
     *
     * @throws \InvalidArgumentException when the item is missing or the CDEF changed since $revision
     */
    public function deleteItem(int $actorId, int $cdefId, int $itemId, string $revision): void
    {
        $this->writes->run($actorId, 'item', 'cdef', function () use ($cdefId, $itemId, $revision): void {
            $this->lockRevision($cdefId, $revision);
            if ($this->database->executeStatement('DELETE FROM cdef_items WHERE id = ? AND cdef_id = ?', [$itemId, $cdefId]) !== 1) {
                throw new \InvalidArgumentException('CDEF item not found.');
            }
        });
    }

    /**
     * Swaps an item with its neighbour and renumbers the sequence in an audited write.
     *
     * @param int $offset -1 to move toward the start, 1 toward the end
     * @throws \InvalidArgumentException when the offset is invalid, the item cannot move that way, or the CDEF changed since $revision
     */
    public function moveItem(int $actorId, int $cdefId, int $itemId, int $offset, string $revision): void
    {
        if (!in_array($offset, [-1, 1], true)) {
            throw new \InvalidArgumentException('Invalid CDEF item order.');
        }
        $this->writes->run($actorId, 'item', 'cdef', function () use ($cdefId, $itemId, $offset, $revision): void {
            $order = array_map(static fn(array $item): int => self::intValue($item['id'] ?? null), $this->lockRevision($cdefId, $revision));
            $position = array_search($itemId, $order, true);
            if (!is_int($position) || !isset($order[$position + $offset])) {
                throw new \InvalidArgumentException('Invalid CDEF item order.');
            }
            [$order[$position], $order[$position + $offset]] = [$order[$position + $offset], $order[$position]];
            foreach ($order as $index => $id) {
                $this->database->update('cdef_items', ['sequence' => $index + 1], ['id' => $id, 'cdef_id' => $cdefId]);
            }
        });
    }

    /**
     * Copies the selected CDEFs and their items; each copy's name is $titleFormat with <cdef_title> replaced by the original name.
     *
     * @throws \InvalidArgumentException when the selection, a revision or the title is invalid
     */
    public function duplicate(int $actorId, array $ids, array $revisions, string $titleFormat): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, 16777215, 'Invalid CDEF selection.', self::STALE);
        if (mb_strlen($titleFormat) > 255 || preg_match('/[\x00\r\n]/', $titleFormat) === 1 || preg_match('//u', $titleFormat) !== 1) {
            throw new \InvalidArgumentException('Enter a valid title format.');
        }
        $this->writes->run($actorId, 'duplicate', 'cdef', function () use ($ids, $revisions, $titleFormat): void {
            foreach ($ids as $id) {
                $items = $this->lockRevision($id, $revisions[$id]);
                $name = str_replace('<cdef_title>', self::stringValue($this->database->fetchOne('SELECT name FROM cdef WHERE id = ?', [$id])), $titleFormat);
                self::validateName($name);
                $this->database->insert('cdef', ['hash' => bin2hex(random_bytes(16)), '`system`' => 0, 'name' => $name]);
                $copy = (int) $this->database->lastInsertId();
                foreach ($items as $item) {
                    $this->database->insert('cdef_items', ['hash' => bin2hex(random_bytes(16)), 'cdef_id' => $copy, 'sequence' => self::intValue($item['sequence'] ?? null), 'type' => self::intValue($item['type'] ?? null), 'value' => self::stringValue($item['value'] ?? null)]);
                }
            }
        });
    }

    /**
     * Deletes the selected CDEFs and their items after checking the revisions and that none is in use.
     * The deletion runs inside LegacyCdefDeletion's transaction on the primary collector, and an audit event is recorded whatever the outcome.
     *
     * @throws \InvalidArgumentException when the selection or a revision is invalid, or a CDEF is in use
     * @throws \RuntimeException when the deletion cannot be confirmed
     */
    public function delete(int $actorId, array $ids, array $revisions): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, 16777215, 'Invalid CDEF selection.', self::STALE);
        $decision = AuditEvent::DENIED;
        $outcome = AuditEvent::DENIED;
        try {
            $this->writes->prepare();
            $native = $this->database->getNativeConnection();
            if (!$native instanceof \PDO) {
                throw new \RuntimeException('CDEF deletion requires a PDO connection.');
            }
            $mysql = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform;
            $collector = $this->configuration->values()['collector_id'] ?? null;
            // The reference contract owns the transaction, the parent locks and the
            // final dependency check; this store only admits the actor and revisions.
            $deletion = new LegacyCdefDeletion($native, $collector, $mysql ? $this->readiness : null);
            $deletion->delete($ids, function (array $locked) use ($actorId, $ids, $revisions, &$decision, &$outcome): void {
                $this->access->assertCurrent($actorId);
                $decision = AuditEvent::ALLOWED;
                $outcome = AuditEvent::FAILED;
                if ($locked !== $ids) {
                    throw new \InvalidArgumentException('Invalid CDEF selection.');
                }
                foreach ($ids as $id) {
                    $this->lockRevision($id, $revisions[$id]);
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                foreach ($this->summaries($this->database->fetchAllAssociative(self::USAGE . " WHERE c.id IN ($marks) ORDER BY c.id", $ids), $this->forUpdate(), $ids) as $summary) {
                    if (!$summary->isDeletable()) {
                        throw new \InvalidArgumentException('CDEFs in use by a graph, template, aggregate or another CDEF cannot be deleted.');
                    }
                }
            });
            $outcome = AuditEvent::SUCCEEDED;
        } finally {
            $this->writes->record($actorId, 'delete', 'cdef', $decision, $outcome);
        }
    }

    /** @return list<array<string, mixed>> */
    private function items(int $cdefId, string $lock): array
    {
        return $this->database->fetchAllAssociative('SELECT id, hash, sequence, type, value FROM cdef_items WHERE cdef_id = ? ORDER BY sequence, id' . $lock, [$cdefId]);
    }

    /**
     * Nested and aggregate references, which the usage query does not count.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $selected IDs being deleted together, whose mutual references do not count
     * @return list<CdefSummary>
     */
    private function summaries(array $rows, string $lock, array $selected = []): array
    {
        $ids = array_map(static fn(array $row): int => self::intValue($row['id'] ?? null), $rows);
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $referencing = [];
        // Values are canonical decimal IDs under the reference contract; compare as text.
        foreach ($this->database->fetchAllAssociative("SELECT cdef_id, value FROM cdef_items WHERE type = 5 AND value IN ($marks)" . $lock, array_map('strval', $ids)) as $row) {
            $ownerId = self::intValue($row['cdef_id'] ?? null);
            if (!in_array($ownerId, $selected, true)) {
                $referencing[self::intValue($row['value'] ?? null)][$ownerId] = true;
            }
        }
        $aggregates = [];
        foreach (['aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
            foreach ($this->database->fetchFirstColumn("SELECT cdef_id FROM $table WHERE cdef_id IN ($marks)" . $lock, $ids) as $id) {
                $aggregateId = self::intValue($id);
                $aggregates[$aggregateId] = ($aggregates[$aggregateId] ?? 0) + 1;
            }
        }
        if ($lock !== '') {
            // Lock the graph item range too, so a writer cannot attach a graph after this check.
            $this->database->fetchFirstColumn("SELECT cdef_id FROM graph_templates_item WHERE cdef_id IN ($marks)" . $lock, $ids);
        }
        return array_map(static function (array $row) use ($referencing, $aggregates): CdefSummary {
            $rowId = self::intValue($row['id'] ?? null);
            return new CdefSummary(
                $rowId,
                self::stringValue($row['name'] ?? null),
                self::intValue($row['graphs'] ?? null),
                self::intValue($row['templates'] ?? null),
                count($referencing[$rowId] ?? []),
                $aggregates[$rowId] ?? 0,
            );
        }, $rows);
    }

    /**
     * Expand nested CDEFs once each. A chain of definitions that each include
     * the next one twice would otherwise double at every level.
     *
     * @param array<int, string> $expanded finished expansions by CDEF ID
     * @param array<int, true> $active CDEFs on the current path
     */
    private function preview(int $id, array &$expanded, array $active, string $version): string
    {
        if (isset($expanded[$id])) {
            return $expanded[$id];
        }
        if (isset($active[$id])) {
            return '[recursive CDEF]';
        }
        $active[$id] = true;
        $text = '';
        foreach ($this->database->fetchAllAssociative('SELECT type, value FROM cdef_items WHERE cdef_id = ? ORDER BY sequence, id', [$id]) as $index => $item) {
            $type = self::intValue($item['type'] ?? null);
            $value = self::stringValue($item['value'] ?? null);
            $text .= ($index === 0 ? '' : ',') . ($type === CdefFunctions::CDEF
                ? $this->preview((int) $value, $expanded, $active, $version)
                : CdefFunctions::rpn($type, $value, $version));
            if (strlen($text) > self::PREVIEW_LIMIT) {
                $text = substr($text, 0, self::PREVIEW_LIMIT) . self::PREVIEW_TRUNCATED;
                break;
            }
        }
        return $expanded[$id] = $text;
    }

    /**
     * Lock the definition and its items, then refuse a stale form.
     *
     * @return list<array<string, mixed>> the locked items in sequence order
     */
    private function lockRevision(int $id, ?string $revision): array
    {
        $parent = $this->database->fetchAssociative('SELECT id, hash, `system`, name FROM cdef WHERE id = ?' . $this->forUpdate(), [$id]);
        if ($parent === false || self::intValue($parent['system'] ?? null) !== 0) {
            throw new \InvalidArgumentException('CDEF not found.');
        }
        $items = $this->items($id, $this->forUpdate());
        if ($revision === null || !hash_equals(CdefRevision::of($parent, $items), $revision)) {
            throw new \InvalidArgumentException(self::STALE);
        }
        return $items;
    }

    /**
     * @throws \InvalidArgumentException when the value does not suit the type, or a CDEF item would include its own CDEF
     */
    private function validateItem(int $cdefId, int $type, string $value): void
    {
        $valid = match ($type) {
            CdefFunctions::FUNCTION => isset($this->functions()[$value]),
            CdefFunctions::OPERATOR => isset(CdefFunctions::OPERATORS[$value]),
            CdefFunctions::SPECIAL_DATA_SOURCE => isset(CdefFunctions::DATA_SOURCES[$value]),
            CdefFunctions::CDEF => preg_match('/\A[1-9][0-9]{0,7}\z/D', $value) === 1
                && $this->database->fetchOne('SELECT id FROM cdef WHERE id = ? AND `system` = 0', [(int) $value]) !== false,
            default => $value !== '' && mb_strlen($value) <= 150 && preg_match('//u', $value) === 1 && preg_match('/[\x00\r\n]/', $value) !== 1,
        };
        if (!$valid) {
            throw new \InvalidArgumentException('Enter a valid value for this CDEF item type.');
        }
        if ($type === CdefFunctions::CDEF && $this->reaches((int) $value, $cdefId)) {
            throw new \InvalidArgumentException('A CDEF cannot include itself, directly or through another CDEF.');
        }
    }

    /** True when following CDEF references from $from leads to $target. */
    private function reaches(int $from, int $target): bool
    {
        $edges = [];
        // A locking read sees committed edges, not the transaction's snapshot.
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
        foreach ($this->database->fetchAllAssociative('SELECT cdef_id, value FROM cdef_items WHERE type = 5' . $lock) as $row) {
            $edges[self::intValue($row['cdef_id'] ?? null)][] = self::intValue($row['value'] ?? null);
        }
        $pending = [$from];
        $seen = [];
        while ($pending !== []) {
            $current = array_pop($pending);
            if ($current === $target) {
                return true;
            }
            if (!isset($seen[$current])) {
                $seen[$current] = true;
                array_push($pending, ...($edges[$current] ?? []));
            }
        }
        return false;
    }

    /**
     * @throws \InvalidArgumentException when the name is blank, over 255 characters, not UTF-8 or holds control characters
     */
    private static function validateName(string $name): void
    {
        if (trim($name) === '' || mb_strlen($name) > 255 || preg_match('//u', $name) !== 1 || preg_match('/[\x00\r\n]/', $name) === 1) {
            throw new \InvalidArgumentException('Enter a CDEF name of at most 255 characters.');
        }
    }

    /** The row-lock suffix for MySQL queries, or an empty string. */
    private function forUpdate(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    /** The configured RRDtool version, or an empty string when unset. */
    private function rrdtoolVersion(): string
    {
        $version = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'rrdtool_version'");
        return is_string($version) ? $version : '';
    }

    private function referencedCdefLabel(string $value): string
    {
        $name = $this->database->fetchOne('SELECT name FROM cdef WHERE id = ?', [(int) $value]);
        $label = self::stringValue($name);
        return $name !== false && $label !== '' && $label !== '0' ? $label : $value;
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
