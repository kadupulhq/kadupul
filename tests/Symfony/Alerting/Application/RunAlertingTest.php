<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Application\RunAlerting;

use Kadupul\Alerting\Application\AlertingConfiguration;
use Kadupul\Alerting\Application\AlertingRunOutcome;
use Kadupul\Alerting\Application\DeliveryReport;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\Port\RunLock;
use Kadupul\Alerting\Application\RunAlerting;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Tests\Alerting\Fakes\FixedAlertingSettings;
use Kadupul\Tests\Alerting\Fakes\InMemoryBaselineSource;
use Kadupul\Tests\Alerting\Fakes\InMemoryEvaluationCursor;
use Kadupul\Tests\Alerting\Fakes\InMemoryInactiveWarningRecord;
use Kadupul\Tests\Alerting\Fakes\InMemoryIncidentRepository;
use Kadupul\Tests\Alerting\Fakes\InMemoryNotificationQueue;
use Kadupul\Tests\Alerting\Fakes\InMemoryRateSource;
use Kadupul\Tests\Alerting\Fakes\InMemoryRuleRepository;
use Kadupul\Tests\Alerting\Fakes\InMemoryRuleStateStore;
use Kadupul\Tests\Alerting\Fakes\InMemoryRunLock;
use Kadupul\Tests\Alerting\Fakes\InMemoryTransactionRunner;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Kadupul\Tests\Alerting\Fakes\RecordingNotificationDrain;
use Symfony\Component\Clock\MockClock;

const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->rates = new InMemoryRateSource(clock: $this->clock);
    $this->states = new InMemoryRuleStateStore();
    $this->incidents = new InMemoryIncidentRepository();
    $this->rules = new InMemoryRuleRepository($this->states, $this->incidents);
    $this->cursor = new InMemoryEvaluationCursor();
    $this->settings = new FixedAlertingSettings(new AlertingConfiguration(true, 100, 30.0));
    $this->lock = new InMemoryRunLock();
    $this->drain = new RecordingNotificationDrain();
    $this->logger = new RecordingLogger();
    $this->baselines = new InMemoryBaselineSource();
    $this->inactiveWarnings = new InMemoryInactiveWarningRecord();
    foreach ([1, 2, 3] as $id) {
        $this->rules->add(new AlertRule($id, new SeriesKey(100 + $id, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1)));
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(50.0, NOW, 300));
    }
});

function runOnce(?int $batchSize = null, ?float $budgetSeconds = null, int $deliveryBatchSize = RunAlerting::DELIVERY_BATCH_SIZE): \Kadupul\Alerting\Application\AlertingRun
{
    $notifications = new InMemoryNotificationQueue(test()->incidents);
    $clock = new MockClockAdapter(test()->clock);
    $evaluate = new EvaluateRules(
        test()->rates,
        test()->baselines,
        test()->rules,
        test()->states,
        test()->incidents,
        $notifications,
        test()->cursor,
        $clock,
        new InMemoryTransactionRunner(test()->states, test()->incidents, $notifications),
        test()->logger,
    );

    return (new RunAlerting(test()->settings, test()->lock, $evaluate, test()->drain, $clock, test()->logger, test()->inactiveWarnings))($batchSize, $budgetSeconds, $deliveryBatchSize);
}

test('disabled alerting evaluates nothing sends nothing and takes no lock', function (): void {
    $this->settings->configuration = new AlertingConfiguration(false);

    $run = runOnce();

    expect($run->outcome)->toBe(AlertingRunOutcome::Disabled)
        ->and($run->evaluation)->toBeNull()
        ->and($run->delivery)->toBeNull()
        ->and($this->baselines->prunes)->toBe([], 'Disabled alerting removes no baseline history either.')
        ->and($this->lock->events)->toBe([])
        ->and($this->rates->requests)->toBe([])
        ->and($this->drain->calls)->toBe([], 'No mail is sent while alerting is off (ADR 0011 decision 10).');
});

