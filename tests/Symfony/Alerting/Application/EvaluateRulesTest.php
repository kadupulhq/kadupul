<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Application\EvaluateRules;

use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\Port\BaselinePruneFailed;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Domain\Rule\BaselineDirection;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Tests\Alerting\Fakes\InMemoryBaselineSource;
use Kadupul\Tests\Alerting\Fakes\InMemoryEvaluationCursor;
use Kadupul\Tests\Alerting\Fakes\InMemoryIncidentRepository;
use Kadupul\Tests\Alerting\Fakes\InMemoryNotificationQueue;
use Kadupul\Tests\Alerting\Fakes\InMemoryRateSource;
use Kadupul\Tests\Alerting\Fakes\InMemoryRuleRepository;
use Kadupul\Tests\Alerting\Fakes\InMemoryRuleStateStore;
use Kadupul\Tests\Alerting\Fakes\InMemoryTransactionRunner;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Symfony\Component\Clock\MockClock;

const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->rates = new InMemoryRateSource(clock: $this->clock);
    $this->baselines = new InMemoryBaselineSource();
    $this->states = new InMemoryRuleStateStore();
    $this->incidents = new InMemoryIncidentRepository();
    $this->notifications = new InMemoryNotificationQueue($this->incidents);
    $this->rules = new InMemoryRuleRepository($this->states, $this->incidents);
    $this->logger = new RecordingLogger();
    $this->cursor = new InMemoryEvaluationCursor();
    $this->transactions = new InMemoryTransactionRunner($this->states, $this->incidents, $this->notifications);
});

function evaluator(): EvaluateRules
{
    return new EvaluateRules(test()->rates, test()->baselines, test()->rules, test()->states, test()->incidents, test()->notifications, test()->cursor, new MockClockAdapter(test()->clock), test()->transactions, test()->logger);
}

function rule(int $id, Comparator $comparator = Comparator::GreaterThan, float $trigger = 90.0, float $clear = 80.0, int $forCycles = 1): AlertRule
{
    return new AlertRule($id, new SeriesKey(100 + $id, 'traffic_in'), new ThresholdRule($comparator, $trigger, $clear, $forCycles));
}

test('inactive when rate source unavailable', function (): void {
    $this->rates->available = false;
    $this->rules->add(rule(1), rule(2));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));

    $report = evaluator()(10, 30.0);

    expect($report->inactiveReason)->toBe(EvaluateRules::RATE_SOURCE_UNAVAILABLE)
        ->toBe('rate_source_unavailable')
        ->and($report->evaluated)->toBe(0)
        ->and($report->skipped)->toBe(0)
        ->and($this->states->saved)->toBe([], 'An inactive source must write no rule state.')
        ->and($this->incidents->events)->toBe([])
        ->and($this->rates->requests)->toBe([], 'No rate is read while the source is unavailable.')
        ->and($this->baselines->prunes)->toBe([], 'An inactive run removes no history either.');
    expect($this->cursor->position())->toBe(0);
});

test('missing row is unknown not zero', function (): void {
    // A missing rate read as 0 would breach "lt 1" at once and open an incident.
    $this->rules->add(rule(1, Comparator::LessThan, 1.0, 2.0));
    // An open incident with counters: unknown must neither close it nor reset them.
    $this->rules->add(rule(2));
    $this->states->states[2] = new RuleState(open: true, consecutiveOks: 1, lastObservedAt: NOW - 900);

    $report = evaluator()(10, 30.0);

    expect($report->inactiveReason)->toBeNull()
        ->and($report->evaluated)->toBe(2)
        ->and($this->incidents->events)->toBe([]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'An unknown verdict that changes nothing writes no state.');
    expect($this->states->states[2]->isOpen())->toBeTrue()
        ->and($this->states->states[2]->isUnknown())->toBeTrue()
        ->and($this->states->states[2]->consecutiveOks())->toBe(1);
});

test('a stale observation is unknown', function (): void {
    $this->rules->add(rule(1, Comparator::LessThan, 1.0, 2.0));
    $series = new SeriesKey(101, 'traffic_in');

    // Older than two intervals of a 300-second step: not fresh.
    $this->rates->put($series, new Observation(0.0, NOW - 601, 300));
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);

    // Exactly two intervals old is still fresh.
    $this->rates->put($series, new Observation(0.0, NOW - 600, 300));
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW - 600]]);
});

