<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateGraphStatement;

beforeEach(function (): void {
    $this->previous = [];
    require_once dirname(__DIR__, 2) . '/lib/api_aggregate.php';
    foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default'] as $name) {
        $this->previous[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
    }
    $GLOBALS['database_hostname'] = 'aggregate-unit';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'aggregate-unit';
});

afterEach(function (): void {
    foreach ($this->previous as $name => [$present, $value]) {
        if ($present) {
            $GLOBALS[$name] = $value;
        } else {
            unset($GLOBALS[$name]);
        }
    }
});

function select(\PDO $database): void
{
    $GLOBALS['database_sessions'] = ['aggregate-unit:0:aggregate-unit' => $database];
}

dataset('native identifier modes', function (): iterable {
    yield 'case-sensitive native identifiers' => [0, false];
    yield 'lowercase native identifiers' => [1, true];
    yield 'case-preserving native identifiers' => ['2', true];
    yield 'unknown native policy' => [null, false];
    yield 'unsupported native policy' => [3, false];
});

test('configured identifier casing requires confirmed native policy', function (mixed $mode, bool $expected): void {
    $statement = $this->createMock(\PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturn('00000');
    $statement->method('fetchColumn')->willReturn($mode);
    $statement->method('closeCursor')->willReturn(true);
    $database = $this->createMock(\PDO::class);
    $database->expects($this->once())->method('prepare')->with('SELECT @@lower_case_table_names')->willReturn($statement);
    expect(\aggregate_graph_selected_schema_matches($database, 'AGGREGATE-UNIT'))->toBe($expected);
})->with('native identifier modes');

test('real silent prepare and execute failures never become successful writes', function (): void {
    $database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $database->exec('CREATE TABLE sentinel (id INTEGER PRIMARY KEY)');
    $database->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON sentinel BEGIN SELECT RAISE(ABORT,'actual SQL refusal'); END");
    select($database);
    foreach (['INSERT INTO missing_table VALUES (1)', 'INSERT INTO sentinel VALUES (1)'] as $sql) {
        expect(fn() => \aggregate_graph_execute($sql))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('could not be confirmed');
        }, message: 'A real failed write was accepted.');
    }
    expect((int) $database->query('SELECT COUNT(*) FROM sentinel')->fetchColumn())->toBe(0);
});

test('actual empty null and scalar reads keep their distinct results', function (): void {
    $database = new \PDO('sqlite::memory:');
    select($database);
    expect(\aggregate_graph_fetch_rows('SELECT 1 WHERE 0'))->toBe([])
        ->and(\aggregate_graph_fetch_row('SELECT 1 WHERE 0'))->toBe([])
        ->and(\aggregate_graph_fetch_value('SELECT 1 WHERE 0'))->toBeFalse()
        ->and(\aggregate_graph_fetch_value('SELECT NULL'))->toBeNull()
        ->and(\aggregate_graph_fetch_value('SELECT 7'))->toBe(7);
});

dataset('unconfirmed states', function (): iterable {
    yield 'missing state' => [null];
    yield 'late error' => ['HY000'];
});

test('positive execute requires confirmed statement state', function (?string $state): void {
    $statement = $this->createMock(\PDOStatement::class);
    $statement->expects($this->once())->method('execute')->with([7])->willReturn(true);
    $statement->method('errorCode')->willReturn($state);
    $statement->expects($this->never())->method('fetchAll');
    $database = $this->createMock(\PDO::class);
    $database->expects($this->once())->method('prepare')->with('SELECT ?')->willReturn($statement);
    select($database);
    $this->expectException(\RuntimeException::class);
    \aggregate_graph_fetch_rows('SELECT ?', [7]);
})->with('unconfirmed states');

test('fetch failure survives an independent thrown close failure', function (): void {
    $original = new \RuntimeException('original fetch failure');
    $cleanup = new \RuntimeException('independent close failure');
    $statement = $this->createMock(\PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturn('00000');
    $statement->expects($this->once())->method('fetchAll')->willThrowException($original);
    $statement->expects($this->once())->method('closeCursor')->willThrowException($cleanup);
    $database = $this->createMock(\PDO::class);
    $database->method('prepare')->willReturn($statement);
    select($database);
    expect(fn() => \aggregate_graph_fetch_rows('SELECT 1'))->toThrow(function (\RuntimeException $error) use (&$original): void {
        expect($error->getMessage())->toContain('read close could not be confirmed')
            ->and($error->getPrevious())->toBe($original);
    }, message: 'Unconfirmed fetch/cleanup was accepted.');
});

test('real silent failed reads cannot become an empty member list', function (): void {
    $database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    select($database);
    $this->expectException(\RuntimeException::class);
    \aggregate_graph_fetch_rows('SELECT * FROM missing_members');
});

test('unsupported driver never runs the mutation callback', function (): void {
    $database = new \PDO('sqlite::memory:');
    select($database);
    $called = false;
    expect(\aggregate_graph_mutation(static function () use (&$called): bool {
        $called = true;
        return true;
    }))->toBeFalse()
        ->and($called)->toBeFalse();
});

test('positive read with late sql error never returns its rows', function (): void {
    $statement = $this->createMock(\PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturnOnConsecutiveCalls('00000', 'HY000', '00000');
    $statement->method('fetchAll')->willReturn([['id' => 7]]);
    $statement->method('closeCursor')->willReturn(true);
    $database = $this->createMock(\PDO::class);
    $database->method('prepare')->willReturn($statement);
    select($database);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('read could not be confirmed');
    \aggregate_graph_fetch_rows('SELECT id FROM fixture');
});
