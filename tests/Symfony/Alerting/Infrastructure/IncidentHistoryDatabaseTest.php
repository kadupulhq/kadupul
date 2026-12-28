<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\IncidentHistoryDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Result;
use Kadupul\Alerting\Application\HistoryPruneReport;
use Kadupul\Alerting\Domain\HistoryRetention;
use Kadupul\Alerting\Infrastructure\Dbal\DbalIncidentHistory;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PDO;

// Uses only a test-owned schema, populated from the shipped DDL.

beforeEach(function (): void {
    $this->administrator = null;
    $this->schema = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->administrator = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, strlen('mysql:')), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $this->schema = 'alert_retention_' . bin2hex(random_bytes(8));
    $this->administrator->exec('CREATE DATABASE `' . $this->schema . '`');
    $this->parameters = ['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306),
        'user' => $user, 'password' => $password, 'charset' => 'utf8mb4', 'dbname' => $this->schema, 'wrapperClass' => HistoryProbeConnection::class];
    $database = DriverManager::getConnection($this->parameters);
    expect($database)->toBeInstanceOf(HistoryProbeConnection::class);
    $this->database = $database;
    $sql = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');
    expect($sql)->toBeString();
    foreach (['alert_incident', 'alert_notification'] as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match))->toBe(1);
        $this->database->executeStatement($match[0]);
    }
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->schema !== null) {
        $this->administrator?->exec('DROP DATABASE `' . $this->schema . '`');
    }
});

test('preview then deletion keeps active history and deletes whole ended groups', function (): void {
    incident(1);
    incident(2, 'orphaned');
    incident(3, 'open', null, 3);
    incident(4, 'acknowledged', null, 4);
    incident(5);
    notification(1, 'sent');
    notification(1, 'suppressed');
    notification(2, 'failed');
    notification(3, 'sent');
    notification(4, 'sent');
    // Pre-existing orphan notification is outside this incident-based sweep.
    notification(99, 'sent');
    $retention = new HistoryRetention(1000);
    $expected = new HistoryPruneReport(5, 3, 3, 5);

    expect(store()->prune($retention, false))->toEqual($expected)
        ->and(rowCount('alert_incident'))->toBe(5)
        ->and(rowCount('alert_notification'))->toBe(6)
        ->and(store()->prune($retention, true))->toEqual($expected)
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT id FROM alert_incident ORDER BY id')))->toBe(['3', '4'])
        ->and(array_map('strval', $this->database->fetchFirstColumn('SELECT incident_id FROM alert_notification ORDER BY id')))->toBe(['3', '4', '99'])
        ->and(store()->prune($retention, true))->toEqual(new HistoryPruneReport(2, 0, 0, 4));
});

test('boundary recent and unsettled history is retained', function (string $status, ?int $ended, ?int $active, string $notification, int $queued, int $next, ?int $sent): void {
    incident(1, $status, $ended, $active);
    notification(1, $notification, $queued, $next, $sent);
    expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(1, 0, 0, 1))
        ->and(rowCount('alert_incident'))->toBe(1)
        ->and(rowCount('alert_notification'))->toBe(1);
})->with('protected history');

dataset('protected history', function (): iterable {
    yield 'end boundary' => ['closed', 1000, null, 'sent', 100, 200, 150];
    yield 'future end' => ['closed', 1001, null, 'sent', 100, 200, 150];
    yield 'no end' => ['closed', null, null, 'sent', 100, 200, 150];
    yield 'end before opening' => ['closed', 49, null, 'sent', 100, 200, 150];
    yield 'active reference' => ['closed', 900, 1, 'sent', 100, 200, 150];
    yield 'unknown incident status' => ['damaged', 900, null, 'sent', 100, 200, 150];
    yield 'queued' => ['closed', 900, null, 'queued', 100, 200, null];
    yield 'expired claim' => ['closed', 900, null, 'sending', 100, 200, null];
    yield 'unknown notification status' => ['closed', 900, null, 'damaged', 100, 200, null];
    yield 'recent queue' => ['closed', 900, null, 'failed', 1000, 200, null];
    yield 'recent lease' => ['closed', 900, null, 'suppressed', 100, 1000, null];
    yield 'recent send' => ['closed', 900, null, 'sent', 100, 200, 1000];
    yield 'sent without timestamp' => ['closed', 900, null, 'sent', 100, 200, null];
});

