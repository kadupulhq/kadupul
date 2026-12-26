<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BoostSchedule;

use Kadupul\Graphing\Infrastructure\Symfony\BoostRun;
use Kadupul\Graphing\Infrastructure\Symfony\BoostRunHandler;
use Kadupul\Graphing\Infrastructure\Symfony\BoostSchedule;
use Kadupul\Graphing\Infrastructure\Symfony\BoostState;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-boost-schedule-' . bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

function provider(?string $enabled = '1'): BoostSchedule
{
    $config = test()->createMock(LegacyConfiguration::class);
    $config->expects($enabled === '1' ? test()->once() : test()->never())->method('values')->willReturn([]);

    return new BoostSchedule($config, new BoostState(test()->directory), $enabled);
}

test('disabled schedule does not read installation or create state', function (): void {
    foreach ([null, '', '0', 'true'] as $disabled) {
        expect(provider($disabled)->getSchedule()->getRecurringMessages())->toBe([]);
    }
    expect($this->directory)->not->toBeDirectory();
});

test('remote installation cannot schedule', function (): void {
    $config = $this->createMock(LegacyConfiguration::class);
    $config->method('values')->willThrowException(new \RuntimeException('Primary installation required.'));
    $this->expectException(\RuntimeException::class);
    (new BoostSchedule($config, new BoostState($this->directory), '1'))->getSchedule();
});

test('lock excludes second worker', function (): void {
    $clock = new MockClock('2026-10-27 00:00:00 UTC');
    $first = provider();
    $generator = new MessageGenerator($first, 'boost', $clock);
    expect(iterator_to_array($generator->getMessages(), false))->toBe([]);
    $clock->sleep(61);
    $messages = iterator_to_array($generator->getMessages(), false);
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toBeInstanceOf(BoostRun::class);

    $second = new MessageGenerator(provider(), 'boost', $clock);
    $clock->sleep(3601);
    expect(iterator_to_array($second->getMessages(), false))->toBe([]);
    $first->getSchedule()->getLock()->release();
});

test('missed runs collapse to one', function (): void {
    $clock = new MockClock('2026-10-27 00:00:00 UTC');
    $provider = provider();
    $generator = new MessageGenerator($provider, 'boost', $clock);
    iterator_to_array($generator->getMessages(), false);
    $clock->sleep(3601);
    $runs = array_filter(iterator_to_array($generator->getMessages(), false), static fn(object $message): bool => $message instanceof BoostRun);
    expect($runs)->toHaveCount(1);
    $provider->getSchedule()->getLock()->release();
});

test('disabled handler does not start the master', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    $this->expectException(\RuntimeException::class);
    (new BoostRunHandler($worker, null))(new BoostRun());
});

test('failed master is not retried', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')
        ->with('legacy-boost-master.php', 'BOOST_MASTER', ['force' => false, 'debug' => false], null)
        ->willReturn(['output' => '', 'errors' => '', 'ok' => false, 'result' => ['status' => 'failed']]);
    $this->expectException(UnrecoverableMessageHandlingException::class);
    (new BoostRunHandler($worker, '1'))(new BoostRun());
});

test('framework registers scheduler transport', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        expect($kernel->getContainer()->get('test.service_container')->get('messenger.transport.scheduler_boost'))->toBeInstanceOf(\Symfony\Component\Scheduler\Messenger\SchedulerTransport::class);
    } finally {
        $kernel->shutdown();
    }
});