test('the same observation time counts once', function (): void {
    $this->rules->add(rule(1, forCycles: 2));
    $series = new SeriesKey(101, 'traffic_in');
    $this->rates->put($series, new Observation(95.0, NOW - 10, 300));

    $first = evaluator()(10, 30.0);
    $second = evaluator()(10, 30.0);

    expect([$first->evaluated, $first->skipped])->toBe([1, 0])
        ->and([$second->evaluated, $second->skipped])->toBe([0, 1])
        ->and($this->states->states[1]->consecutiveBreaches())->toBe(1, 'One sample must not count twice.')
        ->and($this->states->states[1]->lastObservedAt())->toBe(NOW - 10)
        ->and($this->incidents->events)->toBe([]);

    // An older observation, such as one replayed after recovery, is ignored too.
    $this->rates->put($series, new Observation(95.0, NOW - 20, 300));
    evaluator()(10, 30.0);
    expect($this->states->states[1]->consecutiveBreaches())->toBe(1);

    $this->rates->put($series, new Observation(95.0, NOW, 300));
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW]]);
});

test('recovery closes the incident', function (): void {
    $this->rules->add(rule(1));
    $series = new SeriesKey(101, 'traffic_in');
    $this->rates->put($series, new Observation(95.0, NOW - 300, 300));
    evaluator()(10, 30.0);
    $this->rates->put($series, new Observation(85.0, NOW - 200, 300));
    evaluator()(10, 30.0);
    $this->rates->put($series, new Observation(70.0, NOW - 100, 300));
    evaluator()(10, 30.0);

    expect($this->incidents->events)->toBe([['open', 1, NOW - 300], ['close', 1, NOW - 100]]);
});

test('rules sharing a series read it once', function (): void {
    $series = new SeriesKey(101, 'traffic_in');
    $this->rules->add(
        new AlertRule(1, $series, new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1)),
        new AlertRule(2, $series, new ThresholdRule(Comparator::LessThan, 10.0, 20.0, 1)),
    );
    $this->rates->put($series, new Observation(95.0, NOW, 300));

    evaluator()(10, 30.0);

    expect($this->rates->requests)->toBe([['101:traffic_in']])
        ->and($this->incidents->events)->toBe([['open', 1, NOW]]);
});

test('budget stops batch and resumes next run by rule id', function (): void {
    // Ids are not contiguous: the cursor is an id, not an offset.
    foreach ([3, 5, 8, 13, 21] as $id) {
        $this->rules->add(rule($id));
    }
    // Each batch read costs 0.6 s against a 1 s budget, checked between batches.
    $this->rates = new InMemoryRateSource(clock: $this->clock, secondsPerRead: 0.6);

    $first = evaluator()(2, 1.0);

    expect($first->evaluated)->toBe(4, 'Two batches fit: the budget is checked between batches.')
        ->and($this->rates->requests)->toBe([['103:traffic_in', '105:traffic_in'], ['108:traffic_in', '113:traffic_in']])
        ->and($this->cursor->position())->toBe(13);

    $second = evaluator()(2, 1.0);

    expect($second->evaluated)->toBe(1)
        ->and($this->cursor->position())->toBe(0, 'A completed pass starts the next run from the first rule.')
        ->and($this->rates->requests)->toBe([['103:traffic_in', '105:traffic_in'], ['108:traffic_in', '113:traffic_in'], ['121:traffic_in']], 'No rule is evaluated twice across calls.');

    evaluator()(2, 1.0);
    expect($this->rates->requests[3])->toBe(['103:traffic_in', '105:traffic_in'])
        ->and($this->rates->requests[4])->toBe(['108:traffic_in', '113:traffic_in'])
        ->and($this->rates->requests)->toHaveCount(5);
});

test('an exactly full last batch ends the pass', function (): void {
    $this->rules->add(rule(1), rule(2));

    $report = evaluator()(2, 30.0);

    expect($report->evaluated)->toBe(2)
        ->and($this->cursor->position())->toBe(0)
        ->and($this->rates->requests)->toBe([['101:traffic_in', '102:traffic_in']]);
});

test('an expired budget on the last full batch does not waste the next poll', function (): void {
    $this->rules->add(rule(1), rule(2));
    $this->rates = new InMemoryRateSource(clock: $this->clock, secondsPerRead: 1.1);

    expect(evaluator()(2, 1.0)->evaluated)->toBe(2)
        ->and($this->cursor->position())->toBe(2)
        ->and(evaluator()(2, 30.0)->evaluated)->toBe(2)
        ->and($this->cursor->position())->toBe(0)
        ->and($this->rates->requests)->toHaveCount(2, 'Each invocation visits the rules once.');
});

