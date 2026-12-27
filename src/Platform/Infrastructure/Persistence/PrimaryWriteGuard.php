<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Platform\Contract\LegacyConfiguration;

/**
 * Checks before a Utilities write opens its transaction: the caller owns the
 * transaction, the primary collector serves the request, and every table the
 * write and its authorization recheck lock is transactional.
 */
final class PrimaryWriteGuard
{
    /** The account and realm tables the authorization recheck locks. */
    public const array AUTHORIZATION_TABLES = ['user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];

    /** @param list<string> $tables fixed table names from the caller, never request input */
    public static function prepare(Connection $database, LegacyConfiguration $configuration, array $tables, string $operation): void
    {
        if ($database->isTransactionActive()) {
            throw new \RuntimeException($operation . ' requires its own transaction.');
        }
        if (!$database->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }
        if (($configuration->values()['collector_id'] ?? null) !== 1) {
            throw new \RuntimeException($operation . ' requires the primary collector.');
        }
        foreach ([...$tables, ...self::AUTHORIZATION_TABLES] as $table) {
            // SHOW CREATE TABLE sees a temporary table that shadows the real one.
            $definition = $database->fetchNumeric('SHOW CREATE TABLE ' . $database->quoteSingleIdentifier($table));
            if ($definition === false || !is_string($definition[1] ?? null) || preg_match('/\n\) ENGINE=InnoDB\b/i', $definition[1]) !== 1) {
                throw new \RuntimeException($operation . ' requires transactional tables.');
            }
        }
        $database->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
}
