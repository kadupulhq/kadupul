<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\GraphRuleStore;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\GraphRuleChange;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * automation_graph_rules. lib/api_automation.php reads enabled rules when it
 * creates graphs for a device, using graph_type_id as an snmp_query_graph ID
 * of the rule's Data Query. A rule's Graph Creation Criteria are its
 * automation_graph_rule_items, and its Device Selection Criteria are the
 * automation_match_rule_items of rule_type 1; tree rules keep theirs in the
 * same table under rule_type 3. A bulk action locks its rules in ID order.
 */
#[AsAlias(GraphRuleStore::class)]
final readonly class DbalGraphRuleStore implements GraphRuleStore
{
    private DbalAutomationRuleRows $rows;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        AutomationTemplateAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        $this->rows = DbalAutomationRuleRows::create(AutomationRuleKind::Graph, $database, $access, $audit, $configuration, ['snmp_query', 'snmp_query_graph']);
    }

    public function choices(): array
    {
        $queries = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, name FROM snmp_query ORDER BY name, id') as $row) {
            $queries[self::int($row['id'])] = self::text($row['name']);
        }
        $types = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, snmp_query_id, name FROM snmp_query_graph ORDER BY name, id') as $row) {
            $types[self::int($row['id'])] = ['query' => self::int($row['snmp_query_id']), 'name' => self::text($row['name'])];
        }
        return ['queries' => $queries, 'graphTypes' => $types];
    }

    public function find(int $id): ?GraphRule
    {
        $row = $this->rows->find($id);
        if ($row === false) {
            return null;
        }
        return self::rule($row);
    }

    public function findRules(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rules = [];
        foreach ($this->rows->findAll($ids) as $row) {
            $rules[self::int($row['id'])] = self::rule($row);
        }
        return $rules;
    }

    public function save(int $actorId, ?int $id, GraphRuleChange $change, ?string $revision): int
    {
        return $this->rows->write($actorId, $id === null ? 'create' : 'edit', function () use ($id, $change, $revision): int {
            $this->assertGraphType($change);
            if ($id === null) {
                $this->database->insert('automation_graph_rules', $change->columns());
                return $this->rows->insertedId('Graph rule creation was not confirmed.');
            }
            $this->rows->lockForEdit($id, $revision);
            $this->database->update('automation_graph_rules', $change->columns(), ['id' => $id]);
            return $id;
        });
    }

    public function deleteRules(int $actorId, array $ids, array $revisions): void
    {
        $this->rows->deleteRules($actorId, $ids, $revisions);
    }

    public function duplicateRules(int $actorId, array $ids, array $revisions, string $nameFormat): void
    {
        $this->rows->assertSelection($ids, $revisions);
        // Refuse a malformed format before the transaction; the names it produces are checked under the lock.
        GraphRule::copyName($nameFormat, 'x');
        $this->rows->duplicateRules($actorId, $ids, $revisions, function (array $row) use ($nameFormat): void {
            $this->database->insert('automation_graph_rules', [
                'name' => GraphRule::copyName($nameFormat, self::text($row['name'])),
                'snmp_query_id' => self::int($row['snmp_query_id']),
                'graph_type_id' => self::int($row['graph_type_id']),
                // As on the legacy page, no copy takes action before it is reviewed.
                'enabled' => '',
            ]);
        });
    }

    public function setEnabled(int $actorId, array $ids, array $revisions, bool $enabled): void
    {
        $this->rows->setEnabled($actorId, $ids, $revisions, $enabled);
    }

    /** @param array<string, mixed> $row */
    private static function rule(array $row): GraphRule
    {
        return new GraphRule(
            self::int($row['id']),
            self::text($row['name']),
            self::int($row['snmp_query_id']),
            self::int($row['graph_type_id']),
            self::text($row['enabled']) === 'on',
            GraphRule::revisionOf($row)
        );
    }

    /** Shared locks keep the Data Query and its Graph Type from being deleted or reassigned before commit. */
    private function assertGraphType(GraphRuleChange $change): void
    {
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
        if ($this->database->fetchOne('SELECT id FROM snmp_query WHERE id = ?' . $lock, [$change->snmpQueryId]) === false) {
            throw new GraphRuleRejected('Choose an existing Data Query.', [], 'snmp_query_id');
        }
        $query = $this->database->fetchOne('SELECT snmp_query_id FROM snmp_query_graph WHERE id = ?' . $lock, [$change->graphTypeId]);
        if ($query === false || self::int($query) !== $change->snmpQueryId) {
            throw new GraphRuleRejected('Choose a Graph Type of the selected Data Query.', [], 'graph_type_id');
        }
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** NULL columns read as empty text, as the legacy form showed them. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