test('evaluates with the stored batch size and budget', function (): void {
    // A zero budget stops after the first batch, so the cursor shows the batch size used.
    $this->settings->configuration = new AlertingConfiguration(true, 2, 0.0);

    $run = runOnce();

    expect($run->outcome)->toBe(AlertingRunOutcome::Evaluated)
        ->and($run->evaluation?->evaluated)->toBe(2)
        ->and($this->cursor->position())->toBe(2)
        ->and($this->drain->calls)->toBe([[RunAlerting::DELIVERY_BATCH_SIZE, 0.0]]);
});

test('explicit values override the stored settings', function (): void {
    $this->settings->configuration = new AlertingConfiguration(true, 2, 0.0);

    $run = runOnce(1, 0.0, 7);

    expect($run->evaluation?->evaluated)->toBe(1)
        ->and($this->cursor->position())->toBe(1)
        ->and($this->drain->calls)->toBe([[7, 0.0]]);
});

test('a second run while another evaluates exits without evaluating', function (): void {
    $this->lock->elsewhere = [RunLock::EVALUATE];

    $run = runOnce();

    expect($run->outcome)->toBe(AlertingRunOutcome::Busy)
        ->and($run->evaluation)->toBeNull()
        ->and($this->rates->requests)->toBe([])
        ->and($this->states->saved)->toBe([])
        ->and($this->drain->calls)->toBe([], 'The run that holds the lock drains after it evaluates.')
        ->and($this->lock->events)->toBe(['busy evaluate'], 'A lock this run did not take is not released.');
});

test('a failed evaluation still drains the queue and then propagates', function (): void {
    $this->rates->failure = new \RuntimeException('lost connection');
    $this->drain->report = new DeliveryReport(sent: 1);

    expect(fn() => runOnce(budgetSeconds: 30.0))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('lost connection');
    }, message: 'The failed rate read was not reported.');

    expect($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'acquire deliver', 'release deliver'])
        ->and($this->drain->calls)->toBe([[RunAlerting::DELIVERY_BATCH_SIZE, 30.0]], 'Notifications already decided are still sent.')
        ->and($this->logger->records)->toBe([]);
});

test('a failed evaluation drains nothing while another delivers', function (): void {
    $this->rates->failure = new \RuntimeException('lost connection');
    $this->lock->elsewhere = [RunLock::DELIVER];

    expect(fn() => runOnce())->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('lost connection');
    }, message: 'The failed rate read was not reported.');

    expect($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'busy deliver'])
        ->and($this->drain->calls)->toBe([]);
});

test('a delivery failure after a failed evaluation is logged and the evaluation error propagates', function (): void {
    $this->rates->failure = new \RuntimeException('lost connection');
    $this->drain->failure = new \LogicException('SELECT secret FROM worker');

    expect(fn() => runOnce())->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('lost connection', 'The evaluation error is the one reported.');
    }, message: 'The failed rate read was not reported.');

    expect($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'acquire deliver', 'release deliver'])
        ->and($this->logger->records)->toBe([[
            'level' => 'error',
            'message' => 'Queued alert notifications were not delivered after the failed evaluation: {error}',
            'context' => ['error' => \LogicException::class],
        ]], 'The class only: no message or SQL.');
});

test('the evaluation lock is released before delivery', function (): void {
    $held = null;
    $this->drain->during = function () use (&$held): void {
        $held = array_keys($this->lock->held);
    };

    runOnce();

    // Slow mail never holds back the next evaluation.
    expect($held)->toBe([RunLock::DELIVER])
        ->and($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'acquire deliver', 'release deliver']);
});

test('the delivery lock is released when delivery fails', function (): void {
    $this->drain->failure = new \RuntimeException('worker failed');

    expect(fn() => runOnce())->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('worker failed');
    }, message: 'The failed delivery was not reported.');

    expect($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'acquire deliver', 'release deliver']);
});