test('an empty repository with a stale cursor terminates', function (): void {
    $this->cursor->moveTo(99);
    expect(evaluator()(2, 30.0)->evaluated)->toBe(0)
        ->and($this->cursor->position())->toBe(0)
        ->and($this->rates->requests)->toBe([]);
});

test('invalid limits are refused before any read', function (): void {
    foreach ([[0, 1.0], [1, -1.0], [1, NAN], [1, INF]] as [$batch, $budget]) {
        try {
            evaluator()($batch, $budget);
            $this->fail('Accepted batch ' . $batch . ' and budget ' . $budget);
        } catch (\InvalidArgumentException) {
            expect($this->rates->requests)->toBe([]);
        }
    }
});

test('an unchanged unknown writes no state', function (): void {
    $this->rules->add(rule(1));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 900);

    evaluator()(10, 30.0);
    expect($this->states->saved)->toBe([1], 'Becoming unknown is a change and is saved once.')
        ->and($this->states->states[1]->isUnknown())->toBeTrue();

    $report = evaluator()(10, 30.0);
    expect($report->evaluated)->toBe(1)
        ->and($this->states->saved)->toBe([1], 'A rule that stays unknown is not written again.')
        ->and($this->transactions->committed)->toBe(1);
});

test('a rate source failure propagates instead of reading as unknown', function (): void {
    $this->rules->add(rule(1));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 900);
    $this->cursor->moveTo(0);
    $this->rates->failure = new \RuntimeException('dsstats read failed');

    expect(fn() => evaluator()(10, 30.0))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('dsstats read failed');
    }, message: 'A failed rate read was not reported.');
    expect($this->states->saved)->toBe([])
        ->and($this->states->states[1]->isUnknown())->toBeFalse('A failed read is not an unknown verdict.')
        ->and($this->incidents->events)->toBe([])
        ->and($this->cursor->position())->toBe(0);
});

test('a failed incident write leaves the rule state as it was', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->incidents->failure = new \RuntimeException('incident insert failed');

    expect(fn() => evaluator()(10, 30.0))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('incident insert failed');
    }, message: 'A failed incident write was not reported.');
    // The state was saved first, inside the same transaction, and rolled back with it.
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);
    expect($this->incidents->events)->toBe([])
        ->and($this->transactions->committed)->toBe(0);

    $this->incidents->failure = null;
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW]], 'The same observation opens the incident on the retry.');
});

test('an orphaned rule ends its incident as orphaned and forgets its state', function (): void {
    $this->rules->add(rule(1), rule(2));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 900);
    $this->incidents->active[1] = true;
    $this->rules->orphaned = [1];
    $this->rates->put(new SeriesKey(102, 'traffic_in'), new Observation(95.0, NOW, 300));

    $report = evaluator()(10, 30.0);

    expect($report->orphaned)->toBe(1)
        ->and($this->incidents->events)->toBe([['orphan', 1, NOW], ['open', 2, NOW]]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);
    expect($this->transactions->committed)->toBe(2, 'One transaction for the orphans, one for rule 2.')
        ->and(array_column($this->incidents->events, 0))->not->toInclude('close', 'An orphaned incident is not a recovery.');
});

test('an observation too far ahead of the clock is unknown', function (): void {
    $this->rules->add(rule(1));
    $series = new SeriesKey(101, 'traffic_in');

    $this->rates->put($series, new Observation(95.0, NOW + 61, 300));
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);

    $this->rates->put($series, new Observation(95.0, NOW + 60, 300));
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW + 60]]);
});

test('an unreadable state row skips only its rule across a cursor wrap', function (): void {
    foreach ([1, 2, 3, 4, 5] as $id) {
        $this->rules->add(rule($id));
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(95.0, NOW, 300));
    }
    $this->states->unreadable[3] = 'consecutive_oks is set on a closed rule.';

    // A zero budget runs one batch of two per call, so the pass takes three calls.
    $reports = [];
    $positions = [];
    foreach (range(1, 4) as $call) {
        $reports[] = evaluator()(2, 0.0);
        $positions[] = $this->cursor->position();
    }

    expect($positions)->toBe([2, 4, 0, 2], 'The cursor passes rule 3 and wraps.')
        ->and(array_map(static fn($r): array => [$r->evaluated, $r->failed], $reports))->toBe([[2, 0], [1, 1], [1, 0], [0, 0]])
        ->and($reports[3]->skipped)->toBe(2, 'After the wrap rules 1 and 2 run again; their observation was already counted.')
        ->and(array_column($this->incidents->events, 1))->toBe([1, 2, 4, 5]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(3, $this->states->states, 'The unreadable row is left for an operator, not overwritten.');
    expect($this->states->unreadable[3])->toBe('consecutive_oks is set on a closed rule.')
        ->and($this->logger->records)->toBe([['level' => 'warning', 'message' => 'Alert rule {rule} was skipped: {reason}', 'context' => ['rule' => 3, 'reason' => 'consecutive_oks is set on a closed rule.']]]);

    // The next pass reaches it again and still skips only it.
    expect(evaluator()(2, 0.0)->failed)->toBe(1)
        ->and($this->logger->records)->toHaveCount(2);
});

