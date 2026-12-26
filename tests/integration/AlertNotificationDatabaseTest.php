<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The notification queue on MariaDB or MySQL: the evaluator queues inside
 * the rule's transaction and DeliverNotifications claims, sends and settles
 * rows, over the shipped cacti.sql tables in a schema this test owns and
 * drops. Mail goes to a recording port; nothing leaves the process.
 */

namespace AlertNotificationDatabaseTest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Kadupul\Alerting\Application\Command\NotifyAdministrator;
use Kadupul\Alerting\Application\DeliverNotifications;
use Kadupul\Alerting\Application\DeliveryReport;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\EvaluationReport;
use Kadupul\Alerting\Application\MailDeliveryFailed;
use Kadupul\Alerting\Application\Port\ClaimedNotification;
use Kadupul\Alerting\Application\Port\NotificationQueue;
use Kadupul\Alerting\Application\Port\RuleRepository;
use Kadupul\Alerting\Application\Port\RuleStateStore;
use Kadupul\Alerting\Application\Port\UnusableRuleRecord;
use Kadupul\Alerting\Domain\AdministratorNotificationPolicy;
use Kadupul\Alerting\Domain\Evaluation\RuleState;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Incident\Incident;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Infrastructure\Dbal\DbalEvaluationCursor;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalNotificationQueue;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleRepository;
use Kadupul\Alerting\Infrastructure\Dbal\DbalRuleStateStore;
use Kadupul\Alerting\Infrastructure\Dbal\DbalTransactionRunner;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsRateSource;
use Kadupul\Tests\Alerting\Fakes\FixedAdministrator;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Kadupul\Tests\Alerting\Fakes\RecordingMailDelivery;
use Kadupul\Tests\Alerting\Fakes\StoredIncidents;
use Symfony\Component\Clock\MockClock;

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// CI installs the application with --no-dev, so autoload-dev does not map the shared test fakes.
$applicationLoader->addPsr4('Kadupul\\Tests\\', dirname(__DIR__) . '/Symfony/');
const TABLES = ['alert_rule', 'alert_rule_state', 'alert_incident', 'alert_notification', 'alert_baseline_sample', 'settings', 'host', 'data_local', 'data_template_data', 'data_template_rrd', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last'];

const NOW = 1_800_000_000;
const STEP = 300;

beforeEach(function (): void {
    $this->other = null;
    $this->schema = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned MariaDB or MySQL server; these alert notification tests were not run.');
    }
    $this->schema = 'alert_notify_' . bin2hex(random_bytes(6));
    $this->database = connect($dsn);
    $this->database->executeStatement('CREATE DATABASE `' . $this->schema . '`');
    useOf($this->database);

    $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\s*\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table);
        $this->database->executeStatement(rtrim($create[0], ';'));
    }
    $this->database->insert('settings', ['name' => 'dsstats_enable', 'value' => 'on']);

    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->mail = new RecordingMailDelivery();
    $this->administrator = new FixedAdministrator();
    $this->logger = new RecordingLogger();
});

afterEach(function (): void {
    $this->other?->close();
    if (isset($this->database)) {
        if ($this->schema !== '') {
            $this->database->executeStatement('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->database->close();
    }
});

function connect(string $dsn): Connection
{
    parse_str(str_replace(';', '&', substr($dsn, strlen('mysql:'))), $target);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';

    return DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => is_string($target['host'] ?? null) ? $target['host'] : '127.0.0.1',
        'port' => (int) ($target['port'] ?? 3306),
        'user' => (string) (getenv($prefix . 'USER') ?: 'root'),
        'password' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        'charset' => 'utf8mb4',
    ]);
}

function useOf(Connection $connection): void
{
    $connection->executeStatement('USE `' . test()->schema . '`');
    // The legacy session modes (lib/database.php) so the shipped zero-date DDL loads on MySQL too.
    $connection->executeStatement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES'");
    $connection->executeStatement("SET time_zone = '+00:00'");
}

/** A second session on the same schema, as another evaluator, deliverer or editor would hold. */
function other(): Connection
{
    if (test()->other === null) {
        test()->other = connect((string) getenv('KADUPUL_TEST_MYSQL_DSN'));
        useOf(test()->other);
    }

    return test()->other;
}

