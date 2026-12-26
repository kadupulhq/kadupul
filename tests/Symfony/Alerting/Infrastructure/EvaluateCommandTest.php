<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Infrastructure\EvaluateCommand;

use Doctrine\DBAL\DriverManager;
use Kadupul\Alerting\Application\AlertingConfiguration;
use Kadupul\Alerting\Application\Command\NotifyAdministrator;
use Kadupul\Alerting\Application\DeliverNotifications;
use Kadupul\Alerting\Application\DeliveryReport;
use Kadupul\Alerting\Application\EvaluateRules;
use Kadupul\Alerting\Application\Port\AlertingLog;
use Kadupul\Alerting\Application\Port\AlertingSettings;
use Kadupul\Alerting\Application\Port\NotificationDrain;
use Kadupul\Alerting\Application\Port\RunLock;
use Kadupul\Alerting\Application\RunAlerting;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Evaluation\Transition;
use Kadupul\Alerting\Domain\Rule\AlertRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\Alerting\Infrastructure\Dbal\DbalAlertingSettings;
use Kadupul\Alerting\Infrastructure\Logging\OperatorAlertingLog;
use Kadupul\Alerting\Infrastructure\Symfony\EvaluateCommand;
use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Legacy\MainDatabaseOperatorLog;
use Kadupul\Tests\Alerting\Fakes\FixedAdministrator;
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
use Kadupul\Tests\Alerting\Fakes\RecordingMailDelivery;
use Kadupul\Tests\Alerting\Fakes\RecordingNotificationDrain;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->roots = [];
    $this->clock = new MockClock(new \DateTimeImmutable('@' . NOW));
    $this->rates = new InMemoryRateSource(clock: $this->clock);
    $this->states = new InMemoryRuleStateStore();
    $this->rules = new InMemoryRuleRepository($this->states);
    $this->lock = new InMemoryRunLock();
    $this->drain = new RecordingNotificationDrain(new DeliveryReport(sent: 1));
    $this->logger = new RecordingLogger();
    $this->settings = new FixedAlertingSettings(new AlertingConfiguration(true, 100, 30.0));
    foreach ([1, 2] as $id) {
        $this->rules->add(new AlertRule($id, new SeriesKey(100 + $id, 'traffic_in'), new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 1)));
        $this->rates->put(new SeriesKey(100 + $id, 'traffic_in'), new Observation(95.0, NOW, 300));
    }
});

function tester(?AlertingLog $log = null, ?NotificationDrain $drain = null): CommandTester
{
    $log ??= test()->logger;
    $drain ??= test()->drain;
    $incidents = new InMemoryIncidentRepository();
    $notifications = new InMemoryNotificationQueue($incidents);
    $clock = new MockClockAdapter(test()->clock);
    $evaluate = new EvaluateRules(test()->rates, new InMemoryBaselineSource(), test()->rules, test()->states, $incidents, $notifications, new InMemoryEvaluationCursor(), $clock, new InMemoryTransactionRunner(test()->states, $incidents, $notifications), $log);

    return new CommandTester(new EvaluateCommand(new RunAlerting(test()->settings, test()->lock, $evaluate, $drain, $clock, $log, new InMemoryInactiveWarningRecord()), $log));
}

/**
 * The production log chain into a temporary installation's log/cacti.log:
 * a poller-started run's stdout and stderr go to /dev/null, so this file
 * is the only place its warnings and errors survive.
 *
 * @return array{AlertingLog, string}
 */
function cactiLog(\Doctrine\DBAL\Connection $settings): array
{
    $root = sys_get_temp_dir() . '/kadupul-alerting-log-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    test()->roots = [...test()->roots, $root];
    $log = new OperatorAlertingLog(new MainDatabaseOperatorLog($settings, new LegacyOperatorLog($root, new Filesystem(), new MockClock('2026-03-04 05:06:07'))));

    return [$log, $root . '/log/cacti.log'];
}

afterEach(function (): void {
    (new Filesystem())->remove($this->roots);
});

function settingsDatabase(): \Doctrine\DBAL\Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

    return $db;
}