test('an unreadable rule row is skipped and the pass finishes', function (): void {
    $this->rules->add(rule(1), rule(3));
    $this->rules->unusable[2] = 'comparator is not one the rule form writes.';
    foreach ([1, 3] as $id) {
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(95.0, NOW, 300));
    }

    // A zero budget stops after the first batch, which ends with the unusable rule.
    $first = evaluator()(2, 0.0);
    expect([$first->evaluated, $first->failed])->toBe([1, 1])
        ->and($this->cursor->position())->toBe(2, 'The cursor moves past the unusable rule.')
        ->and($this->logger->records[0]['context']['rule'])->toBe(2);

    $second = evaluator()(2, 0.0);
    expect([$second->evaluated, $second->failed])->toBe([1, 0])
        ->and($this->cursor->position())->toBe(0)
        ->and($this->rates->requests)->toBe([['101:traffic_in'], ['103:traffic_in']], 'An unusable rule asks for no rate.');
});

test('a batch of only unreadable rules reads no rate and still moves the cursor', function (): void {
    $this->rules->add(rule(3));
    $this->rules->unusable[1] = 'comparator is not one the rule form writes.';
    $this->rules->unusable[2] = 'for_cycles is not one the rule form writes.';
    $this->rates->put(new SeriesKey(103, 'traffic_in'), new Observation(95.0, NOW, 300));

    // A zero budget stops after the first batch, which holds only the two unusable rules.
    $first = evaluator()(2, 0.0);
    expect([$first->evaluated, $first->skipped, $first->failed])->toBe([0, 0, 2])
        ->and($this->rates->requests)->toBe([], 'A batch with nothing to evaluate asks for no rate.')
        ->and($this->cursor->position())->toBe(2)
        ->and(array_map(static fn(array $record): int => $record['context']['rule'], $this->logger->records))->toBe([1, 2])
        ->and($this->incidents->incidents)->toBe([]);

    $second = evaluator()(2, 0.0);
    expect([$second->evaluated, $second->failed])->toBe([1, 0])
        ->and($this->rates->requests)->toBe([['103:traffic_in']]);
});

test('an incident that disagrees with the state skips only that rule', function (): void {
    $this->rules->add(rule(1), rule(2));
    // Rule 1 has an active incident, but no state says so.
    $this->incidents->active[1] = true;
    foreach ([1, 2] as $id) {
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(95.0, NOW, 300));
    }

    $report = evaluator()(10, 30.0);

    expect([$report->evaluated, $report->failed])->toBe([1, 1]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'The state save was rolled back with the refused open.');
    expect($this->incidents->events)->toBe([['open', 2, NOW]])
        ->and($this->logger->records[0]['context']['rule'])->toBe(1)
        ->and($this->cursor->position())->toBe(0);

    expect(evaluator()(10, 30.0)->failed)->toBe(1, 'It stays skipped until the rows agree.');
});

test('more orphans than a batch are ended over several runs while rules still run', function (): void {
    $this->rules->add(rule(10));
    $this->rules->orphaned = [1, 2, 3, 4, 5];
    foreach ($this->rules->orphaned as $id) {
        $this->states->states[$id] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 900);
        $this->incidents->active[$id] = true;
    }

    $orphaned = [];
    foreach (range(1, 4) as $run) {
        $this->clock->sleep(300);
        $this->rates->put(new SeriesKey(110, 'traffic_in'), new Observation(50.0, $this->clock->now()->getTimestamp(), 300));
        $report = evaluator()(2, 30.0);
        $orphaned[] = $report->orphaned;
        expect($report->evaluated)->toBe(1, 'run ' . $run);
    }

    expect($orphaned)->toBe([2, 2, 1, 0])
        ->and($this->rules->orphanLimits)->toBe([2, 2, 2, 2], 'The batch size caps each run.')
        ->and($this->states->deleted)->toBe([[1, 2], [3, 4], [5]])
        ->and(array_column($this->incidents->events, 1))->toBe([1, 2, 3, 4, 5])
        ->and($this->incidents->active)->toBe([]);
});