function evaluate(?NotificationQueue $notifications = null, ?RuleRepository $rules = null, ?RuleStateStore $states = null): EvaluationReport
{
    $evaluate = new EvaluateRules(
        new DsstatsRateSource(test()->database),
        new DsstatsBaselineSource(test()->database),
        $rules ?? new DbalRuleRepository(test()->database),
        $states ?? new DbalRuleStateStore(test()->database),
        new DbalIncidentRepository(test()->database),
        $notifications ?? new DbalNotificationQueue(test()->database),
        new DbalEvaluationCursor(test()->database),
        new MockClockAdapter(test()->clock),
        new DbalTransactionRunner(test()->database),
        test()->logger,
    );

    return $evaluate(100, 30.0);
}

function deliver(?Connection $connection = null): DeliveryReport
{
    $deliver = new DeliverNotifications(
        new DbalNotificationQueue($connection ?? test()->database),
        new NotifyAdministrator(test()->administrator, test()->administrator, test()->mail),
        new MockClockAdapter(test()->clock),
        test()->logger,
    );

    return $deliver(100, 30.0);
}

/** A device, a data source on it and a rule on its traffic_in (gt 90, clear 80). */
function watch(int $ruleId, int $localDataId, int $hostId): void
{
    test()->database->insert('host', ['id' => $hostId, 'description' => 'device ' . $hostId, 'hostname' => '192.0.2.' . $hostId]);
    test()->database->insert('data_local', ['id' => $localDataId, 'host_id' => $hostId]);
    test()->database->insert('data_template_data', ['local_data_id' => $localDataId, 'rrd_step' => STEP, 'name' => 'ds ' . $localDataId]);
    test()->database->insert('data_template_rrd', ['local_data_id' => $localDataId, 'data_source_name' => 'traffic_in']);
    test()->database->insert('alert_rule', ['id' => $ruleId, 'local_data_id' => $localDataId, 'rrd_name' => 'traffic_in', 'comparator' => 'gt', 'trigger_threshold' => 90, 'clear_threshold' => 80, 'for_cycles' => 1]);
}

/** One dsstats cycle for the series, written as dsstats_poller_output() writes it. */
function sample(int $localDataId, int $time, float $rate): void
{
    test()->database->executeStatement(
        'INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (?, ?, FROM_UNIXTIME(?), ?)',
        [$localDataId, 'traffic_in', $time, $rate],
    );
    test()->database->executeStatement(
        'INSERT INTO data_source_stats_hourly_last (local_data_id, rrd_name, value, calculated) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE value = VALUES(value), calculated = VALUES(calculated)',
        [$localDataId, 'traffic_in', $rate, $rate],
    );
}

function at(int $time): void
{
    test()->clock->sleep($time - test()->clock->now()->getTimestamp());
}

/** @return list<array<string, string|null>> every notification row, oldest first */
function rows(): array
{
    return array_map(
        static fn(array $row): array => array_map(static fn(mixed $value): ?string => $value === null ? null : (string) $value, $row),
        test()->database->fetchAllAssociative('SELECT id, incident_id, kind, status, attempts, queued_at, next_attempt_at, sent_at, last_error, observed_value, threshold FROM alert_notification ORDER BY id'),
    );
}

function stateRow(int $ruleId): array|false
{
    return test()->database->fetchAssociative('SELECT incident_open, consecutive_breaches, last_observed_at FROM alert_rule_state WHERE rule_id = ?', [$ruleId]);
}

test('an opened and a recovered incident each queue one row with their incident', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.5);
    evaluate();
    sample(101, NOW + STEP, 70.25);
    at(NOW + STEP + 5);
    evaluate();

    $incident = StoredIncidents::forRule($this->database, 1);
    expect($incident)->toEqual([new Incident(1, 1, IncidentStatus::Closed, NOW, NOW + STEP)])
        ->and(rows())->toBe([
            ['id' => '1', 'incident_id' => '1', 'kind' => 'opened', 'status' => 'queued', 'attempts' => '0', 'queued_at' => (string) NOW, 'next_attempt_at' => (string) NOW, 'sent_at' => null, 'last_error' => '', 'observed_value' => '95.5', 'threshold' => '90'],
            ['id' => '2', 'incident_id' => '1', 'kind' => 'recovered', 'status' => 'queued', 'attempts' => '0', 'queued_at' => (string) (NOW + STEP + 5), 'next_attempt_at' => (string) (NOW + STEP + 5), 'sent_at' => null, 'last_error' => '', 'observed_value' => '70.25', 'threshold' => '80'],
        ])
        ->and($this->mail->sent)->toBe([], 'Evaluation queues; it never sends.');
});

