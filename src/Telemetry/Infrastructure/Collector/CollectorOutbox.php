<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Infrastructure\Collector;

use Kadupul\Telemetry\Application\Contract\Clock;
use Kadupul\Telemetry\Application\IngestSamples;
use Kadupul\Telemetry\Application\IntakeDenied;
use Kadupul\Telemetry\Contract\AuthenticatedCollector;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DataQuality;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleAssignment;
use Kadupul\Telemetry\Contract\UnknownValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A short outage buffer for one running collector and one immutable assignment. */
#[Exclude]
final class CollectorOutbox
{
    /** @var array<string, array{body: string, oldest: int, newest: int}> */
    private array $pending = [];
    private int $expired = 0;

    public function __construct(
        AuthenticatedCollector $collector,
        private readonly SampleAssignment $assignment,
        private readonly Clock $clock,
        private readonly int $capacity,
        private readonly int $maxAgeSeconds,
    ) {
        if ($assignment->collectorId !== $collector->collectorId || $assignment->siteId !== $collector->siteId) {
            throw new IntakeDenied();
        }
        if ($capacity < 1 || $maxAgeSeconds < 1) {
            throw new \InvalidArgumentException('The buffer needs positive batch and age limits.');
        }
    }

    /**
     * Never evict an earlier batch silently. Callers must report overflow and
     * stop scheduling observations when the assignment expires.
     *
     * @param list<Sample> $samples
     */
    public function enqueue(array $samples): string
    {
        $now = $this->clock->now();
        $this->expire($now);
        if (!$this->assignment->validAt($now)) {
            throw new IntakeDenied();
        }
        if (count($this->pending) >= $this->capacity) {
            throw new \OverflowException('Collector buffer full.');
        }
        if ($samples === [] || count($samples) > CollectorIntake::MAX_SAMPLES) {
            throw new InvalidTelemetryValue('Invalid batch size.');
        }

        $rows = [];
        foreach ($samples as $sample) {
            if (!$this->assignment->covers($sample) || $sample->timestamp > $now
                || $now->getTimestamp() - $sample->timestamp->getTimestamp() >= $this->maxAgeSeconds) {
                throw new IntakeDenied();
            }
            // V1 represents exact whole seconds and raw counter or gauge values.
            // Never discard precision or restart information during serialization.
            $representable = match (true) {
                $sample->value instanceof UnknownValue => $sample->quality !== DataQuality::Good,
                $sample->quality !== DataQuality::Good => false,
                $sample->type === MetricType::Counter => $sample->value instanceof CounterValue,
                default => $sample->value instanceof GaugeValue,
            };
            if (!$representable || $sample->timestamp->format('u') !== '000000' || $sample->counterWidth !== null || $sample->deviceRestarted) {
                throw new InvalidTelemetryValue('Reading cannot be represented by the collector v1 format.');
            }

            $rows[] = [
                'device' => $sample->deviceId, 'protocol' => $sample->protocol->value,
                'metric' => $sample->metric->toString(), 'kind' => $sample->resource->kind,
                'resource' => $sample->resource->identity, 'type' => $sample->type->value,
                'unit' => $sample->unit->value, 'time' => $sample->timestamp->getTimestamp(),
                'value' => $sample->value instanceof UnknownValue ? null : $sample->value->toWire(),
                'quality' => $sample->quality->value,
            ];
        }

        $id = bin2hex(random_bytes(16));
        IngestSamples::validateIds($this->assignment->assignmentId, $this->assignment->planId, $id);
        $body = json_encode([
            'assignment' => $this->assignment->assignmentId,
            'plan' => $this->assignment->planId,
            'batch' => $id,
            'samples' => $rows,
        ], JSON_THROW_ON_ERROR);
        if (strlen($body) > CollectorIntake::MAX_BYTES) {
            throw new InvalidTelemetryValue('Batch exceeds the collector body limit.');
        }
        $times = array_column($rows, 'time');
        $this->pending[$id] = ['body' => $body, 'oldest' => min($times), 'newest' => max($times)];

        return $id;
    }

    /** @return array{id: string, body: string}|null Retry with the same bytes until the sender resolves the outcome. */
    public function next(): ?array
    {
        $this->expire($this->clock->now());
        $id = array_key_first($this->pending);

        return $id === null ? null : ['id' => $id, 'body' => $this->pending[$id]['body']];
    }

    /** Remove only the submitted head after the sender accounts for every outcome. */
    public function acknowledge(string $id): void
    {
        if (array_key_first($this->pending) !== $id) {
            throw new \LogicException('Unexpected collector acknowledgement.');
        }
        unset($this->pending[$id]);
    }

    public function expiredBatches(): int
    {
        $this->expire($this->clock->now());

        return $this->expired;
    }

    private function expire(\DateTimeImmutable $now): void
    {
        foreach ($this->pending as $id => $batch) {
            if (!$this->assignment->validAt($now) || $batch['newest'] > $now->getTimestamp()
                || $now->getTimestamp() - $batch['oldest'] >= $this->maxAgeSeconds) {
                unset($this->pending[$id]);
                $this->expired++;
            }
        }
    }
}
