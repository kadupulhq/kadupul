<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;
use Kadupul\Graphing\Application\Port\VisibleGraphs;
use Kadupul\Graphing\Application\ReadModel\GraphPage;
use Kadupul\Graphing\Application\ReadModel\GraphSummary;
use Kadupul\IdentityAccess\Contract\VisibilityClause;
use Kadupul\IdentityAccess\Contract\VisibilitySql;
use Kadupul\IdentityAccess\Contract\VisibilitySubject;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Applies the rule of get_allowed_graphs() in lib/auth.php, which also hides
 * the graphs of deleted devices. The rule comes from VisibilitySql; it is
 * built here from literal parts, as ADR 0014 asks of new SQL.
 */
final readonly class DbalVisibleGraphs implements VisibleGraphs
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function page(int $actorId, string $search, ?int $deviceId, int $offset, int $limit): GraphPage
    {
        $query = $this->visible($actorId)->orderBy('gtg.title_cache')->addOrderBy('gl.id')
            // One row more than the page tells whether another page follows.
            ->setFirstResult($offset)->setMaxResults($limit + 1);
        if ($search !== '') {
            $query->andWhere('gtg.title_cache LIKE :search')->setParameter('search', '%' . addcslashes($search, '\\%_') . '%');
        }
        if ($deviceId !== null) {
            $query->andWhere('gl.host_id = :device')->setParameter('device', $deviceId, ParameterType::INTEGER);
        }
        $rows = $query->fetchAllAssociative();

        return new GraphPage(array_map(self::summary(...), array_slice($rows, 0, $limit)), count($rows) > $limit);
    }

    #[\Override]
    public function find(int $actorId, int $graphId): ?GraphSummary
    {
        $row = $this->visible($actorId)->andWhere('gl.id = :graph')->setParameter('graph', $graphId, ParameterType::INTEGER)->fetchAssociative();

        return $row === false ? null : self::summary($row);
    }

    private function visible(int $actorId): QueryBuilder
    {
        $mode = VisibilitySql::mode($this->database->fetchOne(VisibilitySql::MODE));
        $policies = $this->database->fetchAllAssociative(VisibilitySql::POLICIES, [$actorId, $actorId]);
        $allowed = CompositeExpression::or('1 = 0');
        foreach (array_merge(...VisibilitySql::rule($mode, $policies)) as $clauses) {
            $all = CompositeExpression::and('1 = 1');
            foreach ($clauses as $clause) {
                $all = $all->with(self::clause($clause));
            }
            $allowed = $allowed->with($all);
        }

        return $this->database->createQueryBuilder()
            ->select('gl.id', 'gtg.title_cache', 'h.id AS device_id', 'gt.name AS template_name', 'gtg.width', 'gtg.height')
            ->from('graph_local', 'gl')
            ->innerJoin('gl', 'graph_templates_graph', 'gtg', 'gtg.local_graph_id = gl.id')
            ->leftJoin('gl', 'graph_templates', 'gt', 'gt.id = gl.graph_template_id')
            ->leftJoin('gl', 'host', 'h', 'h.id = gl.host_id')
            ->where("(h.id > 0 AND h.deleted = '') OR h.id IS NULL")
            ->andWhere($allowed);
    }

    private static function clause(VisibilityClause $clause): CompositeExpression
    {
        $field = match ($clause->subject) {
            VisibilitySubject::Graph => 'gl.id',
            VisibilitySubject::Device => 'h.id',
            VisibilitySubject::GraphTemplate => 'gl.graph_template_id',
        };
        $operator = $clause->allowsByDefault ? 'NOT IN' : 'IN';
        $exceptions = $clause->isGroup ? 'user_auth_group_perms WHERE group_id' : 'user_auth_perms WHERE user_id';

        return CompositeExpression::and("$field $operator (SELECT item_id FROM $exceptions = $clause->holderId AND type = {$clause->subject->value})");
    }

    /** @param array<string, mixed> $row */
    private static function summary(array $row): GraphSummary
    {
        return new GraphSummary(
            self::integer($row['id']),
            self::text($row['title_cache']),
            $row['device_id'] === null ? null : self::integer($row['device_id']),
            $row['template_name'] === null ? null : self::text($row['template_name']),
            self::integer($row['width']),
            self::integer($row['height']),
        );
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
