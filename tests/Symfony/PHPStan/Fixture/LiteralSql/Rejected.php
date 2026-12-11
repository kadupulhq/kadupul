<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\Fixture\LiteralSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

final class Rejected
{
    /**
     * @param 'ASC'|'DESC' $direction
     * @param list<string> $names
     */
    public function run(Connection $db, \PDO $pdo, string $name, string $direction, array $names, mixed $anything, float $ratio): void
    {
        $db->fetchOne("SELECT id FROM host WHERE description = '" . $name . "'");
        $db->fetchOne("SELECT id FROM host WHERE description = '$name'");
        $db->fetchAllAssociative('SELECT * FROM host ORDER BY id ' . $direction);
        $db->executeQuery($name);
        $db->executeStatement(sql: $name);
        $db->prepare(...[$name]);
        $db->fetchAllAssociative('SELECT ' . implode(', ', $names) . ' FROM host');
        $db->fetchAllAssociative('SELECT ' . $db->quoteIdentifier($name) . ' FROM host');
        $db->fetchAllAssociative('SELECT * FROM host WHERE id IN (' . $db->quote($name) . ')');
        $db->fetchAllAssociative(sprintf('SELECT * FROM %s', $name));
        $db->fetchAllAssociative('SELECT * FROM host' . ($name ?: ''));
        $db->fetchAllAssociative('SELECT * FROM host WHERE weight > ' . $ratio);
        $db->fetchAllAssociative((string) $anything);
        $pdo->query("SHOW TABLE STATUS WHERE Name = '$name'");
        $pdo->exec('DROP TABLE ' . $name);
        $pdo->prepare(strtoupper($name));
    }

    public function build(QueryBuilder $qb, string $value): void
    {
        $qb->select($value)
            ->from('host')
            ->where('name = ' . $value)
            ->andWhere($qb->expr()->eq('name', $value))
            ->orderBy('name', $value);
    }
}