test('an orphan with an unreadable state row is removed', function (): void {
    $this->rules->orphaned = [7];
    $this->states->unreadable[7] = 'is_unknown is neither 0 nor 1.';
    $this->incidents->active[7] = true;

    $report = evaluator()(10, 30.0);

    expect([$report->orphaned, $report->failed])->toBe([1, 0])
        ->and($this->states->unreadable)->toBe([])
        ->and($this->incidents->events)->toBe([['orphan', 7, NOW]])
        ->and(evaluator()(10, 30.0)->orphaned)->toBe(0);
});

/** @return list<array{int, Transition, float, float, string, int}> incident, kind, value, threshold, status, queued at */
function queued(): array
{
    return array_values(array_map(static fn(array $row): array => [$row['incident'], $row['kind'], $row['value'], $row['threshold'], $row['status'], $row['queued']], test()->notifications->rows));
}

test('an opened incident queues its notification in the same transaction', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.5, NOW - 10, 300));

    $report = evaluator()(10, 30.0);

    expect($report->evaluated)->toBe(1)
        ->and(queued())->toBe([[1, Transition::Opened, 95.5, 90.0, 'queued', NOW]], 'The trigger threshold decided it; queued at the clock.')
        ->and($this->transactions->committed)->toBe(1, 'State, incident and notification share one transaction.')
        ->and($this->rules->locked)->toBe([1], 'The rule is locked before its writes.');
});

test('a recovery queues a recovered notification with the clear threshold', function (): void {
    $this->rules->add(rule(1));
    $series = new SeriesKey(101, 'traffic_in');
    $this->rates->put($series, new Observation(95.0, NOW - 300, 300));
    evaluator()(10, 30.0);
    $this->rates->put($series, new Observation(70.0, NOW - 100, 300));
    evaluator()(10, 30.0);

    expect(queued())->toBe([[1, Transition::Opened, 95.0, 90.0, 'queued', NOW], [1, Transition::Recovered, 70.0, 80.0, 'queued', NOW]]);
});

test('a failed notification insert rolls back the state and the incident', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->notifications->failure = new \RuntimeException('notification insert failed');

    expect(fn() => evaluator()(10, 30.0))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('notification insert failed');
    }, message: 'A failed notification insert was not reported.');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);
    expect($this->incidents->events)->toBe([])
        ->and($this->incidents->active)->toBe([])
        ->and(queued())->toBe([])
        ->and($this->transactions->committed)->toBe(0);

    $this->notifications->failure = null;
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW]], 'The same observation opens and notifies on the retry.')
        ->and(queued())->toHaveCount(1);
});

test('becoming unknown queues no notification', function (): void {
    $this->rules->add(rule(1));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 900);
    $this->incidents->active[1] = true;

    evaluator()(10, 30.0);

    expect($this->states->states[1]->isUnknown())->toBeTrue()
        ->and(queued())->toBe([], 'An unknown series changes no incident, so nothing is queued.');
});

test('a rule deleted during the run writes nothing', function (): void {
    $this->rules->add(rule(1), rule(2));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->rates->put(new SeriesKey(102, 'traffic_in'), new Observation(95.0, NOW, 300));
    // Read by the batch, then deleted before its transaction began.
    $this->rules->deletedMidRun[1] = true;

    $report = evaluator()(10, 30.0);

    expect($this->rules->locked)->toBe([1, 2]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'No state is recreated for a deleted rule.');
    expect($this->incidents->events)->toBe([['open', 2, NOW]])
        ->and(queued())->toBe([[1, Transition::Opened, 95.0, 90.0, 'queued', NOW]], 'Only rule 2\'s incident 1 is notified.')
        ->and($report->evaluated)->toBe(1);
});

/** What DbalRuleStore::update() commits for another series or kind: the new row, no state, the incident orphaned. */
function moveRuleMidRun(AlertRule $moved): void
{
    test()->rules->beforeLock[$moved->id] = function () use ($moved): void {
        test()->rules->add($moved);
        unset(test()->states->states[$moved->id]);
        test()->incidents->orphan([$moved->id], NOW);
    };
}

