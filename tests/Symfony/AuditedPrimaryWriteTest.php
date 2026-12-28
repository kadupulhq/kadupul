<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AuditedPrimaryWrite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;

beforeEach(function (): void {
    $this->events = [];
    $this->checkedInTransaction = [];
    $this->revoked = false;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE widget (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
});

test('a committed write is audited as succeeded with the store nouns', function (): void {
    $id = write()->run(7, 'create', 'new', function (): int {
        $this->database->insert('widget', ['name' => 'one']);

        return (int) $this->database->lastInsertId();
    });

    expect($id)->toBe(1)
        ->and($this->checkedInTransaction)->toBe([true], 'the actor is rechecked inside the transaction')
        ->and($this->database->isTransactionActive())->toBeFalse()
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM widget'))->toBe(1)
        ->and(audited())->toBe([[7, 'test.widget.create', 'widget', 'new', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]]);
});

test('a failed operation rolls back and keeps its error', function (): void {
    $failure = new \InvalidArgumentException('Widget is in use.');
    expect(fn() => write()->run(7, 'delete', '3', function () use ($failure): void {
        $this->database->insert('widget', ['name' => 'partial']);

        throw $failure;
    }))->toThrow(function (\InvalidArgumentException $error) use (&$failure): void {
        expect($error)->toBe($failure);
    }, message: 'The failed operation was reported as written.');

    expect($this->database->isTransactionActive())->toBeFalse()
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM widget'))->toBe(0)
        ->and(audited())->toBe([[7, 'test.widget.delete', 'widget', '3', AuditEvent::ALLOWED, AuditEvent::FAILED]]);
});

test('a revoked actor is denied before the operation runs', function (): void {
    $this->revoked = true;
    $ran = false;
    try {
        write()->run(7, 'edit', '1', function () use (&$ran): void {
            $ran = true;
        });
        $this->fail('A revoked actor was allowed to write.');
    } catch (\DomainException) {
    }

    expect($ran)->toBeFalse()
        ->and($this->database->isTransactionActive())->toBeFalse()
        ->and(audited())->toBe([[7, 'test.widget.edit', 'widget', '1', AuditEvent::DENIED, AuditEvent::DENIED]]);
});

test('a write inside a caller transaction is refused', function (): void {
    $this->database->beginTransaction();
    try {
        write()->run(7, 'edit', '1', static fn(): null => null);
        $this->fail('A write joined a transaction it does not own.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Widget writes require their own transaction.');
    } finally {
        $this->database->rollBack();
    }

    expect($this->checkedInTransaction)->toBe([])
        ->and(audited())->toBe([[7, 'test.widget.edit', 'widget', '1', AuditEvent::DENIED, AuditEvent::DENIED]]);
});

test('an audit failure cannot change a committed result', function (): void {
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willThrowException(new \RuntimeException('audit table full'));
    $write = new AuditedPrimaryWrite($this->database, $audit, configuration(1), static function (): void {}, ['widget'], 'Widget', 'Widgets', 'test.widget', 'widget');

    expect($write->run(7, 'create', 'new', static fn(): string => 'kept'))->toBe('kept');
});

test('mysql writes run only on the primary collector', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
    $database->expects($this->never())->method('beginTransaction');
    $database->expects($this->never())->method('fetchNumeric');

    assertPrepareRefuses(new AuditedPrimaryWrite($database, audit(), configuration(2), static function (): void {}, ['widget'], 'Widget', 'Widgets', 'test.widget', 'widget'), 'Widgets must be changed on the primary collector.');
});

dataset('non transactional definitions', function (): iterable {
    yield 'missing' => [false];
    yield 'MyISAM' => [['widget', "CREATE TABLE `widget` (\n  `id` int\n) ENGINE=MyISAM"]];
    yield 'engine only in a comment' => [['widget', "CREATE TEMPORARY TABLE `widget` (\n  `id` int COMMENT ') ENGINE=InnoDB'\n) ENGINE=MEMORY"]];
});

