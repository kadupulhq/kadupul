<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Application;

use Kadupul\Telemetry\Application\Contract\Clock;
use Kadupul\Telemetry\Application\Contract\SampleAssignments;
use Kadupul\Telemetry\Contract\AuthenticatedCollector;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Telemetry\Contract\SinkReport;

/** Admit a complete batch before letting the sink resolve storage or attempt any writes. */
final readonly class IngestSamples
{
    public function __construct(
        private SampleAssignments $assignments,
        private Clock $clock,
        private SampleSink $sink,
    ) {}

    /**
     * @param array<array-key, mixed> $samples
     * @throws IntakeDenied when any reading or the batch itself is outside the grant
     * @throws InvalidTelemetryValue when the batch is malformed
     */
    public function accept(AuthenticatedCollector $collector, string $assignmentId, string $planId, string $batchId, array $samples): SinkReport
    {
        if ($samples === [] || !array_is_list($samples)) {
            throw new InvalidTelemetryValue('A batch needs a non-empty list of samples.');
        }
        self::validateIds($assignmentId, $planId, $batchId);

        $assignment = $this->assignments->current($assignmentId);
        if ($assignment === null || $assignment->assignmentId !== $assignmentId
            || $assignment->planId !== $planId || $assignment->collectorId !== $collector->collectorId
            || $assignment->siteId !== $collector->siteId) {
            throw new IntakeDenied();
        }

        $now = $this->clock->now();
        $batch = [];
        foreach ($samples as $sample) {
            if (!$sample instanceof Sample) {
                throw new InvalidTelemetryValue('A batch may only contain samples.');
            }
            if (!$assignment->covers($sample) || $sample->timestamp > $now) {
                throw new IntakeDenied();
            }
            $batch[] = $sample;
        }

        $admittedAt = $this->clock->now();
        if ($admittedAt < $now || !$assignment->validAt($admittedAt) || !$this->assignments->claim($assignment, $batchId, $admittedAt)) {
            throw new IntakeDenied();
        }

        $report = $this->sink->accept($batch);
        if (count($report) !== count($batch)) {
            throw new \RuntimeException('Incomplete storage report for a claimed batch.');
        }

        return $report;
    }

    public static function validateIds(string $assignmentId, string $planId, string $batchId): void
    {
        foreach ([$assignmentId, $planId, $batchId] as $id) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $id) !== 1) {
                throw new InvalidTelemetryValue('Assignment, plan and batch ids must be bounded identifiers.');
            }
        }
    }
}
