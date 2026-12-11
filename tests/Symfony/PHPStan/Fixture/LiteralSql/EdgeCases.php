<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

final class EdgeCases
{
    public string $value = '';

    /**
     * @param list<string> $columns
     * @param Missing $missing a class reflection cannot find
     */
    public function run(Connection $db, QueryBuilder $qb, string $name, string $method, array $columns, object $object, Direction $direction, self $other, int $id, callable $join, object $missing): void
    {
        $db->{$method}('SELECT 1');
        $db->fetchOne(params: [1], query: $name);
        $db->fetchOne(params: [1], query: 'SELECT 1');
        $db->prepare();
        $qb->select(...$columns);
        $qb->select(...['id', 'name']);
        $qb->andWhere($object);
        $db->fetchOne('SELECT ' . $other->quoteIdentifier('id'));
        $db->fetchOne('SELECT ' . $db->quoteIdentifier(identifier: 'id'));
        $db->fetchOne('SELECT ' . $db->quoteIdentifier(...['id']));
        $db->fetchOne('SELECT ' . $join(',', ['a']));
        $db->fetchOne('SELECT ' . implode(separator: ',', array: ['a']));
        $db->fetchOne('SELECT ' . implode(',', [$name]));
        $db->fetchOne('SELECT ' . implode(',', ['a', 'b' . $id]));
        $db->fetchOne('SELECT ' . implode(',', [...$columns]));
        $db->fetchOne('SELECT ' . implode(',', array_fill(0, $id, $name)));
        $db->fetchOne('SELECT ' . implode(',', array_fill(0, $id, ...[$name])));
        $db->fetchOne('SELECT ' . $direction->name . ' ' . $direction->value);
        $db->fetchOne('SELECT ' . $other->value);
        $db->fetchOne('SELECT ' . $direction->{$method});
        $db->fetchOne('SELECT ' . ($name ?? 'id'));
        $db->fetchOne('SELECT ' . match ($id) {
            1 => 'a',
            default => $name,
        });
        $db->fetchOne('SELECT ' . str_repeat($name, $id));
        $db->fetchOne('SELECT ' . substr('abc', 0, (int) $name) . substr('abc', $name));
        $db->fetchOne('SELECT ' . trim($name));
        $db->fetchOne('SELECT 1' . "{$name}");
        $missing->fetchOne($name);
        $db->fetchOne('SELECT ' . $other->{$method}());
        $db->fetchOne('SELECT ' . implode(...));
        $qb->andWhere($other);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return $identifier;
    }
}