test('a series change during the run leaves the rule able to alert again', function (): void {
    $this->rules->add(rule(1));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 300);
    $this->incidents->active[1] = true;
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    moveRuleMidRun(new AlertRule(1, new SeriesKey(201, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1)));

    $report = evaluator()(10, 30.0);

    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'No state from the old series is written over the edit.');
    expect($this->incidents->active)->toBe([])
        ->and(queued())->toBe([])
        ->and([$report->evaluated, $report->changed, $report->failed])->toBe([0, 1, 0], 'Left for the next run, not counted as unusable.');

    // The next run evaluates the new series from a fresh state and opens its incident.
    $this->clock->sleep(300);
    $this->rates->put(new SeriesKey(201, 'traffic_in'), new Observation(96.0, NOW + 300, 300));
    $next = evaluator()(10, 30.0);

    expect([$next->evaluated, $next->changed, $next->failed])->toBe([1, 0, 0])
        ->and(array_column($this->incidents->events, 0))->toBe(['orphan', 'open'])
        ->and(queued())->toBe([[2, Transition::Opened, 96.0, 90.0, 'queued', NOW + 300]]);
});

test('a series change one breach short opens nothing', function (): void {
    $this->rules->add(rule(1, forCycles: 2));
    $this->states->states[1] = new RuleState(consecutiveBreaches: 1, lastObservedAt: NOW - 300);
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    moveRuleMidRun(new AlertRule(1, new SeriesKey(201, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2)));

    $report = evaluator()(10, 30.0);

    expect($this->incidents->events)->toBe([], 'No incident is opened on the new series with the old series\' rate.')
        ->and(queued())->toBe([]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states);
    expect($report->changed)->toBe(1);
});

test('a threshold change during the run is not evaluated with the old threshold', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->rules->beforeLock[1] = function (): void {
        $this->rules->add(rule(1, trigger: 99.0));
    };

    $report = evaluator()(10, 30.0);

    expect($this->incidents->events)->toBe([], '95 breached the old trigger of 90, not the new 99.')
        ->and($this->states->saved)->toBe([])
        ->and([$report->evaluated, $report->changed])->toBe([0, 1]);

    $next = evaluator()(10, 30.0);

    expect($next->evaluated)->toBe(1)
        ->and($this->incidents->events)->toBe([])
        ->and($this->states->states[1]->isOpen())->toBeFalse()
        ->and($this->states->states[1]->consecutiveBreaches())->toBe(0, 'Counted against the new trigger.');
});

test('a data source deleted during the run writes nothing', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->rules->beforeLock[1] = function (): void {
        $this->rules->seriesGoneMidRun[1] = true;
    };

    $report = evaluator()(10, 30.0);

    expect($this->incidents->events)->toBe([], 'A rate still fresh after its data source was deleted opens nothing.')
        ->and(queued())->toBe([])
        ->and($this->states->saved)->toBe([])
        ->and([$report->evaluated, $report->changed])->toBe([0, 1]);
});

test('a state changed during the run is not overwritten', function (): void {
    // Moved to another series and back: the row reads as before, but the state and incident were ended.
    $this->rules->add(rule(1));
    $this->states->states[1] = new RuleState(open: true, consecutiveBreaches: 1, lastObservedAt: NOW - 300);
    $this->incidents->active[1] = true;
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    moveRuleMidRun(rule(1));

    $report = evaluator()(10, 30.0);

    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'An open state is not written back over the ended incident.');
    expect($this->incidents->active)->toBe([])
        ->and([$report->evaluated, $report->changed])->toBe([0, 1])
        ->and($this->states->lockedStates)->toBe([1], 'The state row is locked after the rule row.');
});

test('recovery after orphan sends nothing', function (): void {
    $this->rules->add(rule(1));
    $series = new SeriesKey(101, 'traffic_in');
    $this->rates->put($series, new Observation(95.0, NOW - 300, 300));
    evaluator()(10, 30.0);
    expect(queued())->toHaveCount(1);

    // The data source is deleted: the incident is orphaned, then its last rate recovers.
    $this->rules->orphaned = [1];
    $this->rates->put($series, new Observation(50.0, NOW - 100, 300));
    $report = evaluator()(10, 30.0);

    expect($report->orphaned)->toBe(1)
        ->and(array_column($this->incidents->events, 0))->toBe(['open', 'orphan'])
        ->and(queued())->toBe([[1, Transition::Opened, 95.0, 90.0, 'queued', NOW]], 'Neither the orphaning nor the later rate queues a recovery.');
});

function baselineRule(int $id, int $forCycles = 1, BaselineDirection $direction = BaselineDirection::Both, float $clear = 1.0): AlertRule
{
    // Flat history of 100 with a floor of 1: breach outside 97 to 103, clear inside 99 to 101.
    return new AlertRule($id, new SeriesKey(100 + $id, 'traffic_in'), new BaselineRule(3.0, $clear, 1.0, $forCycles, $direction));
}

