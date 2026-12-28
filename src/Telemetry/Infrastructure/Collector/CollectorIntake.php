<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Infrastructure\Collector;

use Kadupul\Telemetry\Application\IngestSamples;
use Kadupul\Telemetry\Application\IntakeDenied;
use Kadupul\Telemetry\Contract\AuthenticatedCollector;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DataQuality;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Contract\UnknownValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * For the private collector FastCGI pool only. No application route may call
 * this adapter. The dedicated TLS listener owns both server parameters.
 */
#[Exclude]
final readonly class CollectorIntake
{
    public const int MAX_SAMPLES = 128;
    public const int MAX_BYTES = 65536;

    /** @param array<string, int> $sites site IDs provisioned by the operator, keyed by certificate identity */
    public function __construct(private IngestSamples $ingest, private array $sites) {}

    /** One bounded batch per authenticated request. Never echo a submitted value or a storage error. */
    public function __invoke(Request $request): JsonResponse
    {
        $id = $request->server->get('KADUPUL_COLLECTOR_ID');
        if ($request->server->get('SSL_CLIENT_VERIFY') !== 'SUCCESS' || !is_string($id)
            || !isset($this->sites[$id]) || $this->sites[$id] < 1
            || preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $id) !== 1) {
            return new JsonResponse(['error' => 'denied'], 403);
        }
        if ($request->getRealMethod() !== 'POST' || $request->server->get('REQUEST_URI') !== '/collector/v1/samples') {
            return new JsonResponse(['error' => 'unknown_endpoint'], 404);
        }
        if ($request->headers->get('Content-Type') !== 'application/json' || $request->headers->has('Content-Encoding')) {
            return new JsonResponse(['error' => 'unsupported_format'], 415);
        }

        try {
            $body = stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);
            if ($body === false || strlen($body) > self::MAX_BYTES) {
                return new JsonResponse(['error' => 'invalid_size'], 413);
            }
            $batch = json_decode($body, false, 6, JSON_THROW_ON_ERROR);
            if (!$batch instanceof \stdClass || count((array) $batch) !== 4
                || !is_string($batch->assignment ?? null) || !is_string($batch->plan ?? null)
                || !is_string($batch->batch ?? null) || !is_array($batch->samples ?? null)
                || $batch->samples === [] || count($batch->samples) > self::MAX_SAMPLES) {
                throw new InvalidTelemetryValue('Invalid batch.');
            }

            $collector = new AuthenticatedCollector($id, $this->sites[$id]);
            $samples = [];
            foreach ($batch->samples as $row) {
                $samples[] = self::sample($row, $id);
            }
            IngestSamples::validateIds($batch->assignment, $batch->plan, $batch->batch);
        } catch (\JsonException|InvalidTelemetryValue) {
            return new JsonResponse(['error' => 'invalid_batch'], 400);
        }

        try {
            $report = $this->ingest->accept($collector, $batch->assignment, $batch->plan, $batch->batch, $samples);
        } catch (IntakeDenied) {
            return new JsonResponse(['error' => 'denied'], 403);
        } catch (\Throwable) {
            // A sink may already have committed part of a claimed batch.
            return new JsonResponse(['error' => 'outcome_unknown'], 503);
        }

        return new JsonResponse(['outcomes' => array_map(
            static fn(SampleOutcome $outcome): string => $outcome->reason->name ?? 'accepted',
            $report->outcomes(),
        )]);
    }

    private static function sample(mixed $row, string $source): Sample
    {
        if (!$row instanceof \stdClass || count((array) $row) !== 10
            || !is_int($row->device ?? null) || !is_string($row->protocol ?? null)
            || !is_string($row->metric ?? null) || !is_string($row->kind ?? null)
            || !is_string($row->resource ?? null) || !is_string($row->type ?? null)
            || !is_string($row->unit ?? null) || !is_string($row->quality ?? null)
            || !is_int($row->time ?? null) || $row->time < 0 || $row->time > 253402300799
            || !property_exists($row, 'value') || ($row->value !== null && !is_string($row->value))) {
            throw new InvalidTelemetryValue('Invalid sample.');
        }

        $type = MetricType::tryFrom($row->type) ?? throw new InvalidTelemetryValue('Invalid metric type.');
        $quality = DataQuality::tryFrom($row->quality) ?? throw new InvalidTelemetryValue('Invalid quality.');
        if (($row->value !== null) !== ($quality === DataQuality::Good)) {
            throw new InvalidTelemetryValue('Only good readings can carry numbers in v1.');
        }

        return new Sample(
            $row->device,
            CollectionProtocol::fromName($row->protocol),
            new MetricId($row->metric),
            new ResourceId($row->kind, $row->resource),
            $type,
            Unit::tryFrom($row->unit) ?? throw new InvalidTelemetryValue('Invalid unit.'),
            new \DateTimeImmutable('@' . $row->time),
            $row->value === null ? UnknownValue::instance() : match ($type) {
                MetricType::Counter => CounterValue::fromString($row->value),
                MetricType::Gauge => GaugeValue::fromString($row->value),
            },
            source: $source,
            quality: $quality,
        );
    }
}
