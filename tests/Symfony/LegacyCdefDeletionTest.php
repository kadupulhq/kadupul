<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyCdefDeletion;

use Kadupul\GraphDefinition\Infrastructure\Legacy\LegacyCdefDeletion;

dataset('unconfirmed states', function (): iterable {
    yield 'unestablished' => [null];
    yield 'late error' => ['HY000'];
});

test('true begin requires confirmed sql state before any query', function (?string $state): void {
    $database = $this->createMock(\PDO::class);
    $database->method('inTransaction')->willReturn(false, true);
    $database->expects(test()->atLeastOnce())->method('getAttribute')->with(\PDO::ATTR_DRIVER_NAME)->willReturn('sqlite');
    $database->expects($this->once())->method('beginTransaction')->willReturn(true);
    $database->expects($this->never())->method('prepare');
    $database->expects($this->once())->method('rollBack')->willReturn(true);
    $database->method('errorCode')->willReturn($state, '00000');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('transaction could not be started');
    (new LegacyCdefDeletion($database, 1))->delete([1]);
})->with('unconfirmed states');

test('true rollback requires confirmed sql state before reporting cleanup', function (?string $state): void {
    $database = $this->createMock(\PDO::class);
    $database->method('inTransaction')->willReturn(false, true);
    $database->expects(test()->atLeastOnce())->method('getAttribute')->with(\PDO::ATTR_DRIVER_NAME)->willReturn('sqlite');
    $database->expects($this->once())->method('beginTransaction')->willReturn(true);
    $database->expects($this->once())->method('prepare')->willReturn(false);
    $database->expects($this->once())->method('rollBack')->willReturn(true);
    $database->method('errorCode')->willReturn('00000', $state);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Reload before retrying');
    (new LegacyCdefDeletion($database, 1))->delete([1]);
})->with('unconfirmed states');

test('rollback failure preserves the original operation failure', function (): void {
    $original = new \RuntimeException('original SQL operation failure');
    $cleanup = new \RuntimeException('independent rollback failure');
    $database = $this->createMock(\PDO::class);
    $database->method('inTransaction')->willReturn(false, true);
    $database->expects(test()->atLeastOnce())->method('getAttribute')->with(\PDO::ATTR_DRIVER_NAME)->willReturn('sqlite');
    $database->expects($this->once())->method('beginTransaction')->willReturn(true);
    $database->method('errorCode')->willReturn('00000');
    $database->expects($this->once())->method('prepare')->willThrowException($original);
    $database->expects($this->once())->method('rollBack')->willThrowException($cleanup);
    expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1]))->toThrow(function (\RuntimeException $error) use (&$original): void {
        expect($error->getMessage())->toContain('Reload before retrying')
            ->and($error->getPrevious())->toBe($original);
    }, message: 'Unconfirmed rollback was accepted.');
});

function database(): \PDO
{
    $database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $database->exec('CREATE TABLE cdef (id INTEGER PRIMARY KEY, system INTEGER DEFAULT 0)');
    $database->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, cdef_id INTEGER, type INTEGER, value TEXT)');
    foreach (['graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
        $database->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, cdef_id INTEGER)");
    }
    $database->exec('INSERT INTO cdef (id) VALUES (1),(2),(3)');
    $database->exec("INSERT INTO cdef_items VALUES (1,1,5,'2'),(2,2,1,'1'),(3,3,1,'1')");

    return $database;
}

function snapshot(\PDO $database): array
{
    $snapshot = [];
    foreach (['cdef', 'cdef_items', 'graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
        $snapshot[$table] = $database->query("SELECT * FROM $table ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    }

    return $snapshot;
}

test('deletes only exact selected parents and owned children atomically', function (): void {
    $database = database();
    (new LegacyCdefDeletion($database, 1))->delete(['2', 1]);
    expect(array_column(snapshot($database)['cdef'], 'id'))->toBe([3])
        ->and(array_column(snapshot($database)['cdef_items'], 'id'))->toBe([3])
        ->and($database->inTransaction())->toBeFalse();
});

test('admission runs inside the transaction with the canonical selection and can refuse', function (): void {
    $database = database();
    $seen = [];
    (new LegacyCdefDeletion($database, 1))->delete(['2', 1], function (array $ids) use ($database, &$seen): void {
        $seen = [$ids, $database->inTransaction()];
    });
    expect($seen)->toBe([[1, 2], true])
        ->and(array_column(snapshot($database)['cdef'], 'id'))->toBe([3]);

    $database = database();
    $before = snapshot($database);
    expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 2], static function (): void {
        throw new \InvalidArgumentException('refused by caller');
    }))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('refused by caller');
    }, message: 'A refused admission still deleted.');
    expect(snapshot($database))->toBe($before)
        ->and($database->inTransaction())->toBeFalse();
});

test('incoming owner target and every cache family preserves all rows', function (): void {
    foreach (['cdef_items', 'graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
        $database = database();
        $database->exec($table === 'cdef_items' ? "INSERT INTO cdef_items VALUES (4,3,5,'1')" : "INSERT INTO $table VALUES (4,1)");
        $before = snapshot($database);
        expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 2]))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('still referenced');
        }, message: 'Incoming reference did not refuse deletion.');
        expect(snapshot($database))->toBe($before)
            ->and($database->inTransaction())->toBeFalse();
    }
});

test('real silent sql failure after child mutation rolls back everything', function (): void {
    $database = database();
    $database->exec("CREATE TRIGGER fail_parent BEFORE DELETE ON cdef BEGIN SELECT RAISE(ABORT,'native parent refusal'); END");
    $before = snapshot($database);
    expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 2]))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('SQL could not be confirmed');
    }, message: 'Native failed DELETE was accepted.');
    expect(snapshot($database))->toBe($before)
        ->and($database->inTransaction())->toBeFalse();
});

test('protected and unestablished system flags refuse before child mutation', function (): void {
    foreach ([1, null, 'malformed'] as $system) {
        $database = database();
        $statement = $database->prepare('UPDATE cdef SET system=? WHERE id=1');
        $statement->execute([$system]);
        $before = snapshot($database);
        expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 2]))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('not eligible');
        }, message: 'Protected or unestablished eligibility was accepted.');
        expect(snapshot($database))->toBe($before)
            ->and($database->inTransaction())->toBeFalse();
    }
});

test('stale missing parent is rejected before any mutation', function (): void {
    $database = database();
    $before = snapshot($database);
    expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 9]))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('changed');
    }, message: 'Missing selected parent was ignored.');
    expect(snapshot($database))->toBe($before);
});

test('caller transaction and caller writes are preserved', function (): void {
    $database = database();
    $database->beginTransaction();
    $database->exec('INSERT INTO cdef (id) VALUES (9)');
    $before = snapshot($database);
    expect(fn() => (new LegacyCdefDeletion($database, 1))->delete([1, 2]))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('caller transaction');
    }, message: 'Caller transaction was accepted.');
    expect($database->inTransaction())->toBeTrue()
        ->and(snapshot($database))->toBe($before);
    $database->commit();
    expect(snapshot($database))->toBe($before);
});

test('invalid or ambiguous selections never write', function (): void {
    foreach ([[], [1, 1], ['01'], [true], [1.0], ['1e0'], ['1junk'], [0], [16777216], [7 => 1]] as $selection) {
        $database = database();
        $before = snapshot($database);
        expect(fn() => (new LegacyCdefDeletion($database, 1))->delete($selection))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Invalid CDEF selection.');
        }, message: 'Invalid selection was accepted.');
        expect(snapshot($database))->toBe($before)
            ->and($database->inTransaction())->toBeFalse();
    }
});
