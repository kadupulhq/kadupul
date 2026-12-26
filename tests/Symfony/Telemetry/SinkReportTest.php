<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\SinkReport;

use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SinkReport;

test('empty input gives an empty report', function (): void {
    $report = SinkReport::forOutcomes([]);

    expect($report)->toHaveCount(0)
        ->and($report->allAccepted())->toBeTrue()
        ->and($report->rejected())->toBe([])
        ->and($report->outcomes())->toBe([]);
});

test('outcomes keep input order and count', function (): void {
    $outcomes = [
        SampleOutcome::accepted(),
        SampleOutcome::rejected(RejectionReason::NoBinding, 'no binding for interface.in_octets'),
        SampleOutcome::accepted(),
        SampleOutcome::rejected(RejectionReason::OutOfOrder, 'older than the last update'),
    ];

    $report = SinkReport::forOutcomes($outcomes);

    expect($report)->toHaveCount(4)
        ->and($report->outcomes())->toBe($outcomes)
        ->and($report->allAccepted())->toBeFalse()
        ->and($report->rejected())->toBe([1 => $outcomes[1], 3 => $outcomes[3]]);
});

test('all accepted when nothing is rejected', function (): void {
    expect(SinkReport::forOutcomes([SampleOutcome::accepted(), SampleOutcome::accepted()])->allAccepted())->toBeTrue();
});

test('reason codes are stable', function (): void {
    expect(array_map(static fn(RejectionReason $r): string => $r->name, RejectionReason::cases()))->toBe(['NoBinding', 'AmbiguousBinding', 'WritesDisabled', 'OwnershipConflict', 'NotOwnedByModelDriven', 'TargetMissing', 'TypeMismatch', 'InvalidTimestamp', 'InvalidValue', 'DuplicateSample', 'OutOfOrder', 'StorageFailure']);
});

test('accepted outcome has no reason', function (): void {
    $outcome = SampleOutcome::accepted();

    expect($outcome->isAccepted())->toBeTrue()
        ->and($outcome->reason)->toBeNull()
        ->and($outcome->detail)->toBe('');
});

test('rejection needs a detail', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    SampleOutcome::rejected(RejectionReason::StorageFailure, '');
});

test('detail must not leak paths or sql', function (): void {
    foreach (['failed writing /var/lib/cacti/rra/x.rrd', 'C:\\rra\\x.rrd', 'SELECT * FROM data_local', 'UPDATE t SET a = 1', 'DELETE FROM t', 'INSERT INTO t VALUES (1)'] as $detail) {
        expect(fn() => SampleOutcome::rejected(RejectionReason::StorageFailure, $detail))->toThrow(InvalidTelemetryValue::class, message: 'Detail was accepted: ' . $detail);
    }
});

test('rejected outcome carries reason and detail', function (): void {
    $outcome = SampleOutcome::rejected(RejectionReason::TypeMismatch, 'gauge sample for a counter data source');

    expect($outcome->isAccepted())->toBeFalse()
        ->and($outcome->reason)->toBe(RejectionReason::TypeMismatch)
        ->and($outcome->detail)->toBe('gauge sample for a counter data source');
});
