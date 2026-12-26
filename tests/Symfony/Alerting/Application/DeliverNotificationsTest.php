<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Application\DeliverNotifications;

use Kadupul\Alerting\Application\Command\NotifyAdministrator;
use Kadupul\Alerting\Application\DeliverNotifications;
use Kadupul\Alerting\Application\DeliveryReport;
use Kadupul\Alerting\Application\MailDeliveryFailed;
use Kadupul\Alerting\Application\NotificationMail;
use Kadupul\Alerting\Application\Port\AdministratorNotificationPreferences;
use Kadupul\Alerting\Application\Port\NotificationContent;
use Kadupul\Alerting\Domain\AdministratorNotificationPolicy;
use Kadupul\Alerting\Domain\AdministratorRecipient;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Tests\Alerting\Fakes\FixedAdministrator;
use Kadupul\Tests\Alerting\Fakes\InMemoryIncidentRepository;
use Kadupul\Tests\Alerting\Fakes\InMemoryNotificationQueue;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Kadupul\Tests\Alerting\Fakes\RecordingMailDelivery;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\MockClock;

const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->incidents = new InMemoryIncidentRepository();
    $this->queue = new InMemoryNotificationQueue($this->incidents);
    $this->mail = new RecordingMailDelivery();
    $this->logger = new RecordingLogger();
    $this->policy = new AdministratorNotificationPolicy(1, true);
    $this->admin = new AdministratorRecipient('admin@example.test', 'Admin');
    $this->administrator = new FixedAdministrator($this->admin);
});

function deliverer(): DeliverNotifications
{
    test()->administrator->policy = test()->policy;

    return new DeliverNotifications(test()->queue, new NotifyAdministrator(test()->administrator, test()->administrator, test()->mail), new MockClockAdapter(test()->clock), test()->logger);
}

/**
 * An incident that opened at NOW - 60 and its queued notification: the
 * first is rule 5's on data source 101, later ones are rules 6, 7 and on.
 */
function queueOpened(float $value = 95.5): int
{
    $rule = 5 + count(test()->queue->rows);
    $incident = test()->incidents->open($rule, NOW - 60);
    test()->queue->series[$rule] = [96 + $rule, 'traffic_in', 'core-router'];
    test()->queue->enqueue($incident, Transition::Opened, $value, 90.0, NOW - 60);

    return array_key_last(test()->queue->rows);
}

function at(int $time): void
{
    test()->clock->sleep($time - test()->clock->now()->getTimestamp());
}

test('a queued notification is marked sent only after the transport succeeds', function (): void {
    $id = queueOpened();
    $statusDuringSend = null;
    $this->mail->during = function () use ($id, &$statusDuringSend): void {
        $statusDuringSend = $this->queue->rows[$id]['status'];
    };

    $report = deliverer()(10, 30.0);

    expect($statusDuringSend)->toBe('sending', 'Not sent while the transport has not answered.')
        ->and($report)->toEqual(new DeliveryReport(sent: 1))
        ->and([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['sent']])->toBe(['sent', 1, NOW])
        ->and($this->mail->sent)->toHaveCount(1)
        ->and($this->mail->sent[0]['recipient'])->toBe($this->admin, 'Phase 1 sends to the administrator NotifyAdministrator selects.')
        ->and($this->mail->sent[0]['subject'])->toBe('Alert rule 5 opened an incident');

    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(), 'A sent row is not sent again.')
        ->and($this->mail->sent)->toHaveCount(1);
});

test('transport failure keeps notification queued with attempt count', function (): void {
    $id = queueOpened();
    $this->mail->failures = array_fill(0, 6, new MailDeliveryFailed());

    $report = deliverer()(10, 30.0);

    expect($report)->toEqual(new DeliveryReport(retrying: 1));
    $row = $this->queue->rows[$id];
    expect([$row['status'], $row['attempts'], $row['next'], $row['sent']])->toBe(['queued', 1, NOW + 60, null])
        ->and($row['error'])->toBe('MailDeliveryFailed: Mail could not be confirmed. Check the installation mail settings and SMTP server logs before retrying.')
        ->and($this->mail->sent)->toBe([]);

    // Not due before its next attempt time.
    at(NOW + 59);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport())
        ->and($this->mail->failures)->toHaveCount(5, 'No attempt before the retry time.');

    // Attempts 2 to 4 back off by 300, 900 and 1800 seconds.
    $next = NOW + 60;
    foreach ([2 => 300, 3 => 900, 4 => 1800] as $attempt => $delay) {
        at($next);
        expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(retrying: 1));
        $next += $delay;
        expect([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['next']])->toBe(['queued', $attempt, $next]);
    }
    expect($this->logger->records)->toBe([], 'A row with attempts left is not reported as failed.');

    // The fifth attempt is the last.
    at($next);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(failed: 1))
        ->and([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['sent']])->toBe(['failed', 5, null])
        ->and($this->logger->records)->toHaveCount(1)
        ->and($this->logger->records[0]['level'])->toBe(LogLevel::ERROR)
        ->and($this->logger->records[0]['context'])->toBe(['notification' => $id, 'incident' => 1, 'attempts' => 5, 'error' => $this->queue->rows[$id]['error']]);

    // It is never retried.
    at($next + 86_400);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport())
        ->and($this->mail->failures)->toHaveCount(1, 'Five attempts were made, no more.')
        ->and($this->queue->rows[$id]['status'])->toBe('failed');
});

