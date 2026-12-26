<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace PollerReindexBufferDatabase;

use PDO;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 2) . '/lib/reference_write.php';
$source = file_get_contents(dirname(__DIR__, 2) . '/lib/poller.php');
if ($source === false) {
    throw new \RuntimeException('Cannot read production reindex buffer helper.');
}
eval('namespace ' . __NAMESPACE__ . '; use RuntimeException;' . \test_php_function_source($source, 'poller_update_poller_reindex_from_buffer'));
function db_execute_prepared(string $sql, array $parameters = []): bool
{
    $state = &$GLOBALS['reindex_buffer_test'];
    $kind = strtolower(strtok($sql, ' '));
    $state['calls'][] = $kind;
    if ($kind === 'insert') {
        $state['inserts']++;
    }
    if ($state['failure'] === $kind || ($state['failure'] === 'late-insert' && $kind === 'insert' && $state['inserts'] === 2)) {
        // Return an actual silent PDO failure, as the legacy database adapter does.
        $sql = 'SELECT * FROM owned_missing_reindex_fixture';
        $parameters = [];
    }
    $query = $state['database']->prepare($sql);

    return $query !== false && $query->execute($parameters);
}
function db_execute(string $sql): bool
{
    return db_execute_prepared($sql);
}
function poller_push_reindex_only_data_to_main($hostId, $queryId): void
{
    $GLOBALS['reindex_buffer_test']['publications'][] = [$hostId, $queryId];
}

beforeEach(function (): void {
    $this->previousGlobals = [];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('An explicitly configured disposable MySQL/MariaDB server is required.');
    }
    $this->database = new PDO(
        $dsn,
        getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'),
        getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $this->schema = 'kadupul_reindex_' . bin2hex(random_bytes(8));
    $this->database->exec("CREATE DATABASE `{$this->schema}`");
    $this->database->exec("USE `{$this->schema}`");
    foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default', 'reindex_buffer_test'] as $key) {
        $this->previousGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
    }
    try {
        $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($schema)->toBeString()
            ->and(preg_match('/CREATE TABLE poller_reindex \(.*?;\n/s', $schema, $match))->toBe(1);
        $this->database->exec($match[0]);
        $this->database->exec("INSERT INTO poller_reindex VALUES (1,2,0,1,'=','old','old'), (1,3,0,1,'=','other-query','other'), (2,2,0,1,'=','other-host','other')");
        $GLOBALS['database_hostname'] = 'owned-reindex';
        $GLOBALS['database_port'] = 0;
        $GLOBALS['database_default'] = $this->schema;
        $GLOBALS['database_sessions'] = ['owned-reindex:0:' . $this->schema => $this->database];
        $GLOBALS['reindex_buffer_test'] = ['database' => $this->database, 'failure' => '', 'calls' => [], 'inserts' => 0, 'publications' => []];
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    } catch (\Throwable $error) {
        $this->tearDown();
        throw $error;
    }
});

afterEach(function (): void {
    if (isset($this->database, $this->schema)) {
        if ($this->database->inTransaction()) {
            expect($this->database->rollBack())->toBeTrue();
        }
        expect($this->database->exec("DROP DATABASE `{$this->schema}`"))->not->toBeFalse();
    }
    foreach ($this->previousGlobals as $key => [$existed, $value]) {
        if ($existed) {
            $GLOBALS[$key] = $value;
        } else {
            unset($GLOBALS[$key]);
        }
    }
});