test('a runs warning and error reach cacti log', function (): void {
    [$log, $file] = cactiLog(settingsDatabase());
    $this->rules->unusable[3] = 'alert_rule.comparator is not a known comparator.';
    $this->lock->releaseFails = true;
    expect(tester($log)->execute([]))->toBe(0);

    $this->rates->failure = new \RuntimeException('SELECT secret FROM somewhere');
    expect(tester($log)->execute([]))->toBe(1);

    $lines = file($file, FILE_IGNORE_NEW_LINES);
    expect($lines)->toContain('03/04/2026 05:06:07 - ALERTING WARNING: The alerting evaluate lock was not held at release; it ends with the database session.')
        ->toContain('03/04/2026 05:06:07 - ALERTING ERROR: Alert evaluation failed: RuntimeException')
        ->and(preg_grep('/^03\/04\/2026 05:06:07 - ALERTING WARNING: .*\b3\b.*not a known comparator/', $lines))->not->toBeEmpty('The unusable rule is named in the log.')
        ->and((string) file_get_contents($file))->not->toContain('SELECT secret');
});

test('an unreachable database is logged to cacti log', function (): void {
    // The poller's run cannot read settings or log settings: the error must still land.
    $database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'password' => 'not-a-real-secret', 'dbname' => 'cacti']);
    $this->settings = new DbalAlertingSettings($database);
    [$log, $file] = cactiLog($database);

    expect(tester($log)->execute([]))->toBe(1);
    $text = (string) file_get_contents($file);
    expect($text)->toMatch('/^03\/04\/2026 05:06:07 - ALERTING ERROR: Alert evaluation failed: [A-Za-z]+Exception\n$/D')
        ->not->toContain('not-a-real-secret')
        ->not->toContain('127.0.0.1');
});

test('exits zero after evaluating', function (): void {
    $tester = tester();

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("Alert rules: 2 evaluated, 0 already counted, 0 skipped as unusable, 0 orphaned.\nNotifications: 1 sent, 0 retrying, 0 failed, 0 suppressed, 0 lost.\n")
        ->and($this->states->saved)->toHaveCount(2);
});

test('exits zero with an inactive message when alerting is off', function (): void {
    $this->settings = new FixedAlertingSettings(new AlertingConfiguration(false));
    $tester = tester();

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("inactive: alerting is disabled (alerting_enable is off).\n")
        ->and($this->rates->requests)->toBe([])
        ->and($this->lock->events)->toBe([])
        ->and($this->drain->calls)->toBe([]);
});

test('exits two when the rate source is unavailable', function (): void {
    $this->rates->available = false;
    $tester = tester();

    expect($tester->execute([]))->toBe(EvaluateCommand::RATE_SOURCE_UNAVAILABLE)
        ->and(EvaluateCommand::RATE_SOURCE_UNAVAILABLE)->toBe(2)
        ->and($tester->getDisplay())->toStartWith("inactive: rate source unavailable (dsstats_enable must be on).\n")
        ->and($this->states->saved)->toBe([]);
});

test('exits nonzero when the database is unavailable', function (): void {
    // Port 1 on loopback refuses at once: the database is unreachable, not slow.
    $database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'password' => 'not-a-real-secret', 'dbname' => 'cacti']);
    $this->settings = new DbalAlertingSettings($database);
    $tester = tester();

    expect($tester->execute([]))->toBe(1);
    $display = $tester->getDisplay();
    expect($display)->toContain('Alert evaluation failed')
        ->not->toContain('not-a-real-secret')
        ->not->toInclude('127.0.0.1', 'Driver messages can name the server; only the class is shown.')
        ->and($this->lock->events)->toBe([])
        ->and($this->logger->records[0]['level'] ?? null)->toBe('error')
        ->and(json_encode($this->logger->records, JSON_THROW_ON_ERROR))->not->toContain('not-a-real-secret');
});

test('exits one when evaluation fails and releases the lock', function (): void {
    $this->rates->failure = new \RuntimeException('SELECT secret FROM somewhere');
    $tester = tester();

    expect($tester->execute([]))->toBe(1)
        ->and($tester->getDisplay())->not->toContain('SELECT')
        ->and($this->lock->events)->toBe(['acquire evaluate', 'release evaluate', 'acquire deliver', 'release deliver']);
});

test('a queued recovery is still sent when every evaluation fails', function (): void {
    // A recovery decided by an earlier run, then a failure that repeats on every run.
    $incidents = new InMemoryIncidentRepository();
    $queue = new InMemoryNotificationQueue($incidents);
    $incident = $incidents->open(7, NOW - 900);
    $incidents->close(7, NOW - 300);
    $queue->enqueue($incident, Transition::Recovered, 70.0, 80.0, NOW - 300);
    $mail = new RecordingMailDelivery();
    $administrator = new FixedAdministrator();
    $deliver = new DeliverNotifications($queue, new NotifyAdministrator($administrator, $administrator, $mail), new MockClockAdapter($this->clock), $this->logger);
    $drain = new class ($deliver) implements NotificationDrain {
        public function __construct(private readonly DeliverNotifications $deliver) {}

        public function drain(int $batchSize, float $budgetSeconds): DeliveryReport
        {
            return ($this->deliver)($batchSize, $budgetSeconds);
        }
    };
    $this->rates->failure = new \RuntimeException('Lost connection to server during query');

    expect(tester(drain: $drain)->execute([]))->toBe(1, 'The run still fails.')
        ->and(array_column($mail->sent, 'subject'))->toBe(['Alert rule 7 recovered'])
        ->and($queue->rows[array_key_first($queue->rows)]['status'])->toBe('sent');
});