test('one pending notification retains all its settled siblings', function (): void {
    incident(1);
    notification(1, 'sent');
    notification(1, 'queued');
    expect(store()->prune(new HistoryRetention(1000), true)->incidents)->toBe(0)
        ->and(rowCount('alert_notification'))->toBe(2);
});

test('recent acknowledgement keeps the incident', function (): void {
    incident(1);
    $this->database->executeStatement('UPDATE alert_incident SET acknowledged_at = 1000');
    expect(store()->prune(new HistoryRetention(1000), true)->incidents)->toBe(0);
});

test('cursor advances across retained rows and empty pages are successful', function (): void {
    incident(7, 'open', null, 7);
    incident(19);
    expect(store()->prune(new HistoryRetention(1000, 0, 1), true))->toEqual(new HistoryPruneReport(1, 0, 0, 7))
        ->and(store()->prune(new HistoryRetention(1000, 7, 1), true))->toEqual(new HistoryPruneReport(1, 1, 0, 19))
        ->and(store()->prune(new HistoryRetention(1000, 19, 1), true))->toEqual(new HistoryPruneReport(0, 0, 0, 19));
});

test('oversized notification page fails before any delete', function (): void {
    incident(1);
    $this->database->beginTransaction();
    for ($i = 0; $i <= HistoryRetention::MAX_NOTIFICATIONS; $i++) {
        notification(1, 'sent');
    }
    $this->database->commit();
    expect(fn() => store()->prune(new HistoryRetention(1000), true))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('exceeds 1000');
    }, message: 'An oversized notification page was deleted.');
    expect(rowCount('alert_notification'))->toBe(1001)
        ->and(rowCount('alert_incident'))->toBe(1);
});

test('execution with no candidates skips the notification read', function (): void {
    incident(1, 'open', null, 1);
    $this->database->beginTransaction();
    for ($i = 0; $i <= HistoryRetention::MAX_NOTIFICATIONS; $i++) {
        notification(1, 'sent');
    }
    $this->database->commit();
    $this->database->queries = 0;

    expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(1, 0, 0, 1))
        ->and($this->database->queries)->toBe(5, 'Two metadata locks, two table definitions and the page.')
        ->and(rowCount('alert_notification'))->toBe(1001);
});

test('maximum page uses batched reads and deletes', function (): void {
    $this->database->beginTransaction();
    for ($id = 1; $id <= HistoryRetention::MAX_INCIDENTS; $id++) {
        incident($id);
        notification($id, 'sent');
        notification($id, 'failed');
    }
    $this->database->commit();
    $this->database->queries = 0;
    $this->database->statements = 0;

    expect(store()->prune(new HistoryRetention(1000, 0, 500), true))->toEqual(new HistoryPruneReport(500, 500, 1000, 500))
        ->and($this->database->queries)->toBe(7, 'Two metadata locks, two table definitions, the page, the locked candidates and their notifications.')
        ->and($this->database->statements)->toBe(3, 'One isolation setting and two batched deletes.')
        ->and(rowCount('alert_incident'))->toBe(0)
        ->and(rowCount('alert_notification'))->toBe(0);
});

test('incident delete failure rolls back earlier notification deletes and can retry', function (): void {
    incident(1);
    notification(1, 'sent');
    $this->database->executeStatement("CREATE TRIGGER refuse_delete BEFORE DELETE ON alert_incident FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected failure'");
    try {
        store()->prune(new HistoryRetention(1000), true);
        $this->fail('The trigger did not refuse the delete.');
    } catch (\Doctrine\DBAL\Exception) {
        expect($this->database->isTransactionActive())->toBeFalse();
    }
    expect(rowCount('alert_incident'))->toBe(1)
        ->and(rowCount('alert_notification'))->toBe(1);
    $this->database->executeStatement('DROP TRIGGER refuse_delete');
    expect(store()->prune(new HistoryRetention(1000), true)->incidents)->toBe(1);
});

