<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\ThresholdRule;

use Kadupul\Alerting\Domain\Evaluation\Verdict;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\InvalidRule;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

dataset('boundaries', function (): iterable {
    // [comparator, trigger, clear, value, open, verdict when closed, verdict when open]
    yield 'gt at trigger does not breach' => [Comparator::GreaterThan, 90.0, 80.0, 90.0, false, Verdict::Ok, Verdict::Hold];
    yield 'ge at trigger breaches' => [Comparator::GreaterOrEqual, 90.0, 80.0, 90.0, false, Verdict::Breach, Verdict::Breach];
    yield 'lt at trigger does not breach' => [Comparator::LessThan, 10.0, 20.0, 10.0, false, Verdict::Ok, Verdict::Hold];
    yield 'le at trigger breaches' => [Comparator::LessOrEqual, 10.0, 20.0, 10.0, false, Verdict::Breach, Verdict::Breach];
    yield 'gt past trigger' => [Comparator::GreaterThan, 90.0, 80.0, 90.5, false, Verdict::Breach, Verdict::Breach];
    yield 'lt past trigger' => [Comparator::LessThan, 10.0, 20.0, 9.5, false, Verdict::Breach, Verdict::Breach];
});

test('trigger side uses the comparator exactly', function (Comparator $c, float $trigger, float $clear, float $value, bool $open, Verdict $closedVerdict, Verdict $openVerdict): void {
    $rule = new ThresholdRule($c, $trigger, $clear, 1);

    expect($rule->evaluate($value, false))->toBe($closedVerdict)
        ->and($rule->evaluate($value, true))->toBe($openVerdict);
})->with('boundaries');

test('clear side is strict', function (): void {
    $gt = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);
    expect($gt->evaluate(80.0, true))->toBe(Verdict::Hold, 'value == clear holds an open incident')
        ->and($gt->evaluate(79.9, true))->toBe(Verdict::Ok);

    $lt = new ThresholdRule(Comparator::LessThan, 10.0, 20.0, 1);
    expect($lt->evaluate(20.0, true))->toBe(Verdict::Hold)
        ->and($lt->evaluate(20.1, true))->toBe(Verdict::Ok);
});

test('between thresholds is ok when no incident is open', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);

    expect($rule->evaluate(85.0, false))->toBe(Verdict::Ok)
        ->and($rule->evaluate(85.0, true))->toBe(Verdict::Hold);
});

test('missing and non finite values are unknown', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1);

    foreach ([null, NAN, INF, -INF] as $value) {
        expect($rule->evaluate($value))->toBe(Verdict::Unknown, var_export($value, true))
            ->and($rule->evaluate($value, true))->toBe(Verdict::Unknown);
    }
});

test('clear may equal trigger', function (): void {
    $rule = new ThresholdRule(Comparator::GreaterOrEqual, 90.0, 90.0, 1);

    expect($rule->evaluate(90.0, true))->toBe(Verdict::Breach)
        ->and($rule->evaluate(89.0, true))->toBe(Verdict::Ok);
});

dataset('invalid rules', function (): iterable {
    yield 'gt clear above trigger' => [Comparator::GreaterThan, 90.0, 95.0, 1];
    yield 'ge clear above trigger' => [Comparator::GreaterOrEqual, 90.0, 90.5, 1];
    yield 'lt clear below trigger' => [Comparator::LessThan, 10.0, 5.0, 1];
    yield 'le clear below trigger' => [Comparator::LessOrEqual, 10.0, 9.0, 1];
    yield 'zero for_cycles' => [Comparator::GreaterThan, 90.0, 80.0, 0];
    yield 'negative for_cycles' => [Comparator::GreaterThan, 90.0, 80.0, -1];
    yield 'NaN trigger' => [Comparator::GreaterThan, NAN, 80.0, 1];
    yield 'INF clear' => [Comparator::GreaterThan, 90.0, -INF, 1];
});

test('constructor rejects clear beyond trigger and bad cycles', function (Comparator $c, float $trigger, float $clear, int $cycles): void {
    $this->expectException(InvalidRule::class);

    new ThresholdRule($c, $trigger, $clear, $cycles);
})->with('invalid rules');

test('comparators parse from their stored names', function (): void {
    expect(Comparator::from('gt'))->toBe(Comparator::GreaterThan)
        ->and(Comparator::from('ge'))->toBe(Comparator::GreaterOrEqual)
        ->and(Comparator::from('lt'))->toBe(Comparator::LessThan)
        ->and(Comparator::from('le'))->toBe(Comparator::LessOrEqual);
});
