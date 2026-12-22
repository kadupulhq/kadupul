<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Kadupul\Automation\Application\Port\RuleFieldChoices;
use Kadupul\Automation\Application\Port\RuleQueryFields;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleSummary;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The columns global_item_edit() offered: the device template and device
 * columns, plus the graph template columns and the graph title for a tree rule
 * whose leaves are graphs. Values keep the legacy table prefixes (ht., h., gt.,
 * gtg.) because lib/api_automation.php builds its filters from them.
 */
#[AsAlias(RuleFieldChoices::class)]
final readonly class DbalRuleFieldChoices implements RuleFieldChoices
{
    /** TREE_ITEM_TYPE_GRAPH in include/global_constants.php. */
    private const int GRAPH_LEAF = 2;

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database, private RuleQueryFields $queryFields) {}

    public function choices(RuleCriteriaKind $kind, RuleSummary $rule): array
    {
        if ($kind === RuleCriteriaKind::GraphCreation) {
            return $rule->queryId > 0 ? $this->queryFields->inputs($rule->queryId) : [];
        }
        $choices = $this->columns('host_template', 'ht', ['id', 'hash']) + $this->columns('host', 'h', ['id', 'host_template_id']);
        if ($kind !== RuleCriteriaKind::DeviceMatch && $rule->leafType === self::GRAPH_LEAF) {
            $choices += $this->columns('graph_templates', 'gt', ['id', 'hash']);
            $choices += ['gtg.title' => 'GTG: title - varchar(255)', 'gtg.title_cache' => 'GTG: title_cache - varchar(255)'];
        }
        $choices = array_filter($choices, $kind->permitsField(...), ARRAY_FILTER_USE_KEY);
        return $kind === RuleCriteriaKind::TreeCreation ? [0 => 'Fixed String'] + $choices : $choices;
    }

    /**
     * @param non-empty-string $table
     * @param list<string> $excluded
     * @return array<string, string>
     */
    private function columns(string $table, string $prefix, array $excluded): array
    {
        $choices = [];
        foreach ($this->database->createSchemaManager()->introspectTableColumnsByUnquotedName($table) as $column) {
            $name = $column->getName();
            if (!in_array($name, $excluded, true)) {
                $choices[$prefix . '.' . $name] = strtoupper($prefix) . ': ' . $name . ' - ' . self::type($column);
            }
        }
        return $choices;
    }

    /** The column's type as a hint to the operator, for example string(100). */
    private static function type(Column $column): string
    {
        $name = Type::lookupName($column->getType());
        $length = $column->getLength();
        return $length === null ? $name : $name . '(' . $length . ')';
    }
}