test('a failed notification insert rolls back the state and the incident', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);

    expect(fn() => evaluate(new FailingNotifications(new DbalNotificationQueue($this->database))))->toThrow(function (\RuntimeException $e): void {
        expect($e->getMessage())->toBe('injected failure after the notification insert');
    }, message: 'The injected notification failure was not reported.');

    expect(stateRow(1))->toBeFalse('The state saved first was rolled back.')
        ->and(StoredIncidents::forRule($this->database, 1))->toBe([], 'The incident insert was rolled back.')
        ->and(rows())->toBe([], 'The notification insert was rolled back.')
        ->and($this->database->isTransactionActive())->toBeFalse();

    evaluate();
    expect(rows())->toHaveCount(1, 'The same observation opens and queues on the retry.')
        ->and(StoredIncidents::forRule($this->database, 1)[0]->status)->toBe(IncidentStatus::Open);
});

test('a rule deleted after its batch was read writes nothing', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 11);
    sample(101, NOW, 95.0);
    sample(102, NOW, 95.0);
    // Another session deletes rule 1 between the batch read and rule 1's transaction.
    $rules = new RacingRules(new DbalRuleRepository($this->database), function (): void {
        other()->executeStatement('DELETE FROM alert_rule WHERE id = 1');
    });

    $report = evaluate(rules: $rules);

    expect($report->evaluated)->toBe(1)
        ->and(stateRow(1))->toBeFalse('No state is recreated for the deleted rule.')
        ->and(StoredIncidents::forRule($this->database, 1))->toBe([])
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT i.rule_id FROM alert_notification n JOIN alert_incident i ON i.id = n.incident_id')))->toBe(['2'], 'Only rule 2 is notified.')
        ->and(evaluate()->orphaned)->toBe(0, 'Nothing was left for the orphan sweep.');
});

test('the rule lock makes a delete wait for the rules transaction', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    $blocked = null;
    $states = new StatesWithAProbe(new DbalRuleStateStore($this->database), function () use (&$blocked): void {
        $other = other();
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $other->executeStatement('DELETE FROM alert_rule WHERE id = 1');
            $blocked = false;
        } catch (LockWaitTimeoutException) {
            $blocked = true;
        }
    });

    evaluate(states: $states);

    expect($blocked)->toBeTrue('A delete from another session waited on the rule row lock.')
        ->and(rows())->toHaveCount(1)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_rule'))->toBe(1, 'The timed-out delete changed nothing.');
});

test('transport failure keeps notification queued with attempt count', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    $this->mail->failures = array_fill(0, 5, new MailDeliveryFailed());

    expect(deliver())->toEqual(new DeliveryReport(retrying: 1));

    $row = rows()[0];
    expect([$row['status'], $row['attempts'], $row['next_attempt_at'], $row['sent_at']])->toBe(['queued', '1', (string) (NOW + 60), null])
        ->and($row['last_error'])->toBe('MailDeliveryFailed: Mail could not be confirmed. Check the installation mail settings and SMTP server logs before retrying.')
        ->and(StoredIncidents::forRule($this->database, 1)[0]->status)->toBe(IncidentStatus::Open, 'The incident is kept.');

    // Attempts 2 to 4 each schedule the next; the fifth is the last.
    $next = NOW + 60;
    foreach (array_slice(DeliverNotifications::RETRY_DELAYS, 1) as $delay) {
        at($next);
        expect(deliver())->toEqual(new DeliveryReport(retrying: 1));
        $next += $delay;
    }
    at($next);
    expect(deliver())->toEqual(new DeliveryReport(failed: 1));
    $row = rows()[0];
    expect([$row['status'], $row['attempts'], $row['sent_at']])->toBe(['failed', '5', null])
        ->and($this->logger->records[0]['level'])->toBe('error')
        ->and($this->logger->records[0]['context']['notification'])->toBe(1);

    at($next + 86_400);
    expect(deliver())->toEqual(new DeliveryReport(), 'A failed row is not retried.')
        ->and($this->mail->failures)->toBe([])
        ->and($this->mail->sent)->toBe([]);
});

test('a disabled administrator notification suppresses each row once', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 11);
    sample(101, NOW, 95.0);
    sample(102, NOW, 96.0);
    evaluate();
    // notify_admin off, Cacti's default.
    $this->administrator->policy = new AdministratorNotificationPolicy(1, false);

    expect(deliver())->toEqual(new DeliveryReport(suppressed: 2));

    foreach (rows() as $row) {
        expect([$row['status'], $row['attempts'], $row['last_error'], $row['sent_at']])->toBe(['suppressed', '1', 'administrator notification: Disabled', null]);
    }
    expect($this->logger->records)->toBe([['level' => 'warning', 'message' => '{count} alert notifications were not sent: administrator notification is {status}.', 'context' => ['count' => 2, 'status' => 'Disabled']]]);

    $this->administrator->policy = new AdministratorNotificationPolicy(1, true);
    at(NOW + 86_400);
    expect(deliver())->toEqual(new DeliveryReport(), 'A suppressed row is final.')
        ->and($this->mail->sent)->toBe([])
        ->and($this->logger->records)->toHaveCount(1);
});

