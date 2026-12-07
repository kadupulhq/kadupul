<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\FlushBoostPartition;
use Kadupul\Graphing\Domain\BoostArchiveSet;
use Kadupul\Graphing\Infrastructure\Symfony\BoostPartitionDispatcher;
use Kadupul\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final class BoostPartitionDispatcherTest extends TestCase
{
    private const string RUN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const array ARCHIVES = ['poller_output_boost_arch_10', 'poller_output_boost_arch_20'];

    public function testDispatchesOneMessagePerPartitionNumberedFromOne(): void
    {
        $transport = new InMemoryTransport();
        (new BoostPartitionDispatcher($this->bus($transport)))->dispatch(
            self::RUN,
            [
                1 => ['total_rows' => 10, 'data_sources' => 2],
                2 => ['total_rows' => 20, 'data_sources' => 4],
                3 => ['total_rows' => 0, 'data_sources' => 0],
            ],
            new BoostArchiveSet(self::ARCHIVES),
        );

        $sent = array_map(static fn(Envelope $envelope): array => [
            $envelope->getMessage()->runId,
            $envelope->getMessage()->partition,
            $envelope->getMessage()->archiveTables,
            $envelope->getMessage()->totalRows,
            $envelope->getMessage()->dataSources,
        ], $transport->getSent());
        self::assertSame([
            [self::RUN, 1, self::ARCHIVES, 10, 2],
            [self::RUN, 2, self::ARCHIVES, 20, 4],
            [self::RUN, 3, self::ARCHIVES, 0, 0],
        ], $sent);
    }

    public function testUnreachableTransportRaisesRuntimeExceptionWithoutLeakingTheCause(): void
    {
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
        $dispatcher = new BoostPartitionDispatcher($this->bus($sender));

        try {
            $dispatcher->dispatch(self::RUN, [
                1 => ['total_rows' => 10, 'data_sources' => 2],
                2 => ['total_rows' => 20, 'data_sources' => 4],
                3 => ['total_rows' => 30, 'data_sources' => 6],
            ], new BoostArchiveSet(self::ARCHIVES));
            self::fail('A failed send was reported as success.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('partition 2 of 3', $failure->getMessage());
            self::assertStringNotContainsString('secret', $failure->getMessage());
        }
        self::assertSame(2, $sender->calls);
    }

    public function testRejectsAnEmptyRun(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BoostPartitionDispatcher($this->bus(new InMemoryTransport())))->dispatch(self::RUN, [], new BoostArchiveSet(self::ARCHIVES));
    }

    public function testRejectsAnInvalidMeasuredWorkload(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BoostPartitionDispatcher($this->bus(new InMemoryTransport())))->dispatch(
            self::RUN,
            [1 => ['total_rows' => '10', 'data_sources' => 2]],
            new BoostArchiveSet(self::ARCHIVES),
        );
    }

    public function testContainerExposesTheDispatcherToLegacyCode(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            self::assertInstanceOf(BoostPartitionDispatcher::class, $kernel->getContainer()->get(BoostPartitionDispatcher::class));
        } finally {
            $kernel->shutdown();
        }
    }

    private function bus(SenderInterface $sender): MessageBus
    {
        return new MessageBus([new SendMessageMiddleware(new SendersLocator([FlushBoostPartition::class => ['boost']], new ServiceLocator(['boost' => static fn() => $sender])))]);
    }
}