test('a commit failure rolls back the batch', function (): void {
    incident(1);
    notification(1, 'sent');
    $this->database->failCommit = true;
    expect(fn() => store()->prune(new HistoryRetention(1000), true))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Injected commit failure.');
    }, message: 'Commit failure was ignored.');
    expect($this->database->isTransactionActive())->toBeFalse()
        ->and(rowCount('alert_incident'))->toBe(1)
        ->and(rowCount('alert_notification'))->toBe(1);
});

test('an unexpected delete count rolls back the batch', function (): void {
    incident(1);
    notification(1, 'sent');
    $this->database->misreportDelete = true;
    expect(fn() => store()->prune(new HistoryRetention(1000), true))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Alert history changed during cleanup.');
    }, message: 'An unconfirmed delete count was accepted.');
    expect(rowCount('alert_incident'))->toBe(1)
        ->and(rowCount('alert_notification'))->toBe(1);
});

test('metadata is locked before reading the page even when tables are empty', function (): void {
    $other = DriverManager::getConnection($this->parameters);
    $other->executeStatement('SET SESSION lock_wait_timeout = 1');
    $this->database->beforeDataRead = function () use ($other): void {
        expect(fn() => $other->executeStatement('ALTER TABLE alert_notification ENGINE=MyISAM'))->toThrow(LockWaitTimeoutException::class, message: 'The checked engine could change before data was read.');
    };
    try {
        expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(0, 0, 0, 0));
    } finally {
        $other->close();
    }
});

test('caller transaction is refused without rolling back its work', function (): void {
    $this->database->beginTransaction();
    incident(1);
    expect(fn() => store()->prune(new HistoryRetention(1000), true))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('own transaction');
    }, message: 'A caller transaction was used.');
    expect($this->database->isTransactionActive())->toBeTrue()
        ->and(rowCount('alert_incident'))->toBe(1);
    $this->database->rollBack();
});

test('non transactional and temporary tables are refused', function (string $ddl): void {
    incident(1);
    notification(1, 'sent');
    $this->database->executeStatement($ddl);
    expect(fn() => store()->prune(new HistoryRetention(1000), true))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('transactional tables');
    }, message: 'An unsafe table was accepted.');
    expect(rowCount('alert_incident'))->toBe(1);
})->with('unsafe tables');

dataset('unsafe tables', function (): iterable {
    yield ['ALTER TABLE alert_notification ENGINE=MyISAM'];
    yield ['CREATE TEMPORARY TABLE alert_notification (id INT) ENGINE=InnoDB'];
});

test('remote collector is refused before reading tables', function (): void {
    $this->database->executeStatement('DROP TABLE alert_incident');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('primary collector');
    store(2)->prune(new HistoryRetention(1000), false);
});

test('deletion locks notification gaps and rows even when the session uses read committed', function (): void {
    incident(1);
    incident(2);
    notification(2, 'sent');
    $other = DriverManager::getConnection($this->parameters);
    $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    $other->executeStatement('SET SESSION lock_wait_timeout = 1');
    $this->database->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $this->database->beforeDelete = function () use ($other): void {
        foreach ([
            "INSERT INTO alert_notification (incident_id, kind, status, queued_at, next_attempt_at, observed_value, threshold) VALUES (1, 'opened', 'queued', 100, 100, 1, 1)",
            "UPDATE alert_notification SET status = 'queued' WHERE incident_id = 2",
            "UPDATE alert_incident SET status = 'open', active_rule_id = 1 WHERE id = 1",
            'ALTER TABLE alert_notification ENGINE=MyISAM',
        ] as $sql) {
            expect(fn() => $other->executeStatement($sql))->toThrow(LockWaitTimeoutException::class, message: 'A concurrent mutation escaped the retention locks.');
        }
    };
    try {
        expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(2, 2, 1, 2));
    } finally {
        $other->close();
    }
});

