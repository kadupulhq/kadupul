<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConsoleInstallation;

use Kadupul\Platform\Infrastructure\Legacy\ConsoleInstallation;
use Kadupul\Tests\Fixtures;

require_once __DIR__ . '/Fixtures/ConsoleSelectionFaultPdo.php';

test('both native queues and failed reads keep the selected collector local', function (): void {
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || $dsn === '') {
        $this->markTestSkipped('A disposable MariaDB connection is required.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root';
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '';
    $database = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    // The shipped legacy DDL contains zero-date defaults. Match its native
    // import session before creating only these disposable fixture tables.
    $database->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, 6), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $schemas = [];
    $targets = [];
    $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($source)->toBeString();
    try {
        foreach (['local', 'main'] as $role) {
            $schema = 'console_selection_' . bin2hex(random_bytes(8));
            $database->exec('CREATE DATABASE `' . $schema . '`');
            $schemas[] = $schema;
            $targets[$role] = ['host' => $options['host'], 'port' => (int) ($options['port'] ?? 3306),
                'database' => $schema, 'username' => $user, 'password' => $password, 'ssl' => false];
        }
        $database->exec('USE `' . $targets['local']['database'] . '`');
        foreach (['poller_output', 'poller_output_boost', 'version'] as $table) {
            expect(preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*;/s', $source, $match))->toBe(1);
            $database->exec($match[0]);
        }
        $statement = $database->prepare('INSERT INTO version (cacti) VALUES (?)');
        $version = trim(file_get_contents(dirname(__DIR__, 2) . '/include/cacti_version'));
        expect($statement->execute([$version]))->toBeTrue();
        $values = $targets['local'] + ['database_sessions' => true];
        foreach (['online', 'boost', 'output', 'unreadable-boost', 'unreadable-output', 'offline'] as $mode) {
            foreach (['poller_output', 'poller_output_boost'] as $table) {
                $database->exec('DROP TABLE IF EXISTS `' . $table . '`');
                expect(preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*;/s', $source, $match))->toBe(1);
                $database->exec($match[0]);
            }
            if ($mode === 'boost' || $mode === 'output') {
                $table = $mode === 'boost' ? 'poller_output_boost' : 'poller_output';
                $database->exec('INSERT INTO `' . $table . '` (local_data_id, rrd_name, time, output) VALUES (1, \'fixture\', \'2026-01-01 00:00:00\', \'1\')');
            } elseif (str_starts_with($mode, 'unreadable-')) {
                $table = $mode === 'unreadable-boost' ? 'poller_output_boost' : 'poller_output';
                $database->exec('DROP TABLE `' . $table . '`');
            }
            $selected = ConsoleInstallation::select($values, ['collector_id' => 2, 'local' => $targets['local'], 'main' => $mode === 'offline' ? null : $targets['main']]);
            expect($selected['connection_status'])->toBe($mode === 'online' ? 'online' : ($mode === 'offline' ? 'offline' : 'recovery'), $mode)
                ->and($selected['database'])->toBe($targets[$mode === 'online' ? 'main' : 'local']['database'], $mode)
                ->and($selected['database_sessions'])->toBe($mode === 'online', $mode)
                ->and($selected['console_schema_version'])->toBe($version, $mode);
        }
    } finally {
        foreach ($schemas as $schema) {
            $database->exec('DROP DATABASE `' . $schema . '`');
        }
    }
});

dataset('read failures', function (): iterable {
    yield 'admitted empty actual queue' => ['none', ['query', 'fetchColumn', 'closeCursor']];
    yield 'query returned false' => ['query-false', ['query']];
    yield 'cursor close returned false' => ['close-false', ['query', 'fetchColumn', 'closeCursor']];
});

test('driver failures remain unconfirmed instead of empty queues', function (string $stage, array $events): void {
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || $dsn === '') $this->markTestSkipped('A disposable MySQL-compatible fixture is required.');
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root';
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
    $database = new \PDO($dsn, $user, $password === false ? '' : $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $schema = 'console_value_' . bin2hex(random_bytes(8));
    $created = false;
    try {
        $database->exec('CREATE DATABASE `' . $schema . '`');
        $created = true;
        $database->exec('USE `' . $schema . '`');
        $database->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
        $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($source)->toBeString()
            ->and(preg_match('/CREATE TABLE `?poller_output`? \(.*?\n\) ENGINE=[^;]*;/s', $source, $match))->toBe(1);
        $database->exec($match[0]);
        $sql = 'SELECT EXISTS(SELECT 1 FROM poller_output LIMIT 1)';
        $statement = $database->query($sql);
        expect($statement)->toBeInstanceOf(\PDOStatement::class);
        $expected = $statement->fetchColumn();
        expect([0, '0'])->toContain($expected)
            ->and($statement->closeCursor())->toBeTrue();
        $fault = new Fixtures\ConsoleSelectionFaultPdo($database, $stage);
        $read = new \ReflectionMethod(ConsoleInstallation::class, 'value');
        $actual = $read->invoke(null, $fault, $sql);
        expect($actual)->toBe($stage === 'none' ? $expected : false)
            ->and($fault->events)->toBe($events, 'The intended production PDO guard must be reached.');
    } finally {
        if ($created) $database->exec('DROP DATABASE `' . $schema . '`');
    }
})->with('read failures');
