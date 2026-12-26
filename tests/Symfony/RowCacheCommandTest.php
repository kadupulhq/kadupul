<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RowCacheCommand;

use Kadupul\IdentityAccess\Application\Command\CleanInvalidatedRowCache;
use Kadupul\IdentityAccess\Application\Port\InvalidatedRowCache;
use Kadupul\IdentityAccess\Application\Query\InspectInvalidatedRowCache;
use Kadupul\IdentityAccess\Domain\RowCacheInvalidation;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\RowCacheState;
use Kadupul\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-cache-command-' . bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

function command(InvalidatedRowCache $cache): CommandTester
{
    return new CommandTester(new RowCacheCommand(new InspectInvalidatedRowCache($cache), new CleanInvalidatedRowCache($cache), new RowCacheState(test()->directory), null));
}

test('default inspection never deletes or creates worker state', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cutoff = new RowCacheInvalidation('graph', 100);
    $cache->method('invalidations')->willReturn([$cutoff]);
    $cache->expects($this->once())->method('count')->with($cutoff)->willReturn(1001);
    $cache->expects($this->never())->method('remove');
    $tester = command($cache);
    expect($tester->execute(['--json' => true]))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'mode' => 'inspect', 'scheduler_configured' => false, 'deleted' => 0, 'remaining' => 1001, 'classes' => [['class' => 'graph', 'before' => 100, 'rows' => 1001]]])
        ->and($this->directory)->not->toBeDirectory();
});

test('explicit cleanup runs one batch and reports remaining rows', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cutoff = new RowCacheInvalidation('graph', 100);
    $cache->expects($this->exactly(2))->method('invalidations')->willReturn([$cutoff]);
    $cache->expects($this->once())->method('remove')->with($cutoff)->willReturn(1000);
    $cache->expects($this->once())->method('count')->with($cutoff)->willReturn(1);
    $tester = command($cache);
    expect($tester->execute(['--execute' => true, '--json' => true]))->toBe(0);
    $result = json_decode($tester->getDisplay(), true);
    expect($result['mode'])->toBe('cleanup')
        ->and($result['deleted'])->toBe(1000)
        ->and($result['remaining'])->toBe(1);
    $lock = (new RowCacheState($this->directory))->lock();
    expect($lock->acquire())->toBeTrue();
    $lock->release();
});

test('worker ownership blocks manual cleanup before database access', function (): void {
    $lock = (new RowCacheState($this->directory))->lock();
    expect($lock->acquire())->toBeTrue();
    try {
        $cache = $this->createMock(InvalidatedRowCache::class);
        $cache->expects($this->never())->method('invalidations');
        $cache->expects($this->never())->method('remove');
        $tester = command($cache);
        expect($tester->execute(['--execute' => true, '--json' => true]))->toBe(1)
            ->and(json_decode($tester->getDisplay(), true)['status'])->toBe('busy');
    } finally {
        $lock->release();
    }
});

test('partial failure is sanitized and releases ownership', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cache->method('invalidations')->willReturn([new RowCacheInvalidation('graph', 100), new RowCacheInvalidation('device', 100)]);
    $cache->expects($this->exactly(2))->method('remove')->willReturnCallback(static function (RowCacheInvalidation $cutoff): int {
        if ($cutoff->class === 'device') {
            throw new \RuntimeException('private-database-password');
        }

        return 4;
    });
    $tester = command($cache);
    expect($tester->execute(['--execute' => true, '--json' => true]))->toBe(1)
        ->and($tester->getDisplay())->not->toContain('private-');
    $result = json_decode($tester->getDisplay(), true);
    expect($result['status'])->toBe('failed')
        ->and($result['error'])->toContain('Some deletions may have committed');
    $lock = (new RowCacheState($this->directory))->lock();
    expect($lock->acquire())->toBeTrue();
    $lock->release();
});

test('text inspection escapes console markup', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cache->method('invalidations')->willReturn([new RowCacheInvalidation('<error>graph</error>', 100)]);
    $cache->method('count')->willReturn(2);
    $tester = command($cache);
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('<error>graph</error>: 2 stale rows');
});

test('json preserves console markup with and without decoration', function (): void {
    foreach ([false, true] as $decorated) {
        $cache = $this->createMock(InvalidatedRowCache::class);
        $name = '<error>graph</error>';
        $cache->method('invalidations')->willReturn([new RowCacheInvalidation($name, 100)]);
        $cache->method('count')->willReturn(2);
        $tester = command($cache);
        expect($tester->execute(['--json' => true], ['decorated' => $decorated]))->toBe(0)
            ->and(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['classes'][0]['class'])->toBe($name);
    }
});

test('inspection failure has no raw database details', function (): void {
    $cache = $this->createMock(InvalidatedRowCache::class);
    $cache->method('invalidations')->willThrowException(new \RuntimeException('private-host-and-user'));
    $tester = command($cache);
    expect($tester->execute([]))->toBe(1)
        ->and($tester->getDisplay())->toContain('Cache inspection failed')
        ->and($tester->getDisplay())->not->toContain('private-');
});

test('command is registered by symfony', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $cache = $this->createMock(InvalidatedRowCache::class);
        $cache->method('invalidations')->willReturn([]);
        $cache->expects($this->never())->method('remove');
        $kernel->getContainer()->get('test.service_container')->set(InvalidatedRowCache::class, $cache);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        expect($tester->run(['command' => 'kadupul:maintenance:row-cache', '--json' => true]))->toBe(0)
            ->and(json_decode($tester->getDisplay(), true)['remaining'])->toBe(0);
    } finally {
        $kernel->shutdown();
    }
});
