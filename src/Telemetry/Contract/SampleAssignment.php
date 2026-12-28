<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Contract;

/** Server-side projection of an active plan revision and its approved bindings for one device. */
final readonly class SampleAssignment
{
    /** @var array<string, array<string, array<string, AssignedSeries>>> */
    private array $allowed;

    /** @param array<array-key, mixed> $series */
    public function __construct(
        public string $assignmentId,
        public string $planId,
        public string $collectorId,
        public int $siteId,
        public int $deviceId,
        public \DateTimeImmutable $validFrom,
        public \DateTimeImmutable $expiresAt,
        array $series,
    ) {
        if ($assignmentId === '' || $planId === '' || $collectorId === '' || $siteId < 1 || $deviceId < 1 || $expiresAt <= $validFrom) {
            throw new InvalidTelemetryValue('An assignment needs a collector, site, device, plan and a positive validity period.');
        }
        if ($series === [] || !array_is_list($series)) {
            throw new InvalidTelemetryValue('An assignment needs a non-empty list of approved series.');
        }

        // Keep the tuple intact. A metric allowed on one resource cannot be combined with another resource.
        $allowed = [];
        foreach ($series as $entry) {
            if (!$entry instanceof AssignedSeries) {
                throw new InvalidTelemetryValue('An assignment can only contain approved series.');
            }
            $protocol = $entry->protocol->value;
            $metric = $entry->metric->toString();
            $resource = $entry->resource->toString();
            if (isset($allowed[$protocol][$metric][$resource])) {
                throw new InvalidTelemetryValue('An assignment must define each series only once.');
            }
            $allowed[$protocol][$metric][$resource] = $entry;
        }
        $this->allowed = $allowed;
    }

    public function validAt(\DateTimeImmutable $instant): bool
    {
        return $this->validFrom <= $instant && $instant < $this->expiresAt;
    }

    public function covers(Sample $sample): bool
    {
        $entry = $this->allowed[$sample->protocol->value][$sample->metric->toString()][$sample->resource->toString()] ?? null;

        return $sample->deviceId === $this->deviceId
            && $this->validAt($sample->timestamp)
            && $sample->labels === []
            && $entry !== null && $sample->type === $entry->type && $sample->unit === $entry->unit;
    }
}
