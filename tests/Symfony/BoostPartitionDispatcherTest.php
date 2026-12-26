<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BoostPartitionDispatcher;

use Kadupul\Graphing\Application\Command\FlushBoostPartition;
use Kadupul\Graphing\Domain\BoostArchiveSet;
use Kadupul\Graphing\Infrastructure\Symfony\BoostPartitionDispatcher;
use Kadupul\Kernel;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

const RUN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ARCHIVES = ['poller_output_boost_arch_10', 'poller_output_boost_arch_20'];

test('dispatches one message per partition numbered from one', function (): void {
    $transport = new InMemoryTransport();
    (new BoostPartitionDispatcher(bus($transport)))->dispatch(
        RUN,
        [
            1 => ['total_rows' => 10, 'data_sources' => 2],
            2 => ['total_rows' => 20, 'data_sources' => 4],
            3 => ['total_rows' => 0, 'data_sources' => 0],
        ],
        new BoostArchiveSet(ARCHIVES),
    );

    $sent = array_map(static fn(Envelope $envelope): array => [
        $envelope->getMessage()->runId,
        $envelope->getMessage()->partition,
        $envelope->getMessage()->archiveTables,
        $envelope->getMessage()->totalRows,
        $envelope->getMessage()->dataSources,
    ], $transport->getSent());
    expect($sent)->toBe([
        [RUN, 1, ARCHIVES, 10, 2],
        [RUN, 2, ARCHIVES, 20, 4],
        [RUN, 3, ARCHIVES, 0, 0],
    ]);
});

test('unreachable transport raises runtime exception without leaking the cause', function (): void {
    $sender = new class implements SenderInterface {
        public int $calls = 0;

        public function send(Envelope $envelope): Envelope
        {
            ++$this->calls;
            if ($this->calls === 2) {
                throw new TransportException('SQLSTATE[HY000] [2002] user:secret@db');
            }

            return $envelope;
        }
    };
    $dispatcher = new BoostPartitionDispatcher(bus($sender));

    expect(fn() => $dispatcher->dispatch(RUN, [
        1 => ['total_rows' => 10, 'data_sources' => 2],
        2 => ['total_rows' => 20, 'data_sources' => 4],
        3 => ['total_rows' => 30, 'data_sources' => 6],
    ], new BoostArchiveSet(ARCHIVES)))->toThrow(function (\RuntimeException $failure): void {
        expect($failure->getMessage())->toContain('partition 2 of 3')
            ->and($failure->getMessage())->not->toContain('secret');
    }, message: 'A failed send was reported as success.');
    expect($sender->calls)->toBe(2);
});

test('rejects an empty run', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    (new BoostPartitionDispatcher(bus(new InMemoryTransport())))->dispatch(RUN, [], new BoostArchiveSet(ARCHIVES));
});

test('rejects an invalid measured workload', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    (new BoostPartitionDispatcher(bus(new InMemoryTransport())))->dispatch(
        RUN,
        [1 => ['total_rows' => '10', 'data_sources' => 2]],
        new BoostArchiveSet(ARCHIVES),
    );
});

test('container exposes the dispatcher to legacy code', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        expect($kernel->getContainer()->get(BoostPartitionDispatcher::class))->toBeInstanceOf(BoostPartitionDispatcher::class);
    } finally {
        $kernel->shutdown();
    }
});

function bus(SenderInterface $sender): MessageBus
{
    return new MessageBus([new SendMessageMiddleware(new SendersLocator([FlushBoostPartition::class => ['boost']], new ServiceLocator(['boost' => static fn() => $sender])))]);
}
