<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\After;

/** Tables of cacti.sql on the server of KADUPUL_TEST_MYSQL_DSN, in a schema that lasts for one test. */
trait ShippedTables
{
    use RealMariaDb;

    protected ?Connection $shippedTables = null;

    /** @param list<string> $tables */
    protected function shippedTables(array $tables): Connection
    {
        $database = $this->realMariaDb(true);
        $schema = 'shipped_' . bin2hex(random_bytes(8));
        $database->executeStatement('CREATE DATABASE `' . $schema . '`');
        $this->shippedTables = $database;
        $database->executeStatement('USE `' . $schema . '`');
        $definitions = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
        self::assertIsString($definitions);
        foreach ($tables as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?\n\) ENGINE=[^;]*;/s', $definitions, $match), $table);
            $database->executeStatement($match[0]);
        }

        return $database;
    }

    /** Another session on the same schema. */
    protected function otherSession(): Connection
    {
        $session = $this->realMariaDb(true);
        $schema = $this->shippedTables?->fetchOne('SELECT DATABASE()');
        self::assertIsString($schema);
        $session->executeStatement('USE `' . $schema . '`');

        return $session;
    }

    #[After]
    protected function dropShippedTables(): void
    {
        $schema = $this->shippedTables?->fetchOne('SELECT DATABASE()');
        if (is_string($schema) && str_starts_with($schema, 'shipped_')) {
            $this->shippedTables?->executeStatement('DROP DATABASE `' . $schema . '`');
        }
        $this->shippedTables?->close();
    }
}
