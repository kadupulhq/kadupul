<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

/**
 * Confirm PDO results even when the caller selected silent error handling.
 * Each feature names itself in LABEL, which prefixes the failure messages.
 */
abstract class LegacyPdoSql
{
    protected const string LABEL = '';

    /** @param array<int|string, mixed> $parameters */
    public static function execute(\PDO $database, string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $database->prepare($sql);
        if ($statement === false) {
            self::failure($database, static::LABEL . ' database operation could not be confirmed.');
        }
        if (!$statement->execute($parameters)) {
            self::failure($statement, static::LABEL . ' database operation could not be confirmed.');
        }
        return $statement;
    }

    /** @return array<int|string, bool|float|int|string|null>|false */
    public static function one(\PDOStatement $statement, int $mode = \PDO::FETCH_ASSOC): array|false
    {
        $row = $statement->fetch($mode);
        self::confirmRead($statement);
        if (!is_array($row)) {
            return false;
        }
        /** @var array<int|string, bool|float|int|string|null> $row */
        return $row;
    }

    /** @return list<array<string, bool|float|int|string|null>> */
    public static function all(\PDOStatement $statement): array
    {
        /** @var list<array<string, bool|float|int|string|null>> $rows */
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        self::confirmRead($statement);
        return $rows;
    }

    public static function column(\PDOStatement $statement): bool|float|int|string|null
    {
        $value = $statement->fetchColumn();
        self::confirmRead($statement);
        return $value;
    }

    private static function confirmRead(\PDOStatement $statement): void
    {
        if ($statement->errorCode() !== '00000') {
            self::failure($statement, static::LABEL . ' database result could not be confirmed.');
        }
    }

    private static function failure(\PDO|\PDOStatement $source, string $message): never
    {
        $error = new \PDOException($message);
        // Keep the native driver identity for diagnosis and known duplicate handling;
        // never put SQL text or submitted values in the message.
        $error->errorInfo = $source->errorInfo();
        throw $error;
    }
}
