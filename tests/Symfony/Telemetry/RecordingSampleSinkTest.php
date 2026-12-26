<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\RecordingSampleSink;

use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Tests\Telemetry\RecordingSampleSink;
use Kadupul\Tests\Telemetry\SampleFixture;

test('records batches and accepts everything by default', function (): void {
    $sink = new RecordingSampleSink();
    $a = SampleFixture::sample();
    $b = SampleFixture::sample(resource: new \Kadupul\Telemetry\Contract\ResourceId('interface', 'eth1'));

    $report = $sink->accept([$a, $b]);

    expect($sink)->toBeInstanceOf(SampleSink::class)
        ->and($report->allAccepted())->toBeTrue()
        ->and($report)->toHaveCount(2)
        ->and($sink->batches)->toBe([[$a, $b]])
        ->and($sink->samples())->toBe([$a, $b]);
});

test('scripted rejections apply by position in the batch', function (): void {
    $sink = new RecordingSampleSink([1 => SampleOutcome::rejected(RejectionReason::WritesDisabled, 'writes are disabled')]);

    $report = $sink->accept([SampleFixture::sample(), SampleFixture::sample()]);

    expect(array_keys($report->rejected()))->toBe([1])
        ->and($report->outcomes()[1]->reason)->toBe(RejectionReason::WritesDisabled);
});

test('empty batch is recorded and reported empty', function (): void {
    $sink = new RecordingSampleSink();

    expect($sink->accept([]))->toHaveCount(0)
        ->and($sink->batches)->toBe([[]]);
});