test('mysql writes require innodb participants', function (array|false $definition): void {
    $database = $this->createMock(Connection::class);
    $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
    $database->method('quoteSingleIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
    $database->method('fetchNumeric')->willReturn($definition);
    $database->expects($this->never())->method('executeStatement');

    assertPrepareRefuses(new AuditedPrimaryWrite($database, audit(), configuration(1), static function (): void {}, ['widget'], 'Widget', 'Widgets', 'test.widget', 'widget'), 'Widget writes require transactional tables.');
})->with('non transactional definitions');

test('mysql checks every participant then the store check then the isolation', function (): void {
    $steps = [];
    $database = $this->createMock(Connection::class);
    $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
    $database->method('quoteSingleIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
    $database->method('fetchNumeric')->willReturnCallback(static function (string $sql) use (&$steps): array {
        $steps[] = $sql;

        return ['t', "CREATE TABLE `t` (\n  `id` int\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"];
    });
    $database->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$steps): int {
        $steps[] = $sql;

        return 0;
    });
    $write = new AuditedPrimaryWrite($database, audit(), configuration(1), static function (): void {}, ['widget', 'settings'], 'Widget', 'Widgets', 'test.widget', 'widget', static function () use (&$steps): void {
        $steps[] = 'store check';
    });

    $write->prepare();

    expect($steps)->toBe(['SHOW CREATE TABLE `widget`', 'SHOW CREATE TABLE `settings`', 'store check', 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ']);
});

dataset('refused selections', function (): iterable {
    yield 'empty' => [[], [], 'invalid'];
    yield 'too many' => [[1, 2, 3, 4], [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd'], 'invalid'];
    yield 'unsorted' => [[2, 1], [1 => 'a', 2 => 'b'], 'invalid'];
    yield 'repeated' => [[1, 1], [1 => 'a'], 'invalid'];
    yield 'zero' => [[0], [0 => 'a'], 'invalid'];
    yield 'above the column' => [[100], [100 => 'a'], 'invalid'];
    yield 'not a list' => [[1 => 1], [1 => 'a'], 'invalid'];
    yield 'missing revision' => [[1, 2], [1 => 'a'], 'stale'];
    yield 'extra revision' => [[1], [1 => 'a', 2 => 'b'], 'stale'];
    yield 'revision not text' => [[1], [1 => 5], 'stale'];
});

test('a selection must be sorted unique bounded and match its revisions', function (array $ids, array $revisions, string $message): void {
    $this->expectExceptionObject(new \InvalidArgumentException($message));

    AuditedPrimaryWrite::assertSelection($ids, $revisions, 3, 99, 'invalid', 'stale');
})->with('refused selections');

test('a valid selection is accepted', function (): void {
    AuditedPrimaryWrite::assertSelection([1, 5, 99], [99 => 'c', 1 => 'a', 5 => 'b'], 3, 99, 'invalid', 'stale');

    $this->addToAssertionCount(1);
});

function assertPrepareRefuses(AuditedPrimaryWrite $write, string $message): void
{
    expect(fn() => $write->prepare())->toThrow(function (\RuntimeException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'The write was prepared.');
}

function write(): AuditedPrimaryWrite
{
    return new AuditedPrimaryWrite(test()->database, audit(), configuration(1), function (int $actorId): void {
        expect($actorId)->toBe(7);
        test()->checkedInTransaction = [...test()->checkedInTransaction, test()->database->isTransactionActive()];
        if (test()->revoked) {
            throw new \DomainException('revoked');
        }
    }, ['widget'], 'Widget', 'Widgets', 'test.widget', 'widget');
}

function audit(): AuditTrail
{
    $audit = test()->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return $audit;
}

function configuration(int $collector): LegacyConfiguration
{
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => $collector]);

    return $configuration;
}

/** @return list<array{0: ?int, 1: string, 2: string, 3: string, 4: string, 5: string}> */
function audited(): array
{
    return array_map(static fn(AuditEvent $event): array => [$event->actorId, $event->action, $event->targetType, $event->targetId, $event->decision, $event->outcome], test()->events);
}
