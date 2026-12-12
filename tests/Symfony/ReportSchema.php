<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** The cacti.sql report tables and the tables their item labels join, in SQLite. */
final class ReportSchema
{
    public static function connection(?Configuration $configuration = null): Connection
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        foreach ([
            "CREATE TABLE reports (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '',
                cformat TEXT NOT NULL DEFAULT '', format_file TEXT NOT NULL DEFAULT '', font_size INT NOT NULL DEFAULT 0, alignment INT NOT NULL DEFAULT 0,
                graph_linked TEXT NOT NULL DEFAULT '', intrvl INT NOT NULL DEFAULT 0, count INT NOT NULL DEFAULT 0, offset INT NOT NULL DEFAULT 0,
                mailtime INT NOT NULL DEFAULT 0, subject TEXT NOT NULL DEFAULT '', from_name TEXT NOT NULL, from_email TEXT NOT NULL, email TEXT NOT NULL,
                bcc TEXT NOT NULL, attachment_type INT NOT NULL DEFAULT 1, graph_height INT NOT NULL DEFAULT 0, graph_width INT NOT NULL DEFAULT 0,
                graph_columns INT NOT NULL DEFAULT 0, thumbnails TEXT NOT NULL DEFAULT '', lastsent INT NOT NULL DEFAULT 0, enabled TEXT DEFAULT '')",
            "CREATE TABLE reports_items (id INTEGER PRIMARY KEY AUTOINCREMENT, report_id INT NOT NULL DEFAULT 0, item_type INT NOT NULL DEFAULT 1,
                tree_id INT NOT NULL DEFAULT 0, branch_id INT NOT NULL DEFAULT 0, tree_cascade TEXT NOT NULL DEFAULT '', graph_name_regexp TEXT NOT NULL DEFAULT '',
                site_id INT NOT NULL DEFAULT -1, host_template_id INT NOT NULL DEFAULT -1, host_id INT NOT NULL DEFAULT -1, graph_template_id INT NOT NULL DEFAULT -1,
                local_graph_id INT NOT NULL DEFAULT 0, timespan INT NOT NULL DEFAULT 0, align INT NOT NULL DEFAULT 1, item_text TEXT NOT NULL,
                font_size INT NOT NULL DEFAULT 10, sequence INT NOT NULL DEFAULT 0)",
            "CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT NOT NULL, full_name TEXT DEFAULT '')",
            'CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT NOT NULL)',
            'CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INT NOT NULL, title_cache TEXT NOT NULL)',
            'CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, title TEXT NOT NULL)',
            'CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
        ] as $statement) {
            $database->executeStatement($statement);
        }

        return $database;
    }

    /** @param array<string, int|string> $fields */
    public static function report(Connection $database, int $owner, string $name, array $fields = []): int
    {
        $database->insert('reports', ['user_id' => $owner, 'name' => $name] + $fields + ['from_name' => '', 'from_email' => '', 'email' => 'ops@example.test', 'bcc' => '']);

        return (int) $database->lastInsertId();
    }

    /** @param array<string, int|string> $fields */
    public static function item(Connection $database, int $report, int $sequence, array $fields = []): int
    {
        $database->insert('reports_items', ['report_id' => $report, 'sequence' => $sequence] + $fields + ['item_text' => '']);

        return (int) $database->lastInsertId();
    }
}