test('a baseline rule is unknown until its hour of the week has enough weeks', function (): void {
    $this->rules->add(baselineRule(1), baselineRule(2));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(1_000.0, NOW - 10, 300));
    $this->rates->put(new SeriesKey(102, 'traffic_in'), new Observation(1_000.0, NOW - 10, 300));
    // Three weeks: one short of the default. Rule 2 has an open incident.
    $this->baselines->put(new SeriesKey(101, 'traffic_in'), [100.0, 100.0, 100.0]);
    $this->baselines->put(new SeriesKey(102, 'traffic_in'), [100.0, 100.0, 100.0]);
    $this->states->states[2] = new RuleState(open: true, consecutiveOks: 1, lastObservedAt: NOW - 900);

    $report = evaluator()(10, 30.0);

    expect($report->evaluated)->toBe(2)
        ->and($this->incidents->events)->toBe([], 'Too little history neither opens nor closes an incident.');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(1, $this->states->states, 'An unknown that changes nothing writes no state.');
    expect($this->states->states[2]->isUnknown())->toBeTrue()
        ->and($this->states->states[2]->consecutiveOks())->toBe(1, 'Unknown leaves the counters alone.')
        ->and($this->states->states[2]->lastObservedAt())->toBe(NOW - 900, 'An unknown verdict counts no observation.')
        ->and($this->notifications->rows)->toBe([]);

    // The fourth week arrives: the same sample now breaches.
    $this->baselines->put(new SeriesKey(101, 'traffic_in'), [100.0, 100.0, 100.0, 100.0]);
    evaluator()(10, 30.0);
    expect($this->incidents->events)->toBe([['open', 1, NOW - 10]]);
});

test('a baseline rule opens and recovers with the band edge it crossed', function (): void {
    $this->rules->add(baselineRule(1));
    $series = new SeriesKey(101, 'traffic_in');
    $this->baselines->put($series, [100.0, 100.0, 100.0, 100.0]);

    $this->rates->put($series, new Observation(96.0, NOW - 300, 300));
    evaluator()(10, 30.0);
    // Between the clear and trigger bands: held, not recovered.
    $this->rates->put($series, new Observation(98.0, NOW - 200, 300));
    evaluator()(10, 30.0);
    $this->rates->put($series, new Observation(99.5, NOW - 100, 300));
    evaluator()(10, 30.0);

    expect($this->incidents->events)->toBe([['open', 1, NOW - 300], ['close', 1, NOW - 100]])
        ->and(queued())->toBe([[1, Transition::Opened, 96.0, 97.0, 'queued', NOW], [1, Transition::Recovered, 99.5, 99.0, 'queued', NOW]], 'The lower trigger edge opened it; the lower clear edge closed it.');
});

test('baseline for cycles counts consecutive breaches like a threshold', function (): void {
    $this->rules->add(baselineRule(1, forCycles: 2, direction: BaselineDirection::Above));
    $series = new SeriesKey(101, 'traffic_in');
    $this->baselines->put($series, [100.0, 100.0, 100.0, 100.0]);

    foreach ([[104.0, 400], [50.0, 300], [104.0, 200], [104.0, 100]] as [$rate, $age]) {
        $this->rates->put($series, new Observation($rate, NOW - $age, 300));
        evaluator()(10, 30.0);
    }

    // A rate far below the band breaks the run of an above-only rule as ok.
    expect($this->incidents->events)->toBe([['open', 1, NOW - 100]])
        ->and(queued()[0][3])->toBe(103.0);
});

test('baseline history is recorded and read once per batch', function (): void {
    $shared = new SeriesKey(101, 'traffic_in');
    $this->rules->add(
        baselineRule(1),
        new AlertRule(2, $shared, new BaselineRule(2.0, 2.0, 1.0)),
        rule(3),
        baselineRule(4),
        baselineRule(5),
    );
    $this->rates->put($shared, new Observation(100.0, NOW - 10, 300));
    $this->rates->put(new SeriesKey(103, 'traffic_in'), new Observation(100.0, NOW - 10, 300));
    $this->rates->put(new SeriesKey(104, 'traffic_in'), new Observation(100.0, NOW - 10, 300));
    // Rule 5's rate is stale: there is nothing to record or compare.
    $this->rates->put(new SeriesKey(105, 'traffic_in'), new Observation(100.0, NOW - 601, 300));
    $this->baselines->put($shared, [100.0, 100.0, 100.0, 100.0]);
    $this->baselines->put(new SeriesKey(104, 'traffic_in'), [100.0, 100.0, 100.0, 100.0]);

    evaluator()(3, 30.0);

    // Two batches: [1, 2, 3] and [4, 5]. A shared series is handed over once; a threshold rule's never.
    expect($this->baselines->recorded)->toBe([['101:traffic_in'], ['104:traffic_in']])
        ->and($this->baselines->requests)->toBe([['101:traffic_in'], ['104:traffic_in']]);

    // Run again with no new sample: every rule counted it, so the source is not called.
    evaluator()(3, 30.0);
    expect($this->baselines->requests)->toHaveCount(2)
        ->and($this->baselines->recorded)->toHaveCount(2);
});

