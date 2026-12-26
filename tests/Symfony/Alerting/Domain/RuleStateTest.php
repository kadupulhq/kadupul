<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\RuleState;

use Kadupul\Alerting\Domain\Evaluation\InvalidRuleState;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Evaluation\Verdict;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

beforeEach(function (): void {
    $this->time = 1000;
});

/** Counts one verdict from the next, newer observation. */
function feed(RuleState $state, Verdict $verdict, ThresholdRule $rule): Transition
{
    return $verdict === Verdict::Unknown ? $state->markUnknown() : $state->advanceAt($verdict, $rule, ++test()->time);
}

/** Feed values through evaluate() and advanceAt(), the way the evaluator does. */
function step(RuleState $state, ThresholdRule $rule, ?float $value): Transition
{
    return feed($state, $rule->evaluate($value, $state->isOpen()), $rule);
}

test('breach opens only after for cycles', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 3);
    $state = new RuleState();

    expect(feed($state, Verdict::Breach, $rule))->toBe(Transition::None)
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::None)
        ->and($state->isOpen())->toBeFalse()
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::Opened)
        ->and($state->isOpen())->toBeTrue()
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::None);
});

test('an ok verdict resets the breach run', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2);
    $state = new RuleState();

    feed($state, Verdict::Breach, $rule);
    feed($state, Verdict::Ok, $rule);

    expect(feed($state, Verdict::Breach, $rule))->toBe(Transition::None)
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::Opened);
});

test('hysteresis holds open between clear and trigger', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    $state = new RuleState();

    expect(step($state, $rule, 95.0))->toBe(Transition::Opened)
        ->and(step($state, $rule, 85.0))->toBe(Transition::None)
        ->and($state->isOpen())->toBeTrue()
        ->and(step($state, $rule, 70.0))->toBe(Transition::Recovered)
        ->and($state->isOpen())->toBeFalse();
});

test('recovery needs for cycles consecutive ok verdicts', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2);
    $state = new RuleState();
    feed($state, Verdict::Breach, $rule);
    feed($state, Verdict::Breach, $rule);

    expect(step($state, $rule, 70.0))->toBe(Transition::None);
    // A value between the thresholds holds the counters rather than resetting them.
    expect(step($state, $rule, 85.0))->toBe(Transition::None)
        ->and(step($state, $rule, 70.0))->toBe(Transition::Recovered);
});

test('flapping around threshold opens once', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    $state = new RuleState();
    $transitions = [];

    foreach ([91.0, 89.0, 91.0, 89.0, 91.0] as $value) {
        $transitions[] = step($state, $rule, $value);
    }

    expect(count(array_filter($transitions, static fn(Transition $t): bool => $t === Transition::Opened)))->toBe(1)
        ->and($transitions)->not->toContain(Transition::Recovered);
});

test('unknown never recovers an open incident', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    $state = new RuleState();
    step($state, $rule, 95.0);

    expect(step($state, $rule, null))->toBe(Transition::BecameUnknown)
        ->and($state->isOpen())->toBeTrue();
    // Still unknown: reported once, not on every cycle.
    expect(step($state, $rule, null))->toBe(Transition::None)
        ->and($state->isOpen())->toBeTrue();
    // Unknown did not count as ok, but for_cycles is 1, so one real ok recovers.
    expect(step($state, $rule, 70.0))->toBe(Transition::Recovered);
});

test('unknown leaves counters and closed state alone', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2);
    $state = new RuleState();

    feed($state, Verdict::Breach, $rule);
    expect($state->markUnknown())->toBe(Transition::None)
        ->and($state->isUnknown())->toBeFalse('Only an open incident is marked unknown.')
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::Opened);
});

/** @return array{RuleState, ThresholdRule} */
function openIncident(int $forCycles): array
{
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, $forCycles);
    $state = new RuleState();
    for ($i = 0; $i < $forCycles; ++$i) {
        feed($state, Verdict::Breach, $rule);
    }
    expect($state->isOpen())->toBeTrue();

    return [$state, $rule];
}

test('a breach resets the recovery run', function (): void {
    [$state, $rule] = openIncident(2);

    expect(feed($state, Verdict::Ok, $rule))->toBe(Transition::None)
        ->and(feed($state, Verdict::Breach, $rule))->toBe(Transition::None)
        ->and(feed($state, Verdict::Ok, $rule))->toBe(Transition::None)
        ->and($state->isOpen())->toBeTrue()
        ->and(feed($state, Verdict::Ok, $rule))->toBe(Transition::Recovered);
});

