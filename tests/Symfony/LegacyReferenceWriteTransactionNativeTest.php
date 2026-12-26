<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyReferenceWriteTransactionNative;

use Kadupul\Platform\Infrastructure\Legacy\LegacyReferenceWriteTransaction;

require_once dirname(__DIR__, 2) . '/lib/reference_write.php';
require_once dirname(__DIR__, 2) . '/src/Platform/Contract/ReferenceWriteTransactionRunner.php';
require_once dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php';

beforeEach(function (): void {
    $this->created = false;
    $this->previousGlobals = [];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('An explicitly configured disposable MySQL/MariaDB server is required.');
    }
    $this->database = new \PDO(
        $dsn,
        getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'),
        getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $this->schema = 'kadupul_reference_unit_' . bin2hex(random_bytes(8));
    foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default', 'config'] as $key) {
        $this->previousGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
    }
    try {
        if ($this->database->exec("CREATE DATABASE `{$this->schema}`") === false) {
            throw new \RuntimeException('Native fixture schema creation could not be confirmed.');
        }
        $this->created = true;
        if ($this->database->exec("USE `{$this->schema}`") === false
            || $this->database->exec('CREATE TABLE reference_rows (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB') === false) {
            throw new \RuntimeException('Native fixture setup could not be confirmed.');
        }
        $GLOBALS['database_hostname'] = 'owned-native';
        $GLOBALS['database_port'] = 0;
        $GLOBALS['database_default'] = $this->schema;
        $GLOBALS['database_sessions'] = ['owned-native:0:' . $this->schema => $this->database];
        $GLOBALS['config'] = ['poller_id' => 2];
    } catch (\Throwable $error) {
        try {
            cleanupOwnedSchema();
        } catch (\Throwable) {
            throw new \RuntimeException('Native fixture setup and cleanup could not be confirmed.', 0, $error);
        } finally {
            restoreGlobals();
        }
        throw $error;
    }
});

afterEach(function (): void {
    try {
        cleanupOwnedSchema();
    } finally {
        restoreGlobals();
    }
});

function cleanupOwnedSchema(): void
{
    if (!isset(test()->database)) {
        return;
    }
    $rollbackError = null;
    try {
        if (test()->database->inTransaction()
            && (!test()->database->rollBack() || test()->database->inTransaction())) {
            throw new \RuntimeException('Native fixture rollback could not be confirmed.');
        }
    } catch (\Throwable $error) {
        $rollbackError = $error;
    }
    if (test()->created) {
        if (test()->database->exec("DROP DATABASE `{test()->schema}`") === false
            || test()->database->errorCode() !== '00000') {
            throw new \RuntimeException('Native fixture cleanup could not be confirmed.', 0, $rollbackError);
        }
        test()->created = false;
    }
    if ($rollbackError !== null) {
        throw $rollbackError;
    }
}

function restoreGlobals(): void
{
    foreach (test()->previousGlobals as $key => [$existed, $value]) {
        if ($existed) {
            $GLOBALS[$key] = $value;
        } else {
            unset($GLOBALS[$key]);
        }
    }
}

test('owned commit false rollback silent failure and unchanged write', function (): void {
    expect(\reference_write_atomic(fn() => $this->database->exec('INSERT INTO reference_rows VALUES (1,10)') !== false, ['reference_rows']))->toBeTrue()
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10)
        ->and($GLOBALS['config']['poller_id'])->toBe(2);
    $failure = function (): bool {
        $this->database->exec('UPDATE reference_rows SET value=20 WHERE id=1');
        return false;
    };
    expect(\reference_write_atomic($failure, ['reference_rows']))->toBeFalse()
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10);
    $this->database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    expect(\reference_write_atomic(function (): bool {
        $this->database->exec('UPDATE reference_rows SET value=30 WHERE id=1');
        return $this->database->exec('INSERT INTO reference_rows VALUES (1,40)') !== false;
    }, ['reference_rows']))->toBeFalse()
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10)
        ->and(\reference_write_atomic(fn() => $this->database->exec('UPDATE reference_rows SET value=10 WHERE id=1') !== false, ['reference_rows']))->toBeTrue();
});

