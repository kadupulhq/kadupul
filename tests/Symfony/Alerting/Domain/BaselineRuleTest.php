<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\BaselineRule;

use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Evaluation\Verdict;
use Kadupul\Alerting\Domain\Rule\BaselineBand;
use Kadupul\Alerting\Domain\Rule\BaselineDirection;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\HourBucket;
use Kadupul\Alerting\Domain\Rule\InvalidRule;

/** Four weeks of the same hour of the week, one observation each: mean 100, variance 400 / 3. */
const FOUR_WEEKS = [90.0, 110.0, 90.0, 110.0];

/**
 * One bucket per week: a float is a week with that one observation, a
 * list is a week with those observations.
 *
 * @param list<float|list<float>> $weeks
 *
 * @return list<HourBucket>
 */
function weeks(array $weeks): array
{
    return array_map(static function (float|array $week): HourBucket {
        $values = is_array($week) ? $week : [$week];

        $mean = array_sum($values) / count($values);

        return new HourBucket(count($values), $mean, array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $values)));
    }, $weeks);
}

test('baseline unknown until min samples', function (): void {
    $rule = new BaselineRule(3.0, 3.0, 1.0);
    expect($rule->minSamples)->toBe(4, 'The default is four weeks of hour-of-week points.')
        ->toBe(BaselineRule::DEFAULT_MIN_SAMPLES);

    // Three weeks of history is not enough, however far the rate is from them.
    $three = [100.0, 100.0, 100.0];
    expect($rule->band(weeks($three)))->toBeNull()
        ->and($rule->evaluate(1_000_000.0, $rule->band(weeks($three)), false))->toBe(Verdict::Unknown)
        ->and($rule->evaluate(100.0, $rule->band(weeks($three)), true))->toBe(Verdict::Unknown)
        ->and($rule->evaluate(100.0, $rule->band(weeks([])), false))->toBe(Verdict::Unknown);

    // A non-finite stored mean is not a sample.
    expect($rule->band(weeks([...$three, \NAN])))->toBeNull()
        ->and($rule->band(weeks([...$three, \INF])))->toBeNull();

    // The fourth week makes the band usable.
    expect($rule->band(weeks([...$three, 100.0])))->not->toBeNull()
        ->and($rule->evaluate(1_000_000.0, $rule->band(weeks([...$three, 100.0])), false))->toBe(Verdict::Breach);

    // A rule may ask for more weeks, up to the history kept.
    $eight = new BaselineRule(3.0, 3.0, 1.0, minSamples: BaselineRule::HISTORY_WEEKS);
    expect($eight->band(weeks(array_fill(0, 7, 100.0))))->toBeNull()
        ->and($eight->band(weeks(array_fill(0, 8, 100.0))))->not->toBeNull();

    // A missing rate is unknown even with a band.
    expect($rule->evaluate(null, $rule->band(weeks(FOUR_WEEKS)), false))->toBe(Verdict::Unknown)
        ->and($rule->evaluate(\NAN, $rule->band(weeks(FOUR_WEEKS)), false))->toBe(Verdict::Unknown);
});

