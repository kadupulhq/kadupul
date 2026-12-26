<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FlushBoostPartitionHandler;

use Kadupul\Graphing\Application\Command\FlushBoostPartition;
use Kadupul\Graphing\Application\Port\BoostPartitionResult;
use Kadupul\Graphing\Application\Port\BoostPartitionWriter;
use Kadupul\Graphing\Domain\BoostArchiveSet;
use Kadupul\Graphing\Infrastructure\Symfony\FlushBoostPartitionHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

const RUN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ARCHIVES = ['poller_output_boost_arch_10'];

test('handler rejects malformed run id before starting a worker', function (): void {
    $writer = $this->createMock(BoostPartitionWriter::class);
    $writer->expects($this->never())->method('flush');
    // A message restored by the serializer skips the constructor.
    $message = new \ReflectionClass(FlushBoostPartition::class)->newInstanceWithoutConstructor();
    (new \ReflectionProperty($message, 'runId'))->setValue($message, 'AAAA; rm');
    (new \ReflectionProperty($message, 'partition'))->setValue($message, 1);
    (new \ReflectionProperty($message, 'archiveTables'))->setValue($message, ARCHIVES);
    (new \ReflectionProperty($message, 'totalRows'))->setValue($message, 1);
    (new \ReflectionProperty($message, 'dataSources'))->setValue($message, 1);

    $this->expectException(UnrecoverableMessageHandlingException::class);
    (new FlushBoostPartitionHandler($writer, 10800))($message);
});

test('handler rejects a restored message with foreign archives', function (): void {
    $writer = $this->createMock(BoostPartitionWriter::class);
    $writer->expects($this->never())->method('flush');
    $message = new \ReflectionClass(FlushBoostPartition::class)->newInstanceWithoutConstructor();
    (new \ReflectionProperty($message, 'runId'))->setValue($message, RUN);
    (new \ReflectionProperty($message, 'partition'))->setValue($message, 1);
    (new \ReflectionProperty($message, 'archiveTables'))->setValue($message, ['settings']);
    (new \ReflectionProperty($message, 'totalRows'))->setValue($message, 1);
    (new \ReflectionProperty($message, 'dataSources'))->setValue($message, 1);

    $this->expectException(UnrecoverableMessageHandlingException::class);
    (new FlushBoostPartitionHandler($writer, 10800))($message);
});

test('handler rejects an incomplete serialized message', function (): void {
    $writer = $this->createMock(BoostPartitionWriter::class);
    $writer->expects($this->never())->method('flush');
    $message = new \ReflectionClass(FlushBoostPartition::class)->newInstanceWithoutConstructor();

    $this->expectException(UnrecoverableMessageHandlingException::class);
    (new FlushBoostPartitionHandler($writer, 10800))($message);
});

test('message rejects bad run and partition', function (): void {
    foreach ([['short', 1], [strtoupper(RUN), 1], [RUN . "\n", 1], [RUN, 0]] as [$run, $partition]) {
        expect(fn() => new FlushBoostPartition($run, $partition, ARCHIVES, 1, 1))->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . json_encode([$run, $partition]));
    }
});

test('message rejects an inconsistent workload', function (): void {
    foreach ([[-1, 1], [1, -1], [0, 1], [1, 0]] as [$rows, $sources]) {
        expect(fn() => new FlushBoostPartition(RUN, 1, ARCHIVES, $rows, $sources))->toThrow(function (\InvalidArgumentException $failure): void {
            expect($failure->getMessage())->toContain('workload');
        }, message: 'Accepted ' . json_encode([$rows, $sources]));
    }
    $empty = new FlushBoostPartition(RUN, 1, ARCHIVES, 0, 0);
    expect([$empty->totalRows, $empty->dataSources])->toBe([0, 0]);
});

test('stale run is acknowledged without writing', function (): void {
    $writer = $this->createMock(BoostPartitionWriter::class);
    $writer->expects($this->once())->method('flush')->with(
        RUN,
        2,
        $this->callback(static fn(BoostArchiveSet $set): bool => $set->tables === ARCHIVES),
        10,
        2,
        10800.0,
    )
        ->willReturn(new BoostPartitionResult(true, 0, 'stale'));

    (new FlushBoostPartitionHandler($writer, 10800))(new FlushBoostPartition(RUN, 2, ARCHIVES, 10, 2));
});

test('failed partition is not retried', function (): void {
    $writer = $this->createStub(BoostPartitionWriter::class);
    $writer->method('flush')->willReturn(new BoostPartitionResult(false, 0, 'timeout'));

    $this->expectException(UnrecoverableMessageHandlingException::class);
    (new FlushBoostPartitionHandler($writer, 10800))(new FlushBoostPartition(RUN, 1, ARCHIVES, 10, 2));
});