test('an error that may hold secrets is recorded by its class only', function (): void {
    $id = queueOpened();
    $this->mail->failures = [new \RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'cactiuser' (using password: hunter2) in SELECT * FROM settings")];

    deliverer()(10, 30.0);

    expect($this->queue->rows[$id]['error'])->toBe('RuntimeException');
});

dataset('suppressed policies', function (): iterable {
    yield 'notifications disabled (the notify_admin default)' => [new AdministratorNotificationPolicy(1, false), 'Disabled'];
    yield 'no primary administrator' => [new AdministratorNotificationPolicy(0, true), 'NotConfigured'];
});

test('a suppressed administrator notification ends after one claim with one summary line', function (AdministratorNotificationPolicy $policy, string $status): void {
    $ids = [queueOpened(), queueOpened(96.0), queueOpened(97.0)];
    $this->policy = $policy;

    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(suppressed: 3));

    expect($this->mail->sent)->toBe([]);
    foreach ($ids as $id) {
        expect([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['error'], $this->queue->rows[$id]['sent']])->toBe(['suppressed', 1, 'administrator notification: ' . $status, null]);
    }
    expect($this->logger->records)->toBe([['level' => 'warning', 'message' => '{count} alert notifications were not sent: administrator notification is {status}.', 'context' => ['count' => 3, 'status' => $status]]], 'One summary line for the run, not one per row, and no error.');

    // Suppressed is final: no later run claims the rows again, even once notifications are on.
    $this->policy = new AdministratorNotificationPolicy(1, true);
    at(NOW + 86_400);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport())
        ->and($this->mail->sent)->toBe([])
        ->and($this->queue->statuses())->toBe(['suppressed' => 3])
        ->and($this->logger->records)->toHaveCount(1);
})->with('suppressed policies');

test('a suppression recorded after the claim was lost is reported as lost', function (): void {
    $id = queueOpened();
    // The policy read outlasts the lease and another deliverer takes the row.
    $preferences = new class ($this->queue, $id, NOW + DeliverNotifications::LEASE_SECONDS) implements AdministratorNotificationPreferences {
        public function __construct(private InMemoryNotificationQueue $queue, private int $id, private int $expiry) {}

        public function policy(): AdministratorNotificationPolicy
        {
            if ($this->queue->claim($this->id, $this->expiry, DeliverNotifications::MAX_ATTEMPTS, $this->expiry + DeliverNotifications::LEASE_SECONDS) === null) {
                throw new \LogicException('The second deliverer could not take the row.');
            }

            return new AdministratorNotificationPolicy(1, false);
        }
    };
    $deliverer = new DeliverNotifications($this->queue, new NotifyAdministrator($preferences, $this->administrator, $this->mail), new MockClockAdapter($this->clock), $this->logger);

    expect($deliverer(10, 30.0))->toEqual(new DeliveryReport(lost: 1));

    // The new holder's claim stands; the row was not ended as suppressed.
    expect([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['next'], $this->queue->rows[$id]['error']])->toBe(['sending', 2, NOW + 2 * DeliverNotifications::LEASE_SECONDS, ''])
        ->and($this->mail->sent)->toBe([])
        ->and(array_map(static fn(array $record): array => ['level' => $record['level'], 'context' => $record['context']], $this->logger->records))->toBe([['level' => LogLevel::WARNING, 'context' => ['notification' => $id]]]);
});

test('an administrator with no account or address still retries to failed', function (): void {
    $id = queueOpened();
    $this->policy = new AdministratorNotificationPolicy(2, true);

    $next = NOW;
    foreach ([60, 300, 900, 1800] as $attempt => $delay) {
        at($next);
        expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(retrying: 1), 'attempt ' . ($attempt + 1))
            ->and([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['error']])->toBe(['queued', 'administrator notification: InvalidAccount']);
        $next += $delay;
    }
    at($next);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(failed: 1))
        ->and([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts']])->toBe(['failed', 5]);

    // A missing address takes the same retry path.
    $other = queueOpened(97.0);
    $this->admin = new AdministratorRecipient('', 'Admin');
    $this->administrator->recipient = $this->admin;
    $this->policy = new AdministratorNotificationPolicy(1, true);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(retrying: 1))
        ->and([$this->queue->rows[$other]['status'], $this->queue->rows[$other]['error']])->toBe(['queued', 'administrator notification: MissingAddress']);
});

