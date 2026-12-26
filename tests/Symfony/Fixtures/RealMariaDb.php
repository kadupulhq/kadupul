<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * The MariaDB KADUPUL_TEST_MYSQL_DSN names, for SQL that SQLite cannot express;
 * skipped without it. Point it at a throwaway database: the tests drop and
 * recreate settings, and the widening use case walks every table it finds.
 */
trait RealMariaDb
{
    protected function realMariaDb(bool $administrative = false): Connection
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to run against a real MariaDB.');
        }
        // The variable holds a PDO DSN, shared with tests/security; its keys
        // happen to match DBAL's parameter names.
        $params = ['driver' => 'pdo_mysql', 'user' => getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', 'password' => getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''];
        if ($administrative) {
            $params['user'] = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: $params['user'];
            $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
            if ($password !== false) {
                $params['password'] = $password;
            }
        }
        foreach (explode(';', (string) preg_replace('/^mysql:/', '', $dsn)) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            if (in_array($key, ['host', 'port', 'dbname', 'unix_socket', 'charset'], true)) {
                $params[$key] = $key === 'port' ? (int) $value : $value;
            }
        }

        return DriverManager::getConnection($params);
    }
}