test('notification body contains no credentials or raw sql', function (): void {
    watch(1, 101, 10);
    $this->database->update('host', [
        'description' => 'core <b>edge</b>',
        'snmp_community' => 'community-s3cret',
        'snmp_username' => 'v3-user-s3cret',
        'snmp_password' => 'auth-s3cret',
        'snmp_priv_passphrase' => 'priv-s3cret',
    ], ['id' => 10]);
    // A title that substitutes the community, as |host_snmp_community| would.
    $this->database->update('data_template_data', ['name_cache' => 'title community-s3cret'], ['local_data_id' => 101]);
    $this->database->insert('settings', ['name' => 'settings_smtp_password', 'value' => 'smtp-s3cret']);
    sample(101, NOW, 95.5);
    evaluate();

    expect(deliver())->toEqual(new DeliveryReport(sent: 1));

    $body = $this->mail->sent[0]['html'];
    expect($body)->toBe("Alert rule 1 opened an incident.<br>\nRule: alert rule 1<br>\nSeries: device core &lt;b&gt;edge&lt;/b&gt;, data source 101, traffic_in<br>\n"
        . "Transition: opened<br>\nValue: 95.5<br>\nTrigger threshold: 90<br>\nTime: 2027-01-15 08:00:00 UTC<br>\nIncident: 1, on the Alert Incidents page (app.php/alerting/incidents/1 on the Kadupul site)");
    foreach (['s3cret', 'SELECT', 'alert_notification', 'mysql:', $this->schema] as $forbidden) {
        \PHPUnit\Framework\Assert::assertStringNotContainsStringIgnoringCase($forbidden, $body . $this->mail->sent[0]['subject']);
    }
    expect([rows()[0]['status'], rows()[0]['attempts'], rows()[0]['sent_at']])->toBe(['sent', '1', (string) NOW]);
});

test('recovery after orphan sends nothing', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    expect(deliver()->sent)->toBe(1);

    // The data source is deleted while the incident is open; its last rates stay in dsstats.
    $this->database->executeStatement('DELETE FROM data_local WHERE id = 101');
    at(NOW + 60);
    expect(evaluate()->orphaned)->toBe(1);
    // A rate that would recover the rule arrives after the orphaning.
    sample(101, NOW + STEP, 10.0);
    at(NOW + STEP);
    evaluate();

    expect(deliver())->toEqual(new DeliveryReport())
        ->and($this->mail->sent)->toHaveCount(1, 'Only the opening was mailed.')
        ->and(array_column(rows(), 'kind'))->toBe(['opened'])
        ->and(StoredIncidents::forRule($this->database, 1)[0]->status)->toBe(IncidentStatus::Orphaned);
});

test('two deliverers on separate sessions never send the same row', function (): void {
    watch(1, 101, 10);
    watch(2, 102, 11);
    sample(101, NOW, 95.0);
    sample(102, NOW, 96.0);
    evaluate();
    $inner = null;
    // While the first deliverer is inside its first send, a second one runs on its own session.
    $this->mail->during = function () use (&$inner): void {
        if ($inner === null) {
            $inner = new DeliveryReport();
            $inner = deliver(other());
        }
    };

    $outer = deliver();

    expect([$outer->sent, $inner->sent])->toBe([1, 1])
        ->and($this->mail->sent)->toHaveCount(2)
        ->and($this->mail->sent[1]['subject'])->not->toBe($this->mail->sent[0]['subject'], 'Each rule was mailed once.')
        ->and(array_column(rows(), 'status'))->toBe(['sent', 'sent'])
        ->and(array_column(rows(), 'attempts'))->toBe(['1', '1']);
});