test('a baseline mail names the band edge rather than a threshold', function (): void {
    // A baseline rule stores the band edge on the rate's side of the mean
    // (BaselineRule::triggerEdge() and clearEdge()), not a configured threshold.
    $opened = new NotificationContent(12, 5, Transition::Opened, 140.0, 125.5, NOW, 101, 'traffic_in', null, 'baseline');
    $html = NotificationMail::html($opened);
    expect($html)->toContain("Value: 140<br>\nTrigger band edge: 125.5<br>\n")
        ->not->toContain('threshold');

    $recovered = new NotificationContent(12, 5, Transition::Recovered, 101.0, 110.25, NOW + 300, 101, 'traffic_in', null, 'baseline');
    $html = NotificationMail::html($recovered);
    expect($html)->toContain("Value: 101<br>\nClear band edge: 110.25<br>\n")
        ->not->toContain('threshold');

    $threshold = new NotificationContent(12, 5, Transition::Opened, 95.5, 90.0, NOW, 101, 'traffic_in', null, 'threshold');
    expect(NotificationMail::html($threshold))->toContain('Trigger threshold: 90<br>');
});

test('notification body contains no credentials or raw sql', function (): void {
    $opened = new NotificationContent(12, 5, Transition::Opened, 95.5, 90.0, NOW, 101, 'traffic_in', 'core <b>&</b> "edge" <SUBJECT>');

    expect(NotificationMail::subject($opened))->toBe('Alert rule 5 opened an incident')
        ->and(NotificationMail::html($opened))->toBe('Alert rule 5 opened an incident.<br>' . "\n"
        . 'Rule: alert rule 5<br>' . "\n"
        . 'Series: device core &lt;b&gt;&amp;&lt;/b&gt; &quot;edge&quot; &lt;SUBJECT&gt;, data source 101, traffic_in<br>' . "\n"
        . 'Transition: opened<br>' . "\n"
        . 'Value: 95.5<br>' . "\n"
        . 'Trigger threshold: 90<br>' . "\n"
        . 'Time: 2027-01-15 08:00:00 UTC<br>' . "\n"
        . 'Incident: 12, on the Alert Incidents page (app.php/alerting/incidents/12 on the Kadupul site)', 'Device text is escaped for the HTML mail path, so it cannot add markup or a legacy <SUBJECT> placeholder.');

    $recovered = new NotificationContent(12, 5, Transition::Recovered, 0.000125, -3.5, NOW + 300);
    expect(NotificationMail::subject($recovered))->toBe('Alert rule 5 recovered');
    $html = NotificationMail::html($recovered);
    expect($html)->toInclude('Series: no longer defined<br>', 'A deleted rule or data source names no series.')
        ->toContain('Value: 0.000125<br>')
        ->toContain('Clear threshold: -3.5<br>')
        ->toContain('Transition: recovered<br>')
        ->toContain('Time: 2027-01-15 08:05:00 UTC<br>');

    $deviceless = new NotificationContent(12, 5, Transition::Opened, 1.0, 0.5, NOW, 101, "in\xff", null);
    expect(NotificationMail::html($deviceless))->toInclude("Series: data source 101, in\u{FFFD}<br>", 'A byte name that is not UTF-8 is replaced, not passed through.');

    // What the deliverer sends is exactly this mail, built from the stored fields only.
    queueOpened();
    deliverer()(10, 30.0);
    $body = $this->mail->sent[0]['html'];
    foreach (['SELECT', 'INSERT', 'alert_notification', 'password', 'community', 'mysql:', 'smtp'] as $forbidden) {
        \PHPUnit\Framework\Assert::assertStringNotContainsStringIgnoringCase($forbidden, $body);
    }
    expect($body)->toContain('Series: device core-router, data source 101, traffic_in<br>');
});

test('an unreadable notification is failed and never sent', function (): void {
    $id = queueOpened();
    $this->queue->unreadable[$id] = true;

    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(failed: 1));

    expect($this->mail->sent)->toBe([])
        ->and([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['error']])->toBe(['failed', 1, 'the notification or its incident cannot be read'])
        ->and($this->logger->records[0]['level'])->toBe(LogLevel::ERROR);
});

test('two deliverers never send the same row', function (): void {
    queueOpened();
    queueOpened(97.0);
    $inner = null;
    // A second deliverer runs while the first is inside its first send.
    $this->mail->during = function () use (&$inner): void {
        if ($inner === null) {
            $inner = false;
            $inner = deliverer()(10, 30.0);
        }
    };

    $outer = deliverer()(10, 30.0);

    expect([$outer->sent, $inner->sent])->toBe([1, 1], 'The second deliverer took only the row the first had not claimed.')
        ->and(array_map(static fn(array $mail): float => (float) substr($mail['html'], strpos($mail['html'], 'Value: ') + 7), $this->mail->sent))->toBe([97.0, 95.5], 'Each row was sent once.')
        ->and($this->queue->statuses())->toBe(['sent' => 2]);
});