test('unknown neither counts as ok nor resets the recovery run', function (): void {
    // ADR 0011 decision 4: unknown does not change the consecutive counters.
    [$state, $rule] = openIncident(2);

    expect(feed($state, Verdict::Ok, $rule))->toBe(Transition::None)
        ->and($state->markUnknown())->toBe(Transition::BecameUnknown)
        ->and($state->consecutiveOks())->toBe(1)
        ->and(feed($state, Verdict::Ok, $rule))->toBe(Transition::Recovered);
});

test('a hold ends an unknown run', function (): void {
    [$state, $rule] = openIncident(2);

    expect($state->markUnknown())->toBe(Transition::BecameUnknown)
        ->and(feed($state, Verdict::Hold, $rule))->toBe(Transition::None)
        ->and($state->markUnknown())->toBe(Transition::BecameUnknown);
});

test('an observation not newer than the last counted is ignored', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2);
    $state = new RuleState();

    expect($state->isNewer(100))->toBeTrue()
        ->and($state->advanceAt(Verdict::Breach, $rule, 100))->toBe(Transition::None)
        ->and($state->lastObservedAt())->toBe(100)
        ->and($state->isNewer(100))->toBeFalse()
        ->and($state->advanceAt(Verdict::Breach, $rule, 100))->toBe(Transition::None)
        ->and($state->advanceAt(Verdict::Breach, $rule, 99))->toBe(Transition::None)
        ->and($state->consecutiveBreaches())->toBe(1)
        ->and($state->lastObservedAt())->toBe(100);
    expect($state->advanceAt(Verdict::Breach, $rule, 101))->toBe(Transition::Opened);
});

test('unknown leaves the last observation time', function (): void {
    $state = new RuleState(true, 1, 0, false, 100);

    $state->markUnknown();

    expect($state->lastObservedAt())->toBe(100);
});

test('an unknown verdict needs mark unknown not an observation time', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    $state = new RuleState();

    try {
        $state->advanceAt(Verdict::Unknown, $rule, 100);
        $this->fail('An unknown verdict was counted as an observation.');
    } catch (\InvalidArgumentException) {
        expect($state->lastObservedAt())->toBeNull();
    }
});

test('counters saturate instead of overflowing the column', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    $state = new RuleState(true, RuleState::COUNTER_LIMIT, 0, false, 100);

    expect($state->advanceAt(Verdict::Breach, $rule, 101))->toBe(Transition::None)
        ->and($state->consecutiveBreaches())->toBe(RuleState::COUNTER_LIMIT)
        ->and($state->lastObservedAt())->toBe(101);
});

test('equality compares every field', function (): void {
    $state = new RuleState(true, 2, 0, true, 100);

    expect($state->equals(new RuleState(true, 2, 0, true, 100)))->toBeTrue()
        ->and($state->equals(new RuleState(true, 2, 0, false, 100)))->toBeFalse()
        ->and($state->equals(new RuleState(true, 3, 0, true, 100)))->toBeFalse()
        ->and($state->equals(new RuleState(true, 2, 0, true, 101)))->toBeFalse()
        ->and($state->equals(new RuleState(false, 2, 0, false, 100)))->toBeFalse()
        ->and((new RuleState(true, 0, 1, false, 100))->equals(new RuleState(true, 0, 2, false, 100)))->toBeFalse();
});

dataset('impossible states', function (): iterable {
    yield 'negative breach count' => [false, -1, 0, false, 100];
    yield 'negative ok count' => [true, 0, -1, false, 100];
    yield 'breach count above the column' => [true, RuleState::COUNTER_LIMIT + 1, 0, false, 100];
    yield 'ok count above the column' => [true, 0, RuleState::COUNTER_LIMIT + 1, false, 100];
    yield 'closed with an ok run' => [false, 0, 1, false, 100];
    yield 'unknown while closed' => [false, 0, 0, true, 100];
    yield 'breach and ok runs at once' => [true, 1, 1, false, 100];
    yield 'open with no observation' => [true, 1, 0, false, null];
    yield 'counted with no observation' => [false, 1, 0, false, null];
    yield 'negative observation time' => [false, 0, 0, false, -1];
});

test('refuses a state no verdict sequence can reach', function (bool $open, int $breaches, int $oks, bool $unknown, ?int $lastObservedAt): void {
    $this->expectException(InvalidRuleState::class);
    new RuleState($open, $breaches, $oks, $unknown, $lastObservedAt);
})->with('impossible states');