test('savepoints preserve caller work and caller controls commit', function (): void {
    $this->database->exec('INSERT INTO reference_rows VALUES (1,10)');
    expect($this->database->beginTransaction())->toBeTrue();
    $this->database->exec('INSERT INTO reference_rows VALUES (2,70)');
    expect(\reference_write_atomic(function (): bool {
        $this->database->exec('UPDATE reference_rows SET value=20 WHERE id=1');
        return false;
    }, ['reference_rows']))->toBeFalse()
        ->and($this->database->inTransaction())->toBeTrue()
        ->and(value())->toBe(10)
        ->and(value(2))->toBe(70)
        ->and(\reference_write_atomic(function (): void {
            $this->database->exec('UPDATE reference_rows SET value=30 WHERE id=1');
            $this->database->exec('INSERT INTO reference_rows VALUES (1,40)');
        }, ['reference_rows']))->toBeFalse()
        ->and($this->database->inTransaction())->toBeTrue()
        ->and(value())->toBe(10)
        ->and(value(2))->toBe(70);
    expect(\reference_write_atomic(fn() => $this->database->exec('UPDATE reference_rows SET value=50 WHERE id=1') !== false, ['reference_rows']))->toBeTrue()
        ->and($this->database->inTransaction())->toBeTrue()
        ->and(value())->toBe(50)
        ->and($this->database->rollBack())->toBeTrue()
        ->and(value())->toBe(10)
        ->and((int) $this->database->query('SELECT COUNT(*) FROM reference_rows WHERE id=2')->fetchColumn())->toBe(0);
});

test('original native exception is preserved after owned rollback', function (): void {
    $this->database->exec('INSERT INTO reference_rows VALUES (1,10)');
    $original = null;
    try {
        (new LegacyReferenceWriteTransaction($this->database))->run(function () use (&$original): void {
            $this->database->exec('UPDATE reference_rows SET value=20 WHERE id=1');
            try {
                $this->database->exec('INSERT INTO reference_rows VALUES (1,30)');
            } catch (\PDOException $error) {
                $original = $error;
                throw $error;
            }
        }, ['reference_rows']);
        $this->fail('The native duplicate-key failure must propagate.');
    } catch (\PDOException $error) {
        expect($error)->toBe($original)
            ->and($error->errorInfo[0])->toBe('23000')
            ->and($error->errorInfo[1])->toBe(1062);
    }
    expect($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10);
});

test('unsafe participants fail before callback and preserve caller', function (): void {
    $this->database->exec("CREATE TABLE misleading_rows (id INT) ENGINE=MyISAM COMMENT='ENGINE=InnoDB'");
    $this->database->exec('CREATE VIEW reference_view AS SELECT * FROM reference_rows');
    foreach (['misleading_rows', 'reference_view', 'missing_rows', 'reference_rows;DROP'] as $participant) {
        expect($this->database->beginTransaction())->toBeTrue();
        $this->database->exec('INSERT INTO reference_rows VALUES (2,70)');
        $called = false;
        expect(\reference_write_atomic(static function () use (&$called): bool {
            $called = true;
            return true;
        }, ['reference_rows', $participant]))->toBeFalse()
            ->and($called)->toBeFalse()
            ->and($this->database->inTransaction())->toBeTrue()
            ->and(value(2))->toBe(70)
            ->and($this->database->rollBack())->toBeTrue();
    }
    $this->database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $called = false;
    expect(\reference_write_atomic(static function () use (&$called): bool {
        $called = true;
        return true;
    }, ['missing_rows']))->toBeFalse()
        ->and($called)->toBeFalse()
        ->and($this->database->inTransaction())->toBeFalse();
});

