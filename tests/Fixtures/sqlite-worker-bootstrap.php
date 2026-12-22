<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

// What include/cli_check.php gives a bin/legacy-*.php worker, over the SQLite
// file SqliteWorkerCandidate names. $fixtureRoot is the checkout under test and
// $fixtureCandidate the folder the worker runs from.

require $fixtureRoot . '/include/vendor/autoload.php';
require $fixtureRoot . '/include/global_constants.php';

/** SQLite takes the statements the workers send to MySQL once the row locks are left out. */
final class SqliteWorkerDatabase extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(preg_replace('/\s+(?:FOR UPDATE|LOCK IN SHARE MODE)\b/', '', $query), $options);
    }

    public function exec(string $statement): int|false
    {
        return str_starts_with($statement, 'SET TRANSACTION') ? 0 : parent::exec($statement);
    }
}

$database_hostname = 'fixture';
$database_port = '0';
$database_default = 'fixture';
$database_sessions = ['fixture:0:fixture' => new SqliteWorkerDatabase('sqlite:' . getenv('KADUPUL_NATIVE_WORKER_TEST_SCHEMA'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])];
$config = ['poller_id' => 1, 'url_path' => '/', 'rra_path' => $fixtureCandidate . '/rra'];

function fixture_statement(string $sql, array $parameters = []): PDOStatement
{
    $statement = $GLOBALS['database_sessions']['fixture:0:fixture']->prepare($sql);
    $statement->execute($parameters);

    return $statement;
}

function db_fetch_cell(string $sql): mixed
{
    return fixture_statement($sql)->fetchColumn();
}

function db_fetch_cell_prepared(string $sql, array $parameters = []): mixed
{
    return fixture_statement($sql, $parameters)->fetchColumn();
}

function db_fetch_row_prepared(string $sql, array $parameters = []): array
{
    return fixture_statement($sql, $parameters)->fetch(PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_assoc(string $sql): array
{
    return fixture_statement($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared(string $sql, array $parameters = []): array
{
    return fixture_statement($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
}

function db_execute_prepared(string $sql, array $parameters = []): bool
{
    return fixture_statement($sql, $parameters)->rowCount() >= 0;
}

function sql_save(array $row, string $table): int
{
    $id = (int) $row['id'];
    unset($row['id']);
    $columns = array_keys($row);
    if ($id > 0) {
        fixture_statement("UPDATE $table SET " . implode(' = ?, ', $columns) . ' = ? WHERE id = ?', [...array_values($row), $id]);

        return $id;
    }
    fixture_statement("INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')', array_values($row));

    return (int) $GLOBALS['database_sessions']['fixture:0:fixture']->lastInsertId();
}

/** The devices, graphs and trees the actor may not use are those the test lists in "refused". */
function fixture_is_allowed(string $kind, mixed $id): bool
{
    return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM refused WHERE kind = ? AND id = ?', [$kind, (int) $id]) === 0;
}

function is_device_allowed(mixed $id): bool
{
    return fixture_is_allowed('device', $id);
}

function read_config_option(string $name): string
{
    return (string) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$name]);
}

function set_config_option(string $name, mixed $value): void {}

function cacti_sizeof(mixed $value): int
{
    return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message, mixed ...$arguments): void {}

function __(string $text, mixed ...$arguments): string
{
    return $arguments === [] ? $text : vsprintf($text, $arguments);
}
