<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RowCacheSchedule;

use Kadupul\IdentityAccess\Application\Command\CleanInvalidatedRowCache;
use Kadupul\IdentityAccess\Application\Port\InvalidatedRowCache;
use Kadupul\IdentityAccess\Domain\RowCacheInvalidation;
use Kadupul\IdentityAccess\Infrastructure\Legacy\InstallationRowCache;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheCleanup;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheCleanupHandler;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheSchedule;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheState;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-schedule-' . bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

function provider(?string $enabled = '1'): RowCacheSchedule
{
    $config = test()->createMock(LegacyConfiguration::class);
    $config->expects($enabled === '1' ? test()->once() : test()->never())->method('values')->willReturn([]);

    return new RowCacheSchedule($config, new RowCacheState(test()->directory), $enabled);
}

test('disabled schedule does not read installation or create state', function (): void {
    foreach ([null, '', '0', 'true'] as $disabled) {
        expect(provider($disabled)->getSchedule()->getRecurringMessages())->toBe([]);
    }
    expect($this->directory)->not->toBeDirectory();
});

test('remote or invalid installation cannot schedule', function (): void {
    $config = $this->createMock(LegacyConfiguration::class);
    $config->method('values')->willThrowException(new \RuntimeException('Primary installation required.'));
    $this->expectException(\RuntimeException::class);
    (new RowCacheSchedule($config, new RowCacheState($this->directory), '1'))->getSchedule();
});

test('restart skips backlog and lock excludes second worker', function (): void {
    $clock = new MockClock('2026-09-21 00:00:00 UTC');
    $first = provider();
    $generator = new MessageGenerator($first, 'row_cache', $clock);
    expect(iterator_to_array($generator->getMessages(), false))->toBe([]);
    $clock->sleep(301);
    expect(iterator_to_array($generator->getMessages(), false))->toHaveCount(1);
    $second = provider();
    $replacement = new MessageGenerator($second, 'row_cache', $clock);
    $clock->sleep(1801);
    expect(iterator_to_array($replacement->getMessages(), false))->toBe([]);
    $first->getSchedule()->getLock()->release();
    // The worker that takes over the lock runs only the last tick missed
    // during the gap (00:35), then the next tick of the schedule (00:40).
    $messages = iterator_to_array($replacement->getMessages(), false);
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toBeInstanceOf(RowCacheCleanup::class)
        ->and(iterator_to_array($replacement->getMessages(), false))->toBe([]);
    $clock->sleep(297);
    expect(iterator_to_array($replacement->getMessages(), false))->toBe([]);
    $clock->sleep(1);
    expect(iterator_to_array($replacement->getMessages(), false))->toHaveCount(1);
    $clock->sleep(1801);
    expect(iterator_to_array($replacement->getMessages(), false))->toHaveCount(1);
    $second->getSchedule()->getLock()->release();
});

test('unwritable checkpoint stops the worker', function (): void {
    $clock = new MockClock('2026-09-21 00:00:00 UTC');
    $provider = provider();
    $generator = new MessageGenerator($provider, 'row_cache', $clock);
    expect(iterator_to_array($generator->getMessages(), false))->toBe([]);
    // A regular file where the cache namespace directory was makes every
    // checkpoint write fail, whatever the user's privileges.
    $namespace = $this->directory . '/row-cache';
    expect($namespace)->toBeDirectory();
    (new Filesystem())->remove($namespace);
    touch($namespace);
    $clock->sleep(301);
    try {
        $this->expectException(\Symfony\Component\Scheduler\Exception\RuntimeException::class);
        $this->expectExceptionMessage('scheduler checkpoint, the cache backend may be unavailable');
        iterator_to_array($generator->getMessages(), false);
    } finally {
        $provider->getSchedule()->getLock()->release();
    }
});

