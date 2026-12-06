<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Uses only a test-owned schema, populated from the shipped DDL. */
final class IncidentHistoryDatabaseTest extends TestCase
{
    private ?PDO $administrator = null;
    private ?string $schema = null;
    private HistoryProbeConnection $database;
    /** @var array<string, mixed> */
    private array $parameters;

    protected function setUp(): void
    {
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
        $this->assertInstanceOf(HistoryProbeConnection::class, $database);
        $this->database = $database;
        $sql = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');
        $this->assertIsString($sql);
        foreach (['alert_incident', 'alert_notification'] as $table) {
            $this->assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match));
            $this->database->executeStatement($match[0]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        if ($this->schema !== null) {
            $this->administrator?->exec('DROP DATABASE `' . $this->schema . '`');
        }
    }

    public function testPreviewThenDeletionKeepsActiveHistoryAndDeletesWholeEndedGroups(): void
    {
        $this->incident(1);
        $this->incident(2, 'orphaned');
        $this->incident(3, 'open', null, 3);
        $this->incident(4, 'acknowledged', null, 4);
        $this->incident(5);
        $this->notification(1, 'sent');
        $this->notification(1, 'suppressed');
        $this->notification(2, 'failed');
        $this->notification(3, 'sent');
        $this->notification(4, 'sent');
        // Pre-existing orphan notification is outside this incident-based sweep.
        $this->notification(99, 'sent');
        $retention = new HistoryRetention(1000);
        $expected = new HistoryPruneReport(5, 3, 3, 5);

        $this->assertEquals($expected, $this->store()->prune($retention, false));
        $this->assertSame(5, $this->rowCount('alert_incident'));
        $this->assertSame(6, $this->rowCount('alert_notification'));
        $this->assertEquals($expected, $this->store()->prune($retention, true));
        $this->assertSame(['3', '4'], array_map('strval', $this->database->fetchFirstColumn('SELECT id FROM alert_incident ORDER BY id')));
        $this->assertSame(['3', '4', '99'], array_map('strval', $this->database->fetchFirstColumn('SELECT incident_id FROM alert_notification ORDER BY id')));
        $this->assertEquals(new HistoryPruneReport(2, 0, 0, 4), $this->store()->prune($retention, true));
    }

    #[DataProvider('protectedHistory')]
    public function testBoundaryRecentAndUnsettledHistoryIsRetained(string $status, ?int $ended, ?int $active, string $notification, int $queued, int $next, ?int $sent): void
    {
        $this->incident(1, $status, $ended, $active);
        $this->notification(1, $notification, $queued, $next, $sent);
        $this->assertEquals(new HistoryPruneReport(1, 0, 0, 1), $this->store()->prune(new HistoryRetention(1000), true));
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->assertSame(1, $this->rowCount('alert_notification'));
    }

    public static function protectedHistory(): iterable
    {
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
    }

