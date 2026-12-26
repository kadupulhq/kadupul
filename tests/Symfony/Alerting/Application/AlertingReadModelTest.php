<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Application\AlertingReadModel;

use Kadupul\Alerting\Application\AlertingConfiguration;
use Kadupul\Alerting\Application\DeliverNotifications;
use Kadupul\Alerting\Application\Port\AlertingSettings;
use Kadupul\Alerting\Application\Port\RateSource;
use Kadupul\Alerting\Application\Query\AlertingStatus;
use Kadupul\Alerting\Application\Query\ViewAlertingStatus;
use Kadupul\Alerting\Application\ReadModel\NotificationView;
use Kadupul\Alerting\Application\ReadModel\RuleView;
use Kadupul\Alerting\Application\Rule\RuleSubmission;
use Kadupul\Alerting\Application\Rule\RuleSubmissionRefused;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

// What the alert pages read: the evaluation status line, a notification
// row's shown status, a rule's kind, and the refusals of a submission that
// reaches RuleSubmission without passing the form's own choice lists.

const NOW = 1_800_000_000;

dataset('statuses', function (): iterable {
    yield 'enabled with rates' => [new AlertingConfiguration(true), true, AlertingStatus::Active];
    yield 'enabled without rates' => [new AlertingConfiguration(true), false, AlertingStatus::RateSourceUnavailable];
    yield 'disabled' => [new AlertingConfiguration(false), true, AlertingStatus::Disabled];
    yield 'settings unreadable' => [new \RuntimeException('settings table is gone'), true, AlertingStatus::Unknown];
    yield 'rate source unreadable' => [new AlertingConfiguration(true), new \RuntimeException('dsstats table is gone'), AlertingStatus::Unknown];
});

test('a failed read is reported as unknown not as active or off', function (AlertingConfiguration|\Throwable $settings, bool|\Throwable $available, AlertingStatus $expected): void {
    $settingsPort = $this->createStub(AlertingSettings::class);
    $settingsPort->method('current')->willReturnCallback(static fn(): AlertingConfiguration => $settings instanceof \Throwable ? throw $settings : $settings);
    $rates = $this->createMock(RateSource::class);
    $rates->expects($settings instanceof AlertingConfiguration && $settings->enabled ? $this->once() : $this->never())
        ->method('available')->willReturnCallback(static fn(): bool => $available instanceof \Throwable ? throw $available : $available);

    expect((new ViewAlertingStatus($settingsPort, $rates))())->toBe($expected);
})->with('statuses');

dataset('stored notifications', function (): iterable {
    yield 'queued, never tried' => ['queued', 0, NOW + 60, NotificationView::QUEUED, NOW + 60];
    yield 'queued after a failure' => ['queued', 1, NOW + 60, NotificationView::RETRYING, NOW + 60];
    yield 'claim still held' => ['sending', 1, NOW + 1, NotificationView::SENDING, null];
    yield 'claim expired with attempts left' => ['sending', 1, NOW, NotificationView::RETRYING, NOW];
    yield 'claim expired on the last attempt' => ['sending', DeliverNotifications::MAX_ATTEMPTS, NOW, NotificationView::FAILED, null];
    yield 'sent' => ['sent', 1, NOW, NotificationView::SENT, null];
    yield 'suppressed' => ['suppressed', 1, NOW, NotificationView::SUPPRESSED, null];
    yield 'failed' => ['failed', 5, NOW, NotificationView::FAILED, null];
    // A status no writer stores is shown as such, never as one of the known states.
    yield 'a status no writer stores' => ['delivered', 1, NOW + 60, NotificationView::UNKNOWN, null];
    yield 'an empty status' => ['', 0, NOW + 60, NotificationView::UNKNOWN, null];
});

test('a stored notification is shown with the status it can still reach', function (string $stored, int $attempts, int $nextAttemptAt, string $shown, ?int $next): void {
    $view = NotificationView::fromStored(9, 'opened', $stored, $attempts, NOW - 600, $nextAttemptAt, null, '', NOW);

    expect([$view->status, $view->nextAttemptAt, $view->attempts])->toBe([$shown, $next, $attempts]);
})->with('stored notifications');

test('a rule view names its kind or none for an unusable row', function (): void {
    $view = static fn(ThresholdRule|BaselineRule|null $condition): RuleView => new RuleView(7, 101, 'traffic_in', true, null, $condition, $condition === null ? 'alert_rule 7: comparator is not one the rule form writes.' : null, 'rev', null);

    expect($view(new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1))->kind())->toBe('threshold')
        ->and($view(new BaselineRule(3.0, 2.0, 0.5))->kind())->toBe('baseline')
        ->and($view(null)->kind())->toBeNull();
});

dataset('unchosen values', function (): iterable {
    $threshold = ['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'trigger_threshold' => '90', 'clear_threshold' => '80'];
    $baseline = ['kind' => 'baseline', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'baseline_deviations' => '3', 'baseline_clear_deviations' => '2', 'baseline_floor' => '0.5'];
    yield 'comparator outside the list' => [$threshold + ['comparator' => 'eq'], RuleSubmission::INVALID_COMPARATOR];
    yield 'comparator missing' => [$threshold, RuleSubmission::INVALID_COMPARATOR];
    yield 'direction outside the list' => [$baseline + ['baseline_direction' => 'sideways'], RuleSubmission::INVALID_DIRECTION];
    yield 'direction in another case' => [$baseline + ['baseline_direction' => 'ABOVE'], RuleSubmission::INVALID_DIRECTION];
});

test('a comparator or direction outside the list is refused', function (array $fields, string $refusal): void {
    expect(fn() => RuleSubmission::definition($fields))->toThrow(function (RuleSubmissionRefused $refused) use (&$refusal): void {
        expect($refused->getMessage())->toBe($refusal);
    }, message: 'A value outside the list was accepted.');
})->with('unchosen values');