test('exits one when delivery fails', function (): void {
    $this->drain->failure = new \RuntimeException('The alert notification worker failed.');
    $tester = tester();

    expect($tester->execute([]))->toBe(1)
        ->and($this->states->saved)->toHaveCount(2, 'The evaluation before the failed delivery stays committed.');
});

test('a second concurrent run exits zero without evaluating', function (): void {
    $this->lock->elsewhere = [RunLock::EVALUATE];
    $tester = tester();

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toBe("skipped: another alert evaluation is running.\n")
        ->and($this->rates->requests)->toBe([])
        ->and($this->states->saved)->toBe([]);
});

test('unusable rules are reported but do not change the exit status', function (): void {
    $this->rules->unusable[3] = 'alert_rule.comparator is not a known comparator.';
    $tester = tester();

    // The run completed and moved past the rule (ADR 0011 decision 8); the warning is in the log.
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('1 skipped as unusable');
});

test('a busy deliverer is reported', function (): void {
    $this->lock->elsewhere = [RunLock::DELIVER];
    $tester = tester();

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toEndWith("Notifications: another delivery is running.\n");
});

test('options reach the run', function (): void {
    $tester = tester();

    expect($tester->execute(['--batch-size' => '1', '--budget' => '0', '--delivery-batch-size' => '3']))->toBe(0)
        ->and($tester->getDisplay())->toStartWith('Alert rules: 1 evaluated,')
        ->and($this->drain->calls)->toBe([[3, 0.0]]);
});

dataset('invalid options', function (): iterable {
    yield 'zero batch' => ['--batch-size', '0'];
    yield 'negative batch' => ['--batch-size', '-5'];
    yield 'decimal batch' => ['--batch-size', '1.5'];
    yield 'exponent batch' => ['--batch-size', '1e3'];
    yield 'batch above the cap' => ['--batch-size', '10001'];
    yield 'padded batch' => ['--batch-size', ' 5'];
    yield 'negative budget' => ['--budget', '-1'];
    yield 'text budget' => ['--budget', 'soon'];
    yield 'budget above the cap' => ['--budget', '3601'];
    yield 'zero delivery batch' => ['--delivery-batch-size', '0'];
});

test('rejects an invalid option before reading anything', function (string $option, string $value): void {
    $settings = new FixedAlertingSettings(new AlertingConfiguration(true));
    $this->settings = $settings;
    $tester = tester();

    expect($tester->execute([$option => $value]))->toBe(1)
        ->and($tester->getDisplay())->toContain($option)
        ->and($settings->reads)->toBe(0)
        ->and($this->lock->events)->toBe([]);
})->with('invalid options');

test('a fractional budget is accepted', function (): void {
    $tester = tester();

    expect($tester->execute(['--budget' => '2.5']))->toBe(0)
        ->and($this->drain->calls)->toBe([[RunAlerting::DELIVERY_BATCH_SIZE, 2.5]]);
});

test('the command is registered in the kernel', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $kernel->getContainer()->get('test.service_container')->set(AlertingSettings::class, new FixedAlertingSettings(new AlertingConfiguration(false)));
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        expect($tester->run(['command' => 'kadupul:alerting:evaluate']))->toBe(0)
            ->and($tester->getDisplay())->toBe("inactive: alerting is disabled (alerting_enable is off).\n")
            ->and($kernel->getContainer()->get('test.service_container')->get(AlertingLog::class))->toBeInstanceOf(OperatorAlertingLog::class, 'Alerting logs to cacti.log, not the stderr logger.');
    } finally {
        $kernel->shutdown();
    }
});

test('the delivery worker can read the use case from a production container', function (): void {
    // bin/legacy-alerting-deliver.php reads it with get(), which only reaches public services.
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        expect($kernel->getContainer()->get(DeliverNotifications::class))->toBeInstanceOf(DeliverNotifications::class);
    } finally {
        $kernel->shutdown();
    }
});