    public function testOnePendingNotificationRetainsAllItsSettledSiblings(): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->notification(1, 'queued');
        $this->assertSame(0, $this->store()->prune(new HistoryRetention(1000), true)->incidents);
        $this->assertSame(2, $this->rowCount('alert_notification'));
    }

    public function testRecentAcknowledgementKeepsTheIncident(): void
    {
        $this->incident(1);
        $this->database->executeStatement('UPDATE alert_incident SET acknowledged_at = 1000');
        $this->assertSame(0, $this->store()->prune(new HistoryRetention(1000), true)->incidents);
    }

    public function testCursorAdvancesAcrossRetainedRowsAndEmptyPagesAreSuccessful(): void
    {
        $this->incident(7, 'open', null, 7);
        $this->incident(19);
        $this->assertEquals(new HistoryPruneReport(1, 0, 0, 7), $this->store()->prune(new HistoryRetention(1000, 0, 1), true));
        $this->assertEquals(new HistoryPruneReport(1, 1, 0, 19), $this->store()->prune(new HistoryRetention(1000, 7, 1), true));
        $this->assertEquals(new HistoryPruneReport(0, 0, 0, 19), $this->store()->prune(new HistoryRetention(1000, 19, 1), true));
    }

    public function testOversizedNotificationPageFailsBeforeAnyDelete(): void
    {
        $this->incident(1);
        $this->database->beginTransaction();
        for ($i = 0; $i <= HistoryRetention::MAX_NOTIFICATIONS; $i++) {
            $this->notification(1, 'sent');
        }
        $this->database->commit();
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('An oversized notification page was deleted.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('exceeds 1000', $error->getMessage());
        }
        $this->assertSame(1001, $this->rowCount('alert_notification'));
        $this->assertSame(1, $this->rowCount('alert_incident'));
    }

    public function testExecutionWithNoCandidatesSkipsTheNotificationRead(): void
    {
        $this->incident(1, 'open', null, 1);
        $this->database->beginTransaction();
        for ($i = 0; $i <= HistoryRetention::MAX_NOTIFICATIONS; $i++) {
            $this->notification(1, 'sent');
        }
        $this->database->commit();
        $this->database->queries = 0;

        $this->assertEquals(new HistoryPruneReport(1, 0, 0, 1), $this->store()->prune(new HistoryRetention(1000), true));
        $this->assertSame(5, $this->database->queries, 'Two metadata locks, two table definitions and the page.');
        $this->assertSame(1001, $this->rowCount('alert_notification'));
    }

    public function testMaximumPageUsesBatchedReadsAndDeletes(): void
    {
        $this->database->beginTransaction();
        for ($id = 1; $id <= HistoryRetention::MAX_INCIDENTS; $id++) {
            $this->incident($id);
            $this->notification($id, 'sent');
            $this->notification($id, 'failed');
        }
        $this->database->commit();
        $this->database->queries = 0;
        $this->database->statements = 0;

        $this->assertEquals(new HistoryPruneReport(500, 500, 1000, 500), $this->store()->prune(new HistoryRetention(1000, 0, 500), true));
        $this->assertSame(7, $this->database->queries, 'Two metadata locks, two table definitions, the page, the locked candidates and their notifications.');
        $this->assertSame(3, $this->database->statements, 'One isolation setting and two batched deletes.');
        $this->assertSame(0, $this->rowCount('alert_incident'));
        $this->assertSame(0, $this->rowCount('alert_notification'));
    }

    public function testIncidentDeleteFailureRollsBackEarlierNotificationDeletesAndCanRetry(): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->database->executeStatement("CREATE TRIGGER refuse_delete BEFORE DELETE ON alert_incident FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected failure'");
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('The trigger did not refuse the delete.');
        } catch (\Doctrine\DBAL\Exception) {
            $this->assertFalse($this->database->isTransactionActive());
        }
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->assertSame(1, $this->rowCount('alert_notification'));
        $this->database->executeStatement('DROP TRIGGER refuse_delete');
        $this->assertSame(1, $this->store()->prune(new HistoryRetention(1000), true)->incidents);
    }

    public function testACommitFailureRollsBackTheBatch(): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->database->failCommit = true;
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('Commit failure was ignored.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected commit failure.', $error->getMessage());
        }
        $this->assertFalse($this->database->isTransactionActive());
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->assertSame(1, $this->rowCount('alert_notification'));
    }

    public function testAnUnexpectedDeleteCountRollsBackTheBatch(): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->database->misreportDelete = true;
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('An unconfirmed delete count was accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Alert history changed during cleanup.', $error->getMessage());
        }
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->assertSame(1, $this->rowCount('alert_notification'));
    }

    public function testMetadataIsLockedBeforeReadingThePageEvenWhenTablesAreEmpty(): void
    {
        $other = DriverManager::getConnection($this->parameters);
        $other->executeStatement('SET SESSION lock_wait_timeout = 1');
        $this->database->beforeDataRead = function () use ($other): void {
            try {
                $other->executeStatement('ALTER TABLE alert_notification ENGINE=MyISAM');
                $this->fail('The checked engine could change before data was read.');
            } catch (LockWaitTimeoutException) {
                $this->addToAssertionCount(1);
            }
        };
        try {
            $this->assertEquals(new HistoryPruneReport(0, 0, 0, 0), $this->store()->prune(new HistoryRetention(1000), true));
        } finally {
            $other->close();
        }
    }

    public function testCallerTransactionIsRefusedWithoutRollingBackItsWork(): void
    {
        $this->database->beginTransaction();
        $this->incident(1);
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('A caller transaction was used.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('own transaction', $error->getMessage());
        }
        $this->assertTrue($this->database->isTransactionActive());
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->database->rollBack();
    }

    #[DataProvider('unsafeTables')]
    public function testNonTransactionalAndTemporaryTablesAreRefused(string $ddl): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->database->executeStatement($ddl);
        try {
            $this->store()->prune(new HistoryRetention(1000), true);
            $this->fail('An unsafe table was accepted.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('transactional tables', $error->getMessage());
        }
        $this->assertSame(1, $this->rowCount('alert_incident'));
    }

    public static function unsafeTables(): iterable
    {
        yield ['ALTER TABLE alert_notification ENGINE=MyISAM'];
        yield ['CREATE TEMPORARY TABLE alert_notification (id INT) ENGINE=InnoDB'];
    }

    public function testRemoteCollectorIsRefusedBeforeReadingTables(): void
    {
        $this->database->executeStatement('DROP TABLE alert_incident');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('primary collector');
        $this->store(2)->prune(new HistoryRetention(1000), false);
    }

    public function testDeletionLocksNotificationGapsAndRowsEvenWhenTheSessionUsesReadCommitted(): void
    {
        $this->incident(1);
        $this->incident(2);
        $this->notification(2, 'sent');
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
                try {
                    $other->executeStatement($sql);
                    $this->fail('A concurrent mutation escaped the retention locks.');
                } catch (LockWaitTimeoutException) {
                    $this->addToAssertionCount(1);
                }
            }
        };
        try {
            $this->assertEquals(new HistoryPruneReport(2, 2, 1, 2), $this->store()->prune(new HistoryRetention(1000), true));
        } finally {
            $other->close();
        }
    }

    public function testExecutionNeverLocksActiveIncidentsTheEvaluatorMayUpdate(): void
    {
        // Rule ids run opposite to incident ids, as in the orphan sweep that locks by active_rule_id.
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->incident(2, 'open', null, 3);
        $this->incident(3, 'acknowledged', null, 2);
        $other = DriverManager::getConnection($this->parameters);
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->database->beforeDelete = function () use ($other): void {
            $this->assertSame(2, (int) $other->executeStatement(
                "UPDATE alert_incident SET status = 'orphaned', active_rule_id = NULL, ended_at = 950 WHERE active_rule_id IN (2, 3)",
            ));
        };
        try {
            $this->assertEquals(new HistoryPruneReport(3, 1, 1, 3), $this->store()->prune(new HistoryRetention(1000), true));
        } finally {
            $other->close();
        }
        $this->assertSame(['2', '3'], array_map('strval', $this->database->fetchFirstColumn("SELECT id FROM alert_incident WHERE status = 'orphaned' ORDER BY id")));
    }

    public function testAnIncidentReopenedBetweenThePageAndTheLockIsRetained(): void
    {
        $this->incident(1);
        $this->notification(1, 'sent');
        $this->database->beforeLockedRead = function (): void {
            $other = DriverManager::getConnection($this->parameters);
            $other->executeStatement("UPDATE alert_incident SET status = 'open', active_rule_id = 1, ended_at = NULL WHERE id = 1");
            $other->close();
        };
        try {
            $this->assertEquals(new HistoryPruneReport(1, 0, 0, 1), $this->store()->prune(new HistoryRetention(1000), true));
        } catch (DeadlockException $error) {
            // MariaDB 11.6+ innodb_snapshot_isolation refuses the locking read of a row
            // changed after the page snapshot (error 1020) instead of rechecking it.
            $this->assertStringContainsString('1020', $error->getMessage());
            $this->assertFalse($this->database->isTransactionActive());
        }
        $this->assertSame(1, $this->rowCount('alert_incident'));
        $this->assertSame(1, $this->rowCount('alert_notification'));
    }

    private function store(int $collector = 1): DbalIncidentHistory
    {
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => $collector]);

        return new DbalIncidentHistory($this->database, $configuration);
    }

    private function incident(int $id, string $status = 'closed', ?int $ended = 900, ?int $active = null): void
    {
        $this->database->insert('alert_incident', ['id' => $id, 'rule_id' => $id, 'status' => $status, 'active_rule_id' => $active,
            'opened_at' => 50, 'ended_at' => $ended, 'local_data_id' => 1, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
    }

    private function notification(int $incident, string $status, int $queued = 100, int $next = 200, ?int $sent = 150): void
    {
        $this->database->insert('alert_notification', ['incident_id' => $incident, 'kind' => 'opened', 'status' => $status,
            'queued_at' => $queued, 'next_attempt_at' => $next, 'sent_at' => $sent, 'observed_value' => 1, 'threshold' => 1]);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->database->fetchOne('SELECT COUNT(*) FROM ' . $this->database->quoteIdentifier($table));
    }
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
