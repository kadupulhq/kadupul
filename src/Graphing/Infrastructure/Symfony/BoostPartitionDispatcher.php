<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Graphing\Application\Command\FlushBoostPartition;
use Kadupul\Graphing\Domain\BoostArchiveSet;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Queues the partitions of one Boost master run for Messenger consumers. */
final readonly class BoostPartitionDispatcher
{
    public function __construct(private MessageBusInterface $bus) {}

    /**
     * @param array<int, mixed> $workloads partition-numbered measured workloads
     * @throws \RuntimeException when a message cannot be queued. Messages queued
     *     before the failure stay queued; the master clears its active run, so a
     *     consumer that receives one acknowledges it as stale.
     */
    public function dispatch(string $runId, array $workloads, BoostArchiveSet $archives): void
    {
        if ($workloads === [] || array_keys($workloads) !== range(1, count($workloads))) {
            throw new \InvalidArgumentException('A Boost run has at least one partition.');
        }
        $partitions = count($workloads);
        foreach ($workloads as $partition => $workload) {
            $totalRows = is_array($workload) ? ($workload['total_rows'] ?? null) : null;
            $dataSources = is_array($workload) ? ($workload['data_sources'] ?? null) : null;
            if (!is_int($totalRows) || !is_int($dataSources) || $totalRows < 0 || $dataSources < 0
                || (($totalRows === 0) !== ($dataSources === 0))) {
                throw new \InvalidArgumentException(sprintf('Boost partition %d has an invalid workload.', $partition));
            }
            try {
                $this->bus->dispatch(new FlushBoostPartition(
                    $runId,
                    $partition,
                    $archives->tables,
                    $totalRows,
                    $dataSources,
                ));
            } catch (ExceptionInterface $failure) {
                // The transport error can carry the DSN, which holds credentials.
                throw new \RuntimeException(sprintf('Boost partition %d of %d could not be queued (%s).', $partition, $partitions, $failure::class));
            }
        }
    }
}