test('an expired claim is delivered again and one with no attempts left fails', function (): void {
    $crashed = queueOpened();
    $exhausted = queueOpened(97.0);
    // A deliverer claimed both and died; the second was on its last attempt.
    $this->queue->rows[$exhausted]['attempts'] = DeliverNotifications::MAX_ATTEMPTS - 1;
    expect($this->queue->claim($crashed, NOW, DeliverNotifications::MAX_ATTEMPTS, NOW + DeliverNotifications::LEASE_SECONDS))->not->toBeNull()
        ->and($this->queue->claim($exhausted, NOW, DeliverNotifications::MAX_ATTEMPTS, NOW + DeliverNotifications::LEASE_SECONDS))->not->toBeNull();

    at(NOW + DeliverNotifications::LEASE_SECONDS - 1);
    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(), 'A live claim is left alone.');

    at(NOW + DeliverNotifications::LEASE_SECONDS);
    $report = deliverer()(10, 30.0);

    expect($report)->toEqual(new DeliveryReport(sent: 1, failed: 1))
        ->and([$this->queue->rows[$crashed]['status'], $this->queue->rows[$crashed]['attempts']])->toBe(['sent', 2])
        ->and([$this->queue->rows[$exhausted]['status'], $this->queue->rows[$exhausted]['attempts']])->toBe(['failed', DeliverNotifications::MAX_ATTEMPTS])
        ->and($this->logger->records[0]['level'])->toBe(LogLevel::ERROR)
        ->and($this->logger->records[0]['context'])->toBe(['count' => 1]);
});

test('a lost claim is reported and left to its new holder', function (): void {
    $id = queueOpened();
    // The send outlasts the lease and another deliverer takes the row.
    $this->mail->during = function () use ($id): void {
        at(NOW + DeliverNotifications::LEASE_SECONDS);
        $this->queue->claim($id, NOW + DeliverNotifications::LEASE_SECONDS, DeliverNotifications::MAX_ATTEMPTS, NOW + 2 * DeliverNotifications::LEASE_SECONDS);
    };

    expect(deliverer()(10, 30.0))->toEqual(new DeliveryReport(lost: 1));

    expect([$this->queue->rows[$id]['status'], $this->queue->rows[$id]['attempts'], $this->queue->rows[$id]['next']])->toBe(['sending', 2, NOW + 2 * DeliverNotifications::LEASE_SECONDS])
        ->and($this->logger->records[0]['level'])->toBe(LogLevel::WARNING)
        ->and($this->logger->records[0]['context'])->toBe(['notification' => $id]);
});

test('batches are bounded and the budget is checked between them', function (): void {
    foreach (range(1, 5) as $n) {
        queueOpened(90.0 + $n);
    }
    // Each send costs 0.3 s, a batch of two 0.6 s, against a 1 s budget.
    $this->mail->during = function (): void {
        $this->clock->sleep(0.3);
    };

    expect(deliverer()(2, 1.0)->sent)->toBe(4, 'Two batches of two fit: the budget is checked between batches.')
        ->and(deliverer()(2, 0.0)->sent)->toBe(1, 'A zero budget still runs one batch.')
        ->and($this->queue->statuses())->toBe(['sent' => 5]);
});

test('a single delivery that consumes the exact budget leaves the next claim untouched', function (): void {
    $first = queueOpened(91.0);
    $next = queueOpened(92.0);
    $this->mail->during = function (): void {
        $this->clock->sleep(1.0);
    };

    try {
        $report = deliverer()(1, 1.0);
    } catch (\InvalidArgumentException $error) {
        $this->fail('A batch of one must be accepted. ' . $error->getMessage());
    }

    expect($report)->toEqual(new DeliveryReport(sent: 1))
        ->and($this->queue->rows[$first]['status'])->toBe('sent')
        ->and($this->queue->rows[$next]['attempts'])->toBe(0)
        ->and(deliverer()(1, 0.0))->toEqual(new DeliveryReport(sent: 1))
        ->and($this->queue->statuses())->toBe(['sent' => 2]);
});

test('invalid limits are refused before any claim', function (): void {
    queueOpened();
    foreach ([[0, 1.0], [1, -1.0], [1, NAN], [1, INF]] as [$batch, $budget]) {
        try {
            deliverer()($batch, $budget);
            $this->fail('Accepted batch ' . $batch . ' and budget ' . $budget);
        } catch (\InvalidArgumentException) {
            expect($this->queue->statuses())->toBe(['queued' => 1]);
        }
    }
});