/** @return list<array<string, mixed>> */
function rows(): array
{
    $query = test()->database->query('SELECT * FROM poller_reindex ORDER BY host_id, data_query_id, arg1');
    expect($query)->not->toBeFalse();

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** @return list<string> */
function buffer(int $count = 1): array
{
    $buffer = [];
    for ($i = 0; $i < $count; $i++) {
        $buffer[] = "(1,2,1,'='," . test()->database->quote(str_repeat('v', 100)) . ',' . test()->database->quote($i . str_repeat('a', 220)) . ',1)';
    }

    return $buffer;
}

dataset('failures', function (): array {
    return array_combine(['update', 'insert', 'late-insert', 'delete'], array_map(static fn(string $kind): array => [$kind], ['update', 'insert', 'late-insert', 'delete']));
});

test('failed writes retain the previous cache and never publish', function (string $failure): void {
    $before = rows();
    $buffer = buffer($failure === 'late-insert' ? 1000 : 1);
    $original = $buffer;
    $GLOBALS['reindex_buffer_test']['failure'] = $failure;
    $error = null;
    try {
        poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    } catch (\RuntimeException $exception) {
        $error = $exception;
    }
    expect(rows())->toBe($before, $failure . ' must preserve the previous cache')
        ->and($error)->not->toBeNull($failure . ' must report failure')
        ->and($GLOBALS['reindex_buffer_test']['publications'])->toBe([])
        ->and($buffer)->toBe($original)
        ->and($this->database->inTransaction())->toBeFalse()
        ->and($GLOBALS['reindex_buffer_test']['calls'])->toBe($failure === 'late-insert' ? ['update', 'insert', 'insert'] : match ($failure) {
            'update' => ['update'],
            'insert' => ['update', 'insert'],
            default => ['update', 'insert', 'delete'],
        });
})->with('failures');

test('successful replacement is scoped repeatable and can clear explicitly', function (): void {
    $buffer = buffer(1000);
    poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    expect(rows())->toHaveCount(1002)
        ->and($this->database->inTransaction())->toBeFalse()
        ->and($GLOBALS['reindex_buffer_test']['publications'])->toBe([[1, 2]]);
    $before = rows();
    poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    expect(rows())->toBe($before);
    $buffer = [];
    poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    $rows = rows();
    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'assert_value'))->toBe(['other-query', 'other-host']);
});

test('successful replacement leaves commit ownership with the caller', function (): void {
    $before = rows();
    expect($this->database->beginTransaction())->toBeTrue();
    $buffer = buffer();
    poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    expect($this->database->inTransaction())->toBeTrue()
        ->and(rows())->not->toBe($before)
        ->and($this->database->rollBack())->toBeTrue()
        ->and(rows())->toBe($before);
});

test('nontransactional cache is rejected before mutation or publication', function (): void {
    expect($this->database->exec('ALTER TABLE poller_reindex ENGINE=MyISAM'))->not->toBeFalse();
    $before = rows();
    $buffer = buffer();
    $error = null;
    try {
        poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    } catch (\RuntimeException $exception) {
        $error = $exception;
    }
    expect($error)->not->toBeNull()
        ->and(rows())->toBe($before)
        ->and($GLOBALS['reindex_buffer_test']['calls'])->toBe([])
        ->and($GLOBALS['reindex_buffer_test']['publications'])->toBe([]);
});

test('failure preserves caller transaction and earlier work', function (): void {
    expect($this->database->beginTransaction())->toBeTrue()
        ->and($this->database->exec("UPDATE poller_reindex SET assert_value='caller' WHERE host_id=2"))->not->toBeFalse();
    $before = rows();
    $GLOBALS['reindex_buffer_test']['failure'] = 'delete';
    $buffer = buffer();
    $error = null;
    try {
        poller_update_poller_reindex_from_buffer(1, 2, $buffer);
    } catch (\RuntimeException $exception) {
        $error = $exception;
    }
    expect($error)->not->toBeNull()
        ->and(rows())->toBe($before)
        ->and($this->database->inTransaction())->toBeTrue()
        ->and($GLOBALS['reindex_buffer_test']['publications'])->toBe([])
        ->and($this->database->rollBack())->toBeTrue()
        ->and(array_column(rows(), 'assert_value'))->toBe(['old', 'other-query', 'other-host']);
});
