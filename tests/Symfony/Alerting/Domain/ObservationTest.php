<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\Observation;

use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\InvalidRule;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

test('fresh for two polling intervals of its data source', function (): void {
    $observation = new Observation(1.5, 1000, 60);

    expect($observation->isFreshAt(1000))->toBeTrue()
        ->and($observation->isFreshAt(1120))->toBeTrue()
        ->and($observation->isFreshAt(1121))->toBeFalse();
});

test('a future observation is fresh only within the allowed clock skew', function (): void {
    expect(Observation::MAX_FORWARD_SKEW_SECONDS)->toBe(60);
    $observation = new Observation(1.5, 1000, 300);

    // Up to 60 seconds ahead of the evaluator's clock is clock skew.
    expect($observation->isFreshAt(1000 - 60))->toBeTrue();
    // Further ahead it is not a usable time, however long the step.
    expect($observation->isFreshAt(1000 - 61))->toBeFalse()
        ->and($observation->isFreshAt(0))->toBeFalse();
});

test('refuses unusable values', function (): void {
    foreach ([[NAN, 1, 60], [INF, 1, 60], [1.0, 1, 0], [1.0, -1, 60]] as [$rate, $at, $step]) {
        expect(fn() => new Observation($rate, $at, $step))->toThrow(\InvalidArgumentException::class, message: 'Accepted an unusable observation.');
    }
});

test('series key matches the dsstats key', function (): void {
    expect((new SeriesKey(42, 'traffic_in'))->id())->toBe('42:traffic_in');

    foreach ([[0, 'a'], [1, ''], [1, str_repeat('a', 20)]] as [$id, $name]) {
        expect(fn() => new SeriesKey($id, $name))->toThrow(InvalidRule::class, message: 'Accepted series ' . $id . ':' . $name);
    }
});

test('rule ids are positive', function (): void {
    $this->expectException(InvalidRule::class);
    new AlertRule(0, new SeriesKey(1, 'a'), new ThresholdRule(Comparator::GreaterThan, 1.0, 1.0, 1));
});
