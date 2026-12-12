<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/NativeTreePresentation.php';

final class NativeReportConsumers
{
    public static function extraTables(): array
    {
        return ['reports', 'reports_items', 'user_auth', 'user_auth_realm', 'user_auth_perms',
            'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_auth_group_perms'];
    }
    public static function database(string $root, string $directory): PDO
    {
        $database = NativeTreePresentation::database($root, $directory);
        $schema = file_get_contents($root . '/cacti.sql');
        if ($schema === false) throw new RuntimeException('Canonical report schema unavailable');
        foreach (self::extraTables() as $table) {
            if (preg_match('/CREATE TABLE `?' . preg_quote($table, '/') . '`? \((.*?)\)\s+ENGINE=[^;]+;/s', $schema, $match) !== 1) throw new RuntimeException('Missing canonical report table');
            if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $database->exec($match[0]);
            } else {
                $columns = [];
                foreach (explode("\n", $match[1]) as $line) {
                    $line = rtrim(trim($line), ',');
                    if ($line === '' || preg_match('/^(?:KEY|UNIQUE KEY|CONSTRAINT) /i', $line)) continue;
                    $line = preg_replace('/\b(?:tinyint|smallint|mediumint|int|bigint)\b(?:\(\d+\))?(?: unsigned)?/i', 'INTEGER', $line);
                    $line = preg_replace('/\b(?:varchar|char)\(\d+\)/i', 'TEXT', $line);
                    $columns[] = preg_replace('/\bAUTO_INCREMENT\b|\s+ON UPDATE CURRENT_TIMESTAMP/i', '', $line);
                }
                $database->exec('CREATE TABLE ' . $table . ' (' . implode(', ', $columns) . ')');
            }
        }
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $database->createFunction('CONCAT', static fn(...$values) => in_array(null, $values, true) ? null : implode('', $values));
        }
        return $database;
    }
}
