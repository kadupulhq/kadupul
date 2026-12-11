<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

final class Accepted
{
    private const string TABLE = 'host';
    private const array COLUMNS = ['name' => 'description', 'address' => 'hostname'];

    /**
     * @param list<int> $ids
     */
    public function run(Connection $db, \PDO $pdo, int $id, bool $lock, array $ids, string $sort, Direction $direction, ?Connection $maybe): void
    {
        $db->fetchOne('SELECT 1');
        $db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ?', [$id]);
        $db->executeStatement('DELETE FROM host WHERE id = ' . $id);
        $db->fetchAllAssociative("SELECT * FROM host WHERE id = {$id}");
        $db->fetchOne('SELECT 1' . ($lock ? ' FOR UPDATE' : ''));
        $db->fetchOne('SELECT 1' . match ($lock) {
            true => ' FOR UPDATE',
            false => '',
        });
        $db->fetchAllAssociative('SELECT * FROM host WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids);
        $db->fetchAllAssociative('SELECT * FROM host WHERE id IN (' . rtrim(str_repeat('?, ', count($ids)), ', ') . ')', $ids);
        $db->fetchAllAssociative('SELECT * FROM host WHERE id IN (' . substr(str_repeat('?,', count($ids)), 0, -1) . ')', $ids);
        $db->fetchAllAssociative(sprintf('SELECT * FROM host LIMIT %d', $id));
        $db->fetchAllAssociative('SELECT * FROM host ORDER BY ' . (self::COLUMNS[$sort] ?? 'id') . ' ' . $direction->value);
        $db->fetchAllAssociative('SELECT ' . $db->quoteIdentifier(self::TABLE) . '.id FROM host');
        $db->fetchAllAssociative('SELECT ' . $db->getDatabasePlatform()->quoteSingleIdentifier('name') . ' FROM host');
        $db->fetchAllAssociative(sql: 'SELECT 1');
        $maybe?->fetchOne('SELECT 1');

        $sql = 'SELECT id FROM host';
        foreach ($ids as $ignored) {
            $sql .= ' UNION SELECT id FROM host';
        }
        $db->fetchFirstColumn($sql);

        $pdo->prepare('SELECT * FROM host WHERE id = ?');
        $pdo->query('SELECT 1');
        $pdo->exec('DELETE FROM host WHERE id = ' . $id);

        // Not SQL arguments, and not SQL sinks.
        $db->fetchOne('SELECT ?', [$sort]);
        $db->quote($sort);
        $statement = $pdo->prepare('SELECT ?');
        $statement->execute([$sort]);
    }

    public function build(QueryBuilder $qb, string $value, Connection $db, bool $lock): void
    {
        $qb->select('id', 'name')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('name', ':name'))
            ->andWhere($qb->expr()->and($qb->expr()->gt('id', '0'), $qb->expr()->isNotNull('name')))
            ->orderBy('name', 'ASC')
            ->setParameter('name', $value);
        $db->fetchOne(match ($lock) {
            true => $qb->getSQL(),
            false => 'SELECT 1',
        });
        $qb->setValue('ratio', 1.5);
        $counter = new \ArrayObject();
        $count = static fn(): int => $counter->count();
        $count();
    }
}