test('band is mean plus k stddev and clamps zero variance', function (): void {
    $rule = new BaselineRule(3.0, 2.0, 0.5);

    // Pooled over every observation: n = 4, sum = 400, sum of squares = 40400,
    // so mean = 100 and variance = (40400 - 400^2 / 4) / 3 = 400 / 3.
    $band = $rule->band(weeks(FOUR_WEEKS));
    expect($band)->not->toBeNull()
        ->and($band->mean)->toBe(100.0)
        ->and($band->deviation)->toEqualWithDelta(sqrt(400.0 / 3.0), 1e-12)
        ->and($band->upper(3.0))->toEqualWithDelta(100.0 + 3.0 * sqrt(400.0 / 3.0), 1e-12)
        ->and($band->lower(3.0))->toEqualWithDelta(100.0 - 3.0 * sqrt(400.0 / 3.0), 1e-12);

    // Weeks of different sizes weigh by their observations: n = 6, sum = 600,
    // sum of squares = 2 x 8100 + 2 x 12100 + 2 x 10000 = 60400, variance = 400 / 5 = 80.
    $uneven = $rule->band(weeks([[90.0, 110.0], [90.0, 110.0], [100.0], [100.0]]));
    expect($uneven)->not->toBeNull()
        ->and($uneven->mean)->toBe(100.0)
        ->and($uneven->deviation)->toBe(sqrt(80.0));

    // A constant series has no variance: the floor keeps the band open.
    $flat = $rule->band(weeks([100.0, 100.0, 100.0, 100.0]));
    expect($flat)->not->toBeNull()
        ->and($flat->mean)->toBe(100.0)
        ->and($flat->deviation)->toBe(0.5)
        ->and($flat->lower(3.0))->toBe(98.5)
        ->and($flat->upper(3.0))->toBe(101.5)
        ->and($rule->evaluate(101.4, $flat, false))->toBe(Verdict::Ok, 'Within k times the floor is ok.')
        ->and($rule->evaluate(101.5, $flat, false))->toBe(Verdict::Ok, 'The edge itself is inside.')
        ->and($rule->evaluate(101.6, $flat, false))->toBe(Verdict::Breach);

    // A constant zero, such as an error counter, is the same: not every non-zero rate breaches by itself.
    $zero = $rule->band(weeks([0.0, 0.0, 0.0, 0.0]));
    expect($zero)->not->toBeNull()
        ->and($zero->upper(3.0))->toBe(1.5)
        ->and($rule->evaluate(1.0, $zero, false))->toBe(Verdict::Ok)
        ->and($rule->evaluate(2.0, $zero, false))->toBe(Verdict::Breach);

    // A tiny but non-zero deviation is also raised to the floor.
    $nearlyFlat = $rule->band(weeks([100.0, 100.0, 100.0, 100.000001]));
    expect($nearlyFlat)->not->toBeNull()
        ->and($nearlyFlat->deviation)->toBe(0.5);
});

test('the band describes single observations not hourly means', function (): void {
    $rule = new BaselineRule(3.0, 3.0, 0.5);
    // Every week's hourly mean is exactly 100, but within each hour the rate swings 80 to 120.
    $bursty = weeks(array_fill(0, 4, [80.0, 120.0, 80.0, 120.0]));

    $band = $rule->band($bursty);

    expect($band)->not->toBeNull()
        ->and($band->mean)->toBe(100.0);
    // n = 16, sum of squares = 8 x 6400 + 8 x 14400 = 166400: variance = (166400 - 160000) / 15.
    expect($band->deviation)->toBe(sqrt(6400.0 / 15.0), 'Week-to-week spread of the means would be 0, leaving only the floor.')
        ->and($rule->evaluate(120.0, $band, false))->toBe(Verdict::Ok, 'An ordinary burst stays inside.')
        ->and($rule->evaluate(170.0, $band, false))->toBe(Verdict::Breach);
});

test('tiny variation on a large series remains below the floor', function (): void {
    $rule = new BaselineRule(3.0, 3.0, 0.25);
    // Twelve observations a week around 987654321.5, differing by 1e-7.
    $week = [];
    for ($i = 0; $i < 12; ++$i) {
        $week[] = 987654321.5 + ($i % 2) * 1e-7;
    }
    $buckets = weeks(array_fill(0, 4, $week));
    $band = $rule->band($buckets);

    expect($band)->not->toBeNull()
        ->and($band->mean)->toEqualWithDelta(987654321.5, 1e-6)
        ->and($band->deviation)->toBe(0.25, 'The real variation is smaller than the configured floor.')
        ->and($rule->band(weeks(array_fill(0, 4, [\INF]))))->toBeNull('A non-finite week is not a sample.');
});

test('weeks whose pooled moment overflows give no band', function (): void {
    $rule = new BaselineRule(3.0, 3.0, 1.0);
    // Each moment is finite and usable; their pooled moment is not.
    $week = new HourBucket(1, 1.0e308, 1.0e308);
    expect($week->isUsable())->toBeTrue();

    expect($rule->band(array_fill(0, 4, $week)))->toBeNull()
        ->and($rule->evaluate(1.0e308, $rule->band(array_fill(0, 4, $week)), false))->toBe(Verdict::Unknown);
});