test('deliverers that read the same due rows claim each once', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    $mine = new DbalNotificationQueue($this->database);
    $theirs = new DbalNotificationQueue(other());
    $lease = NOW + DeliverNotifications::LEASE_SECONDS;

    // Both sessions see the row due before either claims it.
    expect($mine->due(NOW, DeliverNotifications::MAX_ATTEMPTS, 10))->toBe([1])
        ->and($theirs->due(NOW, DeliverNotifications::MAX_ATTEMPTS, 10))->toBe([1]);
    $claim = $mine->claim(1, NOW, DeliverNotifications::MAX_ATTEMPTS, $lease);

    expect($claim)->not->toBeNull()
        ->and($theirs->claim(1, NOW, DeliverNotifications::MAX_ATTEMPTS, $lease))->toBeNull('The second claim finds the row held.')
        ->and($mine->markSent($claim, NOW))->toBeTrue()
        ->and($theirs->claim(1, $lease, DeliverNotifications::MAX_ATTEMPTS, $lease + 900))->toBeNull('A sent row is never claimed again.')
        ->and([rows()[0]['status'], rows()[0]['attempts']])->toBe(['sent', '1']);
});

test('an expired claim is delivered again', function (): void {
    watch(1, 101, 10);
    sample(101, NOW, 95.0);
    evaluate();
    // A deliverer claimed the row and died before it reported back.
    expect((new DbalNotificationQueue(other()))->claim(1, NOW, DeliverNotifications::MAX_ATTEMPTS, NOW + DeliverNotifications::LEASE_SECONDS))->not->toBeNull();

    at(NOW + DeliverNotifications::LEASE_SECONDS - 1);
    expect(deliver())->toEqual(new DeliveryReport());
    at(NOW + DeliverNotifications::LEASE_SECONDS);
    expect(deliver())->toEqual(new DeliveryReport(sent: 1))
        ->and([rows()[0]['status'], rows()[0]['attempts']])->toBe(['sent', '2']);
});

/** Writes the notification row, then fails, as a lost connection after the insert would. */
final readonly class FailingNotifications implements NotificationQueue
{
    public function __construct(private NotificationQueue $inner) {}

    public function enqueue(int $incidentId, Transition $kind, float $value, float $threshold, int $queuedAt): void
    {
        $this->inner->enqueue($incidentId, $kind, $value, $threshold, $queuedAt);
        throw new \RuntimeException('injected failure after the notification insert');
    }

    public function failExpiredClaims(int $now, int $maxAttempts): int
    {
        return $this->inner->failExpiredClaims($now, $maxAttempts);
    }

    public function due(int $now, int $maxAttempts, int $limit): array
    {
        return $this->inner->due($now, $maxAttempts, $limit);
    }

    public function claim(int $id, int $now, int $maxAttempts, int $leaseUntil): ?ClaimedNotification
    {
        return $this->inner->claim($id, $now, $maxAttempts, $leaseUntil);
    }

    public function markSent(ClaimedNotification $claim, int $sentAt): bool
    {
        return $this->inner->markSent($claim, $sentAt);
    }

    public function markSuppressed(ClaimedNotification $claim, string $reason): bool
    {
        return $this->inner->markSuppressed($claim, $reason);
    }

    public function markAttemptFailed(ClaimedNotification $claim, string $error, ?int $retryAt): bool
    {
        return $this->inner->markAttemptFailed($claim, $error, $retryAt);
    }
}

/** Runs $after once batchAfter() has read the batch, as a delete by another session would. */
final class RacingRules implements RuleRepository
{
    public function __construct(private readonly RuleRepository $inner, private ?\Closure $after) {}

    public function batchAfter(int $afterRuleId, int $limit): array
    {
        $batch = $this->inner->batchAfter($afterRuleId, $limit);
        if ($this->after !== null) {
            ($this->after)();
            $this->after = null;
        }

        return $batch;
    }

    public function lock(int $ruleId): AlertRule|UnusableRuleRecord|null
    {
        return $this->inner->lock($ruleId);
    }

    public function orphanedRuleIds(int $limit): array
    {
        return $this->inner->orphanedRuleIds($limit);
    }
}

/** Runs $during inside the rule's transaction, after the rule lock and before the state write. */
final class StatesWithAProbe implements RuleStateStore
{
    public function __construct(private readonly RuleStateStore $inner, public ?\Closure $during = null) {}

    public function load(array $ruleIds): array
    {
        return $this->inner->load($ruleIds);
    }

    public function lock(int $ruleId): RuleState|UnusableRuleRecord|null
    {
        return $this->inner->lock($ruleId);
    }

    public function save(int $ruleId, RuleState $state): void
    {
        if ($this->during !== null) {
            ($this->during)();
        }
        $this->inner->save($ruleId, $state);
    }

    public function delete(array $ruleIds): void
    {
        $this->inner->delete($ruleIds);
    }
}