test('temporary participants and missing selected pdo fail closed', function (): void {
    foreach (['InnoDB', 'MyISAM'] as $engine) {
        $this->database->exec("CREATE TEMPORARY TABLE reference_rows (id INT) ENGINE=$engine");
        $called = false;
        expect(\reference_write_atomic(static function () use (&$called): bool {
            $called = true;
            return true;
        }, ['reference_rows']))->toBeFalse()
            ->and($called)->toBeFalse()
            ->and($this->database->inTransaction())->toBeFalse();
        $this->database->exec('DROP TEMPORARY TABLE reference_rows');
    }
    $this->database->exec("ALTER TABLE reference_rows COMMENT='ENGINE=MyISAM'");
    expect(\reference_write_atomic(fn() => $this->database->exec('INSERT INTO reference_rows VALUES (1,10)') !== false, ['reference_rows']))->toBeTrue();
    $GLOBALS['database_sessions'] = [];
    $called = false;
    expect(\reference_write_atomic(static function () use (&$called): bool {
        $called = true;
        return true;
    }, ['reference_rows']))->toBeFalse()
        ->and($called)->toBeFalse();
});

test('runner uses selected pdo and preserves caller ownership', function (): void {
    $runner = new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner();
    expect($runner)->toBeInstanceOf(\Kadupul\Platform\Contract\ReferenceWriteTransactionRunner::class);
    // An unrelated global connection must not replace the selected PDO.
    $GLOBALS['database_sessions'] = ['owned-native:0:' . $this->schema => new \PDO('sqlite::memory:')];
    expect($runner->run($this->database, function (): array {
        expect($this->database->inTransaction())->toBeTrue()
            ->and($this->database->exec('INSERT INTO reference_rows VALUES (1,10)'))->toBe(1);
        return ['committed' => true];
    }, ['reference_rows']))->toBe(['committed' => true])
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10)
        ->and($this->database->beginTransaction())->toBeTrue();
    $this->database->exec('INSERT INTO reference_rows VALUES (2,70)');
    $original = new \RuntimeException('Selected native operation refused');
    $observed = null;
    try {
        $runner->run($this->database, function () use ($original): void {
            $this->database->exec('UPDATE reference_rows SET value=20 WHERE id=1');
            throw $original;
        }, ['reference_rows']);
    } catch (\Throwable $failure) {
        $observed = $failure;
    }
    expect($observed)->toBe($original)
        ->and($this->database->inTransaction())->toBeTrue()
        ->and(value())->toBe(10)
        ->and(value(2))->toBe(70)
        ->and($runner->run($this->database, fn(): int => $this->database->exec('UPDATE reference_rows SET value=50 WHERE id=1'), ['reference_rows']))->toBe(1)
        ->and($this->database->inTransaction())->toBeTrue()
        ->and(value())->toBe(50)
        ->and($this->database->rollBack())->toBeTrue();
    expect(value())->toBe(10)
        ->and((int) $this->database->query('SELECT COUNT(*) FROM reference_rows WHERE id=2')->fetchColumn())->toBe(0);
});

test('runner preserves false refusal and native exception', function (): void {
    $runner = new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner();
    $this->database->exec('INSERT INTO reference_rows VALUES (1,10)');
    $observed = null;
    try {
        $runner->run($this->database, function (): bool {
            $this->database->exec('UPDATE reference_rows SET value=20 WHERE id=1');
            return false;
        }, ['reference_rows']);
    } catch (\RuntimeException $failure) {
        $observed = $failure;
    }
    expect($observed)->toBeInstanceOf(\RuntimeException::class)
        ->and($observed->getMessage())->toBe('A reference write could not be confirmed.')
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10);
    $original = $observed = null;
    try {
        $runner->run($this->database, function () use (&$original): void {
            $this->database->exec('UPDATE reference_rows SET value=30 WHERE id=1');
            try {
                $this->database->exec('INSERT INTO reference_rows VALUES (1,40)');
            } catch (\PDOException $failure) {
                $original = $failure;
                throw $failure;
            }
        }, ['reference_rows']);
    } catch (\PDOException $failure) {
        $observed = $failure;
    }
    expect($observed)->toBeInstanceOf(\PDOException::class)
        ->toBe($original)
        ->and($observed->errorInfo[0])->toBe('23000')
        ->and($observed->errorInfo[1])->toBe(1062)
        ->and($this->database->inTransaction())->toBeFalse()
        ->and(value())->toBe(10);
});

function value(int $id = 1): int
{
    return (int) test()->database->query("SELECT value FROM reference_rows WHERE id=$id")->fetchColumn();
}
