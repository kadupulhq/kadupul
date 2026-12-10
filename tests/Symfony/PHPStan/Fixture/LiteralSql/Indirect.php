<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;

final class Indirect extends Connection
{
    /**
     * @param array<string, int> $row
     * @param class-string<Connection> $class
     */
    public function run(Connection $db, QueryBuilder $qb, string $name, int $id, array $row, string $class, EdgeCases $other, mixed $decoded): void
    {
        parent::executeQuery('SELECT ' . $name);
        parent::executeQuery('SELECT 1');
        self::fetchOne($name);
        $class::fetchOne($name);
        $fetch = $db->fetchOne(...);
        $static = parent::fetchOne(...);
        $length = strlen(...);
        call_user_func([$db, 'fetchOne'], $name);
        array_map([$db, 'executeStatement'], [$name]);
        call_user_func([$db, $name], 'SELECT 1');
        call_user_func([$other, 'run'], $name);
        call_user_func([$db, 'fetchOne', 'extra'], $name);
        array_filter([$db, $db]);
        $db->insert('host', ['description' => $name, 'id' => $id]);
        $db->insert('host', [$name => 1]);
        $db->insert(table: 'host', data: $row);
        $db->update($name, ['description' => 'x'], ['id' => $id]);
        $db->delete('host', criteria: [$name => 1]);
        $db->delete(...['host', ['id' => 1]]);
        $db->insert('host', [], ['description' => \PDO::PARAM_STR]);
        $qb->where(CompositeExpression::and('a = 1', 'b = 2'));
        $qb->where(CompositeExpression::and('a = ' . $name));
        $qb->where($qb->expr()->and('a = 1')->with($name));
        $qb->with('recent', 'SELECT 1')->with('named', 'SELECT ' . $name);
        $qb->values(['description' => '?'])->values([$name => '?']);
        $db->getNativeConnection()->query($name);
        $other->getNativeConnection()->query($name);
        $db->fetchOne('SELECT ' . (string) $id . ', ' . implode(', ', array_keys(['a' => 1, 'b' => 2])));
        $db->fetchOne('SELECT ' . implode(', ', array_values([$name])));
        $db->fetchOne('SELECT ' . implode(', ', array_keys(...[['a' => 1]])));
        $db->fetchOne('SELECT ' . implode(', ', array_flip([$name])));
        $stored = [$db, 'executeQuery'];
        $wrapped = \Closure::fromCallable([$db, 'fetchOne']);
        $qb->where(new CompositeExpression('AND', ['a = 1', 'b = ' . $name]));
        $qb->where(new CompositeExpression('AND', 'a = 1', 'b = 2'));
        $qb->where(new CompositeExpression('AND', 'a = ' . $name));
        $db->insert('host', $decoded);
        $db->update('host', json_decode($name, true), ['id' => $id]);
        $db->fetchOne('SELECT ' . implode(', ', array_keys([$name => 1])));
        $db->fetchOne('SELECT id FROM host WHERE id IN (' . $qb->getSQL() . ')');
        $db->executeStatement($db->getDatabasePlatform()->getTruncateTableSQL('host'));
        $db->executeStatement($db->getDatabasePlatform()->getTruncateTableSQL($name));
        $steps = [$db];
        $steps[] = 'executeQuery';
        $steps($name);
        $reversed = [1 => 'executeQuery', 0 => $db];
        $pair = [$id, $name];
        $pair[0]++;
    }
}