dataset('bands without width', function (): iterable {
    yield 'zero deviation' => [100.0, 0.0];
    yield 'negative deviation' => [100.0, -1.0];
    yield 'infinite deviation' => [100.0, \INF];
    yield 'not-a-number mean' => [\NAN, 1.0];
    yield 'infinite mean' => [-\INF, 1.0];
});

test('a band needs a finite mean and a positive finite deviation', function (float $mean, float $deviation): void {
    $this->expectException(InvalidRule::class);
    $this->expectExceptionMessage('A baseline band needs a finite mean and a finite deviation greater than zero.');

    new BaselineBand($mean, $deviation);
})->with('bands without width');

test('minimum samples count weeks not observations', function (): void {
    $rule = new BaselineRule(3.0, 3.0, 1.0);

    // Three weeks of 12 observations each is still three weeks.
    expect($rule->band(weeks(array_fill(0, 3, array_fill(0, 12, 100.0)))))->toBeNull();
    // An empty bucket is no week.
    expect($rule->band([...weeks([100.0, 100.0, 100.0]), new HourBucket(0, 0.0, 0.0)]))->toBeNull();
    // n must reach 2 too, which any two usable weeks give.
    expect((new BaselineRule(3.0, 3.0, 1.0, minSamples: 2))->band(weeks([100.0, 100.0])))->not->toBeNull();
});

dataset('directions', function (): iterable {
    // Band from FOUR_WEEKS: mean 100, deviation about 11.547, k = 2: about 76.9 to 123.1.
    yield 'both: far above' => [BaselineDirection::Both, 130.0, Verdict::Breach];
    yield 'both: far below' => [BaselineDirection::Both, 70.0, Verdict::Breach];
    yield 'both: inside' => [BaselineDirection::Both, 100.0, Verdict::Ok];
    yield 'above: far above' => [BaselineDirection::Above, 130.0, Verdict::Breach];
    yield 'above: far below is ok' => [BaselineDirection::Above, 70.0, Verdict::Ok];
    yield 'above: zero is ok' => [BaselineDirection::Above, 0.0, Verdict::Ok];
    yield 'below: far below' => [BaselineDirection::Below, 70.0, Verdict::Breach];
    yield 'below: far above is ok' => [BaselineDirection::Below, 130.0, Verdict::Ok];
});

test('direction chooses the breaching sides', function (BaselineDirection $direction, float $value, Verdict $expected): void {
    $rule = new BaselineRule(2.0, 2.0, 0.5, direction: $direction);

    expect($rule->evaluate($value, $rule->band(weeks(FOUR_WEEKS)), false))->toBe($expected);
})->with('directions');

test('two sided is the default', function (): void {
    expect((new BaselineRule(2.0, 2.0, 0.5))->direction)->toBe(BaselineDirection::Both)
        ->and(BaselineRule::DEFAULT_DIRECTION)->toBe(BaselineDirection::Both)
        ->and(array_map(static fn(BaselineDirection $d): string => $d->value, BaselineDirection::cases()))->toBe(['above', 'below', 'both']);
});

test('an open incident clears only inside the clear band', function (): void {
    // Trigger at 3 deviations, clear at 1: with the floor of 1 on a flat 100, breach above 103, clear below 101.
    $rule = new BaselineRule(3.0, 1.0, 1.0);
    $band = $rule->band(weeks([100.0, 100.0, 100.0, 100.0]));
    expect($band)->not->toBeNull();

    expect($rule->evaluate(103.5, $band, true))->toBe(Verdict::Breach)
        ->and($rule->evaluate(102.0, $band, true))->toBe(Verdict::Hold, 'Between the bands an open incident holds.')
        ->and($rule->evaluate(101.0, $band, true))->toBe(Verdict::Hold, 'The clear edge itself holds.')
        ->and($rule->evaluate(100.5, $band, true))->toBe(Verdict::Ok)
        ->and($rule->evaluate(98.0, $band, true))->toBe(Verdict::Hold, 'Two-sided: the lower clear edge holds too.')
        ->and($rule->evaluate(102.0, $band, false))->toBe(Verdict::Ok, 'With no incident, anything inside the trigger band is ok.');

    // One-sided rules clear on their own side only.
    $above = new BaselineRule(3.0, 1.0, 1.0, direction: BaselineDirection::Above);
    expect($above->evaluate(50.0, $band, true))->toBe(Verdict::Ok)
        ->and($above->evaluate(102.0, $band, true))->toBe(Verdict::Hold);
    $below = new BaselineRule(3.0, 1.0, 1.0, direction: BaselineDirection::Below);
    expect($below->evaluate(150.0, $band, true))->toBe(Verdict::Ok)
        ->and($below->evaluate(98.0, $band, true))->toBe(Verdict::Hold);
});