function database(): DatabaseConnection
{
    $pdo = \PDO::connect('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->createFunction('FROM_UNIXTIME', static fn(string $time): int => (int) $time);
    $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $pdo->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, class TEXT, hash TEXT, time INTEGER, PRIMARY KEY (user_id, class, hash))');

    return new class ($pdo) implements DatabaseConnection {
        public function __construct(private readonly \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };
}

test('cleanup is bounded idempotent and preserves fresh and other classes', function (): void {
    $db = database();
    $pdo = $db->get();
    $pdo->exec("INSERT INTO settings VALUES ('time_last_change_graph', '100'), ('time_last_changeXgraph', '999')");
    $insert = $pdo->prepare('INSERT INTO user_auth_row_cache VALUES (?, ?, ?, ?)');
    for ($i = 0; $i < 1001; ++$i) {
        $insert->execute([$i, 'graph', 'stale', 99]);
    }
    $insert->execute([1, 'graph', 'boundary', 100]);
    $insert->execute([1, 'graph', 'fresh', 101]);
    $insert->execute([1, 'device', 'other', 1]);
    $storage = new InstallationRowCache($db);
    expect($storage->count(new RowCacheInvalidation('graph', 100)))->toBe(1001);
    $clean = new CleanInvalidatedRowCache($storage);
    expect($clean())->toBe(1000)
        ->and($clean())->toBe(1)
        ->and($clean())->toBe(0)
        ->and($storage->count(new RowCacheInvalidation('graph', 100)))->toBe(0)
        ->and($pdo->query('SELECT hash FROM user_auth_row_cache ORDER BY hash')->fetchAll(\PDO::FETCH_COLUMN))->toBe(['boundary', 'fresh', 'other']);
});

test('concurrent refresh survives selected batch', function (): void {
    $db = database();
    $pdo = $db->get();
    $pdo->exec("INSERT INTO settings VALUES ('time_last_change_graph', '100')");
    $pdo->exec("INSERT INTO user_auth_row_cache VALUES (1, 'graph', 'stale', 99)");
    $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RefreshingRowCacheStatement::class, [$pdo]]);
    expect((new CleanInvalidatedRowCache(new InstallationRowCache($db)))())->toBe(0)
        ->and((int) $pdo->query('SELECT time FROM user_auth_row_cache')->fetchColumn())->toBe(100);
});

test('malformed cutoff cannot delete rows', function (): void {
    $db = database();
    $db->get()->exec("INSERT INTO settings VALUES ('time_last_change_graph', 'not-a-timestamp')");
    $this->expectException(\RuntimeException::class);
    (new CleanInvalidatedRowCache(new InstallationRowCache($db)))();
});

test('malformed later cutoff cannot partially clean earlier classes', function (): void {
    $db = database();
    $pdo = $db->get();
    $pdo->exec("INSERT INTO settings VALUES ('time_last_change_graph', '100'), ('time_last_change_zebra', 'invalid')");
    $pdo->exec("INSERT INTO user_auth_row_cache VALUES (1, 'graph', 'stale', 99)");
    try {
        (new CleanInvalidatedRowCache(new InstallationRowCache($db)))();
        $this->fail('Expected invalid cutoff rejection');
    } catch (\RuntimeException) {
        expect((int) $pdo->query('SELECT COUNT(*) FROM user_auth_row_cache')->fetchColumn())->toBe(1);
    }
});

test('invalid domain cutoff is rejected', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new RowCacheInvalidation('graph', -1);
});

test('disabled handler cannot delete rows', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cache->expects($this->never())->method('invalidations');
    $this->expectException(\RuntimeException::class);
    (new RowCacheCleanupHandler(new CleanInvalidatedRowCache($cache), null))(new RowCacheCleanup());
});

test('framework registers scheduler transport', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        expect($kernel->getContainer()->get('test.service_container')->get('messenger.transport.scheduler_row_cache'))->toBeInstanceOf(\Symfony\Component\Scheduler\Messenger\SchedulerTransport::class);
    } finally {
        $kernel->shutdown();
    }
});

test('symfony messenger dispatches to application handler', function (): void {
    $_SERVER['KADUPUL_ROW_CACHE_SCHEDULER'] = '1';
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $cache = $this->createMock(InvalidatedRowCache::class);
        $invalidation = new RowCacheInvalidation('graph', 100);
        $cache->expects($this->once())->method('invalidations')->willReturn([$invalidation]);
        $cache->expects($this->once())->method('remove')->with($invalidation)->willReturn(1);
        $container->set(InvalidatedRowCache::class, $cache);
        $container->get(MessageBusInterface::class)->dispatch(new RowCacheCleanup());
    } finally {
        $kernel->shutdown();
        unset($_SERVER['KADUPUL_ROW_CACHE_SCHEDULER']);
    }
});

/** Simulate a second writer refreshing a candidate after the select finishes. */
final class RefreshingRowCacheStatement extends \PDOStatement
{
    protected function __construct(private readonly \PDO $pdo) {}

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if (str_starts_with($this->queryString, 'SELECT user_id, hash')) {
            $this->pdo->exec("UPDATE user_auth_row_cache SET time = 100 WHERE hash = 'stale'");
        }

        return $rows;
    }
}
