<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyLockRetry;

use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Kadupul\Platform\Infrastructure\Legacy\Dbal\SharedPdoFailure;
use Kadupul\Platform\Infrastructure\Legacy\LegacyLockRetry;

// The retry bounds of db_execute_prepared(): 30 retries after the first
// failure, 200 ms apart. tests/integration/SettingsStorageDatabaseTest proves
// a real lock wait on MariaDB and MySQL.

beforeEach(function (): void {
    $this->pauses = [];
});

test('each lock conflict is retried until the statement succeeds', function (): void {
    foreach ([1213 => DeadlockException::class, 1205 => LockWaitTimeoutException::class, 1020 => DriverException::class] as $code => $class) {
        $this->pauses = [];
        $attempts = 0;
        $value = retry()->run(true, function () use (&$attempts, $code, $class): string {
            if (++$attempts < 3) {
                throw failure($class, $code);
            }

            return 'written';
        });
        expect($value)->toBe('written', (string) $code)
            ->and($attempts)->toBe(3, (string) $code)
            ->and($this->pauses)->toBe([200000, 200000], (string) $code);
    }
});

test('it gives up after thirty retries', function (): void {
    $attempts = 0;
    $failure = failure(DeadlockException::class, 1213);
    try {
        retry()->run(true, function () use (&$attempts, $failure): never {
            ++$attempts;
            throw $failure;
        });
        $this->fail('The last failure must reach the caller.');
    } catch (DeadlockException $exception) {
        expect($exception)->toBe($failure);
    }
    expect($attempts)->toBe(31)
        ->and($this->pauses)->toHaveCount(30);
});

test('nothing is retried when the caller says no', function (): void {
    $attempts = 0;
    try {
        retry()->run(false, function () use (&$attempts): never {
            ++$attempts;
            throw failure(LockWaitTimeoutException::class, 1205);
        });
        $this->fail('The failure must reach the caller.');
    } catch (LockWaitTimeoutException) {
    }
    expect($attempts)->toBe(1)
        ->and($this->pauses)->toBe([]);
});

test('other failures are not retried', function (): void {
    $attempts = 0;
    try {
        retry()->run(true, function () use (&$attempts): never {
            ++$attempts;
            throw failure(TableNotFoundException::class, 1146);
        });
        $this->fail('The failure must reach the caller.');
    } catch (TableNotFoundException) {
    }
    expect($attempts)->toBe(1)
        ->and($this->pauses)->toBe([]);
});

function retry(): LegacyLockRetry
{
    return new LegacyLockRetry(function (int $microseconds): void {
        test()->pauses = [...test()->pauses, $microseconds];
    });
}

/** @param class-string<DriverException> $class */
function failure(string $class, int $code): DriverException
{
    return new $class(new SharedPdoFailure('SQLSTATE[HY000]: error ' . $code, 'HY000', $code), null);
}