test('an inactive run warns at most once an hour and still delivers', function (): void {
    $this->rates->available = false;
    $warning = [
        'level' => 'warning',
        'message' => 'Alert rules are not being evaluated: the rate source is unavailable (dsstats_enable must be on). Logged at most once an hour while it lasts.',
        'context' => [],
    ];

    $first = runOnce();
    $this->clock->sleep(RunAlerting::INACTIVE_WARNING_INTERVAL - 1);
    runOnce();

    expect($first->evaluation?->inactiveReason)->toBe(EvaluateRules::RATE_SOURCE_UNAVAILABLE)
        ->and($this->logger->records)->toBe([$warning], 'One warning within the hour.')
        ->and($this->inactiveWarnings->at)->toBe(NOW)
        ->and($this->drain->calls)->toHaveCount(2, 'Queued notifications are delivered either way.');

    $this->clock->sleep(1);
    runOnce();
    expect($this->logger->records)->toBe([$warning, $warning], 'Again once the hour has passed.');

    // A clock set back before the last warning does not silence it until then.
    $this->inactiveWarnings->at = NOW + 86_400;
    runOnce();
    expect($this->logger->records)->toHaveCount(3);

    $this->rates->available = true;
    $this->clock->sleep(RunAlerting::INACTIVE_WARNING_INTERVAL);
    runOnce();
    expect($this->logger->records)->toHaveCount(3, 'An active run logs nothing.');
});

test('delivery gets what is left of the budget', function (): void {
    $this->rates = new InMemoryRateSource(clock: $this->clock, secondsPerRead: 12.5);
    $this->rates->put(new SeriesKey(101, 'traffic_in'), new Observation(50.0, NOW, 300));
    $this->settings->configuration = new AlertingConfiguration(true, 100, 30.0);

    runOnce();

    expect($this->drain->calls)->toBe([[RunAlerting::DELIVERY_BATCH_SIZE, 17.5]]);
});

test('delivery gets zero when evaluation used the whole budget', function (): void {
    $this->rates = new InMemoryRateSource(clock: $this->clock, secondsPerRead: 45.0);
    $this->settings->configuration = new AlertingConfiguration(true, 100, 30.0);

    runOnce();

    // DeliverNotifications still runs its first batch, bounded by the delivery batch size.
    expect($this->drain->calls)->toBe([[RunAlerting::DELIVERY_BATCH_SIZE, 0.0]]);
});

test('queued notifications are still delivered while the rate source is unavailable', function (): void {
    $this->rates->available = false;

    $run = runOnce();

    expect($run->outcome)->toBe(AlertingRunOutcome::Evaluated)
        ->and($run->evaluation?->inactiveReason)->toBe(EvaluateRules::RATE_SOURCE_UNAVAILABLE)
        ->and($this->drain->calls)->toHaveCount(1);
});

test('a busy deliverer leaves the queue to it', function (): void {
    $this->lock->elsewhere = [RunLock::DELIVER];

    $run = runOnce();

    expect($run->outcome)->toBe(AlertingRunOutcome::Evaluated)
        ->and($run->evaluation?->evaluated)->toBe(3)
        ->and($run->delivery)->toBeNull()
        ->and($this->drain->calls)->toBe([]);
});

test('the delivery report is returned', function (): void {
    $this->drain->report = new DeliveryReport(sent: 2, retrying: 1);

    expect(runOnce()->delivery)->toBe($this->drain->report);
});

test('a lock that could not be released is logged', function (): void {
    $this->lock->releaseFails = true;

    runOnce();

    expect($this->logger->records)->toBe([
        ['level' => 'warning', 'message' => 'The alerting {lock} lock was not held at release; it ends with the database session.', 'context' => ['lock' => 'evaluate']],
        ['level' => 'warning', 'message' => 'The alerting {lock} lock was not held at release; it ends with the database session.', 'context' => ['lock' => 'deliver']],
    ]);
});