test('a batch of threshold rules never calls the baseline source', function (): void {
    $this->rules->add(rule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));

    evaluator()(10, 30.0);

    expect($this->baselines->recorded)->toBe([])
        ->and($this->baselines->requests)->toBe([])
        ->and($this->incidents->events)->toBe([['open', 1, NOW]]);
});

test('the baseline lookup counts against the budget', function (): void {
    foreach ([1, 2, 3, 4] as $id) {
        $this->rules->add(baselineRule($id));
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(100.0, NOW - 10, 300));
    }
    // Each history read costs 0.6 s against a 1 s budget.
    $this->baselines = new InMemoryBaselineSource($this->clock, 0.6);

    $report = evaluator()(1, 1.0);

    expect($report->evaluated)->toBe(2, 'The slow lookup stops the run after two batches.')
        ->and($this->cursor->position())->toBe(2);
});

test('a baseline read failure propagates without moving the cursor', function (): void {
    $this->rules->add(baselineRule(1));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(1_000.0, NOW - 10, 300));
    $this->baselines->failure = new \RuntimeException('history read failed');

    expect(fn() => evaluator()(10, 30.0))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('history read failed');
    }, message: 'A failed history read must not read as unknown.');
    expect($this->states->saved)->toBe([])
        ->and($this->cursor->position())->toBe(0);
});

test('history is pruned once per run with or without baseline rules', function (): void {
    // No rule at all: the last baseline rule may have been deleted.
    evaluator()(10, 30.0);
    expect($this->baselines->prunes)->toBe([NOW]);

    // Many batches still prune once.
    foreach ([1, 2, 3, 4, 5] as $id) {
        $this->rules->add(baselineRule($id));
    }
    evaluator()(2, 30.0);
    expect($this->baselines->prunes)->toBe([NOW, NOW]);
});

test('history is pruned after the rules', function (): void {
    $this->rules->add(baselineRule(1), baselineRule(2), baselineRule(3));
    foreach ([1, 2, 3] as $id) {
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(100.0, NOW, 300));
    }

    evaluator()(1, 30.0);

    expect($this->baselines->requests)->toHaveCount(3, 'One history read per batch of one.')
        ->and($this->baselines->readsBeforePrune)->toBe([3], 'The prune follows every batch.');
});

test('a failed prune is logged and flagged and does not stop the rules', function (): void {
    $this->rules->add(rule(1), baselineRule(2));
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(95.0, NOW, 300));
    $this->rates->put(new SeriesKey(102, 'traffic_in'), new Observation(110.0, NOW, 300));
    $this->baselines->put(new SeriesKey(102, 'traffic_in'), [100.0, 100.0, 100.0, 100.0]);
    $this->baselines->pruneFailure = BaselinePruneFailed::because(new \RuntimeException('Lock wait timeout exceeded; DELETE FROM alert_baseline_sample WHERE local_hour = 1'));

    $report = evaluator()(10, 30.0);

    expect($report->evaluated)->toBe(2)
        ->and($report->pruneFailed)->toBeTrue()
        ->and($this->states->saved)->toBe([1, 2], 'Both the threshold and the baseline rule were saved.')
        ->and($this->incidents->events)->toBe([['open', 1, NOW], ['open', 2, NOW]])
        ->and($this->cursor->position())->toBe(0, 'The run finished its rules.')
        ->and($this->logger->records)->toBe([[
            'level' => 'error',
            'message' => 'Baseline history was not pruned ({error}); its rows are retried next run.',
            'context' => ['error' => \RuntimeException::class],
        ]], 'One error, naming the class only: no message or SQL.');

    $this->baselines->pruneFailure = null;
    $next = evaluator()(10, 30.0);

    expect($next->pruneFailed)->toBeFalse()
        ->and($this->baselines->prunes)->toHaveCount(2, 'The next run prunes again.')
        ->and($this->logger->records)->toHaveCount(1);
});

test('a prune failure outside the port contract still propagates', function (): void {
    $this->baselines->pruneFailure = new \LogicException('a bug');

    $this->expectException(\LogicException::class);
    evaluator()(10, 30.0);
});