test('execution never locks active incidents the evaluator may update', function (): void {
    // Rule ids run opposite to incident ids, as in the orphan sweep that locks by active_rule_id.
    incident(1);
    notification(1, 'sent');
    incident(2, 'open', null, 3);
    incident(3, 'acknowledged', null, 2);
    $other = DriverManager::getConnection($this->parameters);
    $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    $this->database->beforeDelete = function () use ($other): void {
        expect((int) $other->executeStatement(
            "UPDATE alert_incident SET status = 'orphaned', active_rule_id = NULL, ended_at = 950 WHERE active_rule_id IN (2, 3)",
        ))->toBe(2);
    };
    try {
        expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(3, 1, 1, 3));
    } finally {
        $other->close();
    }
    expect(array_map('strval', $this->database->fetchFirstColumn("SELECT id FROM alert_incident WHERE status = 'orphaned' ORDER BY id")))->toBe(['2', '3']);
});

test('an incident reopened between the page and the lock is retained', function (): void {
    incident(1);
    notification(1, 'sent');
    $this->database->beforeLockedRead = function (): void {
        $other = DriverManager::getConnection($this->parameters);
        $other->executeStatement("UPDATE alert_incident SET status = 'open', active_rule_id = 1, ended_at = NULL WHERE id = 1");
        $other->close();
    };
    try {
        expect(store()->prune(new HistoryRetention(1000), true))->toEqual(new HistoryPruneReport(1, 0, 0, 1));
    } catch (DeadlockException $error) {
        // MariaDB 11.6+ innodb_snapshot_isolation refuses the locking read of a row
        // changed after the page snapshot (error 1020) instead of rechecking it.
        expect($error->getMessage())->toContain('1020')
            ->and($this->database->isTransactionActive())->toBeFalse();
    }
    expect(rowCount('alert_incident'))->toBe(1)
        ->and(rowCount('alert_notification'))->toBe(1);
});

function store(int $collector = 1): DbalIncidentHistory
{
    $configuration = test()->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => $collector]);

    return new DbalIncidentHistory(test()->database, $configuration);
}

function incident(int $id, string $status = 'closed', ?int $ended = 900, ?int $active = null): void
{
    test()->database->insert('alert_incident', ['id' => $id, 'rule_id' => $id, 'status' => $status, 'active_rule_id' => $active,
        'opened_at' => 50, 'ended_at' => $ended, 'local_data_id' => 1, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
}

function notification(int $incident, string $status, int $queued = 100, int $next = 200, ?int $sent = 150): void
{
    test()->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'status' => $status,
        'queued_at' => $queued, 'next_attempt_at' => $next, 'sent_at' => $sent, 'observed_value' => 1, 'threshold' => 1]);
}

function rowCount(string $table): int
{
    return (int) test()->database->fetchOne('SELECT COUNT(*) FROM ' . test()->database->quoteSingleIdentifier($table));
}

/** Probes run on the real DBAL connection, after the production locks are held. */
final class HistoryProbeConnection extends Connection
{
    public ?\Closure $beforeDelete = null;
    public ?\Closure $beforeDataRead = null;
    public ?\Closure $beforeLockedRead = null;
    public bool $failCommit = false;
    public bool $misreportDelete = false;
    public int $queries = 0;
    public int $statements = 0;

    public function executeQuery(string $sql, array $params = [], array $types = [], ?\Doctrine\DBAL\Cache\QueryCacheProfile $qcp = null): Result
    {
        $this->queries++;
        if ($this->beforeDataRead !== null && str_starts_with($sql, 'SELECT id, status, active_rule_id')) {
            $probe = $this->beforeDataRead;
            $this->beforeDataRead = null;
            $probe();
        }
        if ($this->beforeLockedRead !== null && str_contains($sql, 'active_rule_id IS NULL')) {
            $probe = $this->beforeLockedRead;
            $this->beforeLockedRead = null;
            $probe();
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->statements++;
        if ($this->beforeDelete !== null && str_starts_with($sql, 'DELETE FROM alert_notification')) {
            $probe = $this->beforeDelete;
            $this->beforeDelete = null;
            $probe();
        }

        $result = parent::executeStatement($sql, $params, $types);

        return $this->misreportDelete && str_starts_with($sql, 'DELETE FROM alert_notification') ? 0 : $result;
    }

    public function commit(): void
    {
        if ($this->failCommit) {
            throw new \RuntimeException('Injected commit failure.');
        }
        parent::commit();
    }
}