test('hysteresis and for cycles use the shared state machine', function (): void {
    // A rate oscillating between 102 and 104 around the 103 trigger edge opens one incident and never recovers.
    $rule = new BaselineRule(3.0, 1.0, 1.0, forCycles: 2);
    $band = $rule->band(weeks([100.0, 100.0, 100.0, 100.0]));
    expect($band)->not->toBeNull();
    $state = new RuleState();
    $transitions = [];
    foreach ([104.0, 102.0, 104.0, 104.0, 102.0, 104.0, 102.0, 100.0, 100.0] as $i => $value) {
        $transitions[] = $state->advanceAt($rule->evaluate($value, $band, $state->isOpen()), $rule, 1000 + $i)->name;
    }

    expect($transitions)->toBe(['None', 'None', 'None', 'Opened', 'None', 'None', 'None', 'None', 'Recovered']);
});

test('the deciding edge is the side the rate is on', function (): void {
    $rule = new BaselineRule(3.0, 1.0, 1.0);
    $band = $rule->band(weeks([100.0, 100.0, 100.0, 100.0]));
    expect($band)->not->toBeNull();

    expect($rule->triggerEdge(110.0, $band))->toBe(103.0)
        ->and($rule->triggerEdge(90.0, $band))->toBe(97.0)
        ->and($rule->clearEdge(100.5, $band))->toBe(101.0)
        ->and($rule->clearEdge(99.5, $band))->toBe(99.0);
    $above = new BaselineRule(3.0, 1.0, 1.0, direction: BaselineDirection::Above);
    expect($above->triggerEdge(50.0, $band))->toBe(103.0)
        ->and($above->clearEdge(50.0, $band))->toBe(101.0);
    $below = new BaselineRule(3.0, 1.0, 1.0, direction: BaselineDirection::Below);
    expect($below->triggerEdge(150.0, $band))->toBe(97.0)
        ->and($below->clearEdge(150.0, $band))->toBe(99.0);
});

dataset('invalid rules', function (): iterable {
    yield 'zero multiplier' => [['deviations' => 0.0]];
    yield 'negative multiplier' => [['deviations' => -1.0]];
    yield 'infinite multiplier' => [['deviations' => \INF]];
    yield 'clear wider than trigger' => [['clearDeviations' => 3.5]];
    yield 'zero clear' => [['clearDeviations' => 0.0]];
    yield 'NaN clear' => [['clearDeviations' => \NAN]];
    yield 'zero floor' => [['deviationFloor' => 0.0]];
    yield 'negative floor' => [['deviationFloor' => -0.1]];
    yield 'infinite floor' => [['deviationFloor' => \INF]];
    yield 'one sample' => [['minSamples' => 1]];
    yield 'more samples than history' => [['minSamples' => BaselineRule::HISTORY_WEEKS + 1]];
    yield 'zero for_cycles' => [['forCycles' => 0]];
});

test('a rule the form cannot write is refused', function (array $override): void {
    $arguments = ['deviations' => 3.0, 'clearDeviations' => 3.0, 'deviationFloor' => 1.0, ...$override];

    $this->expectException(InvalidRule::class);
    new BaselineRule(...$arguments);
})->with('invalid rules');

test('the clear multiplier may equal the trigger', function (): void {
    // No gap: like a threshold rule whose clear threshold equals its trigger.
    $rule = new BaselineRule(2.0, 2.0, 1.0, minSamples: 2);
    $band = $rule->band(weeks([100.0, 100.0]));
    expect($band)->not->toBeNull();

    expect($rule->evaluate(102.0, $band, true))->toBe(Verdict::Hold)
        ->and($rule->evaluate(101.9, $band, true))->toBe(Verdict::Ok)
        ->and((new RuleState())->advanceAt(Verdict::Ok, $rule, 1))->toBe(Transition::None);
});
