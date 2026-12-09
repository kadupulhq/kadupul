<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupUnsupported;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Kadupul\Platform\Infrastructure\Persistence\DbalRrdCleanerStore;
use PHPUnit\Framework\TestCase;

/**
 * The RRD Cleaner's scan and queue tables on a disposable cacti.sql schema:
 * what each write leaves in data_source_purge_temp and data_source_purge_action.
 */
final class DbalRrdCleanerStoreNativeTest extends TestCase
{
    use NativeLegacyInstallation;

    private ?Connection $connection = null;
    /** @var list<AuditEvent> */
    private array $events = [];
    private bool $auditFails = false;

    protected function tearDown(): void
    {
        $this->connection?->close();
        $this->uninstallLegacy();
    }

    public function testEmptyAndOversizedSelectionsWriteNothing(): void
    {
        $store = $this->store();
        $this->scanRow('a.rrd', 0);

        self::assertSame([], $store->findUnused([]));
        foreach ([[], range(1, RrdCleanerStore::MAX_SELECTION + 1)] as $ids) {
            try {
                $store->queue(42, RrdCleanupAction::Delete, $ids);
                self::fail('An invalid selection was queued.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Invalid RRD Cleaner selection.', $error->getMessage());
            }
        }
        self::assertSame([['a.rrd', '0']], $this->rows('data_source_purge_temp'));
        self::assertSame([], $this->rows('data_source_purge_action'));
        self::assertSame([], $this->events, 'nothing was attempted, so nothing was audited');
    }

    public function testASelectionNoLongerUnusedQueuesNothing(): void
    {
        $store = $this->store();
        $used = $this->scanRow('used.rrd', 1);

        // The file became used after the list was shown; an ID that is gone is ignored too.
        self::assertSame(0, $store->queue(42, RrdCleanupAction::Archive, [$used, $used + 100]));
        self::assertSame([['used.rrd', '1']], $this->rows('data_source_purge_temp'));
        self::assertSame([], $this->rows('data_source_purge_action'));
        self::assertSame([[42, 'platform.rrdcleaner.archive', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]], $this->audited());
    }

    public function testARescanRecordsFullBatchesAndEmptiesTheQueue(): void
    {
        $store = $this->store();
        $this->scanRow('stale.rrd', 0);
        $this->connection()->insert('data_source_purge_action', ['name' => 'queued.rrd', 'local_data_id' => 0, 'action' => RrdCleanupAction::Delete->value]);
        $this->connection()->insert('data_template_data', ['local_data_id' => 5, 'data_template_id' => 0, 'name_cache' => 'in use', 'data_source_path' => '<path_rra>/used.rrd']);

        // Exactly one full batch: it is written inside the loop, and the empty remainder writes nothing.
        $files = (static function (): \Generator {
            for ($i = 0; $i < 400; $i++) {
                yield new RrdFileRecord(sprintf('host/%03d.rrd', $i), $i, 1700000000 + $i);
            }
        })();
        self::assertSame(400, $store->replaceScan(42, $files));

        self::assertSame(400, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM data_source_purge_temp WHERE in_cacti = 0'));
        self::assertSame(['5', '1'], array_values(array_map('strval', (array) $this->connection()->fetchNumeric("SELECT local_data_id, in_cacti FROM data_source_purge_temp WHERE name = 'used.rrd'"))));
        self::assertSame(['399', '1700000399'], array_values(array_map('strval', (array) $this->connection()->fetchNumeric("SELECT size, UNIX_TIMESTAMP(last_mod) FROM data_source_purge_temp WHERE name = 'host/399.rrd'"))));
        self::assertFalse($this->connection()->fetchOne("SELECT 1 FROM data_source_purge_temp WHERE name = 'stale.rrd'"));
        self::assertSame([], $this->rows('data_source_purge_action'));

        // A scan that finds nothing still replaces the list.
        self::assertSame(0, $store->replaceScan(42, []));
        self::assertSame([['used.rrd', '1']], $this->rows('data_source_purge_temp'));
    }

    public function testWindowsWithLocalStorageQueuesNothingButStillRescans(): void
    {
        $store = $this->store('Windows');
        $unused = $this->scanRow('a.rrd', 0);
        $this->connection()->insert('data_source_purge_action', ['name' => 'queued.rrd', 'local_data_id' => 0, 'action' => RrdCleanupAction::Archive->value]);

        self::assertFalse($store->cleanupSupported());
        foreach ([static fn() => $store->queue(42, RrdCleanupAction::Delete, [$unused]), static fn() => $store->queueAll(42, RrdCleanupAction::Delete)] as $write) {
            try {
                $write();
                self::fail('Cleanup was queued where it cannot run.');
            } catch (RrdCleanupUnsupported $error) {
                self::assertSame(RrdCleanupUnsupported::MESSAGE, $error->getMessage());
            }
        }
        self::assertSame([['a.rrd', '0']], $this->rows('data_source_purge_temp'));
        self::assertSame([['queued.rrd', '3']], $this->rows('data_source_purge_action'));

        // The rescan still runs, and keeps the queue only the operator can work through now.
        self::assertSame(1, $store->replaceScan(42, [new RrdFileRecord('b.rrd', 1, 1700000000)]));
        self::assertSame([['b.rrd', '0']], $this->rows('data_source_purge_temp'));
        self::assertSame([['queued.rrd', '3']], $this->rows('data_source_purge_action'));
        self::assertSame([
            [42, 'platform.rrdcleaner.delete', AuditEvent::DENIED, AuditEvent::DENIED],
            [42, 'platform.rrdcleaner.delete_all', AuditEvent::DENIED, AuditEvent::DENIED],
            [42, 'platform.rrdcleaner.rescan', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED],
        ], $this->audited());

        // Proxy storage is the one Windows configuration whose files the poller can clean.
        self::assertSame(1, $this->connection()->update('settings', ['value' => '1'], ['name' => 'storage_location']));
        self::assertTrue($store->cleanupSupported());
    }

    public function testAnAuditFailureCannotChangeACommittedQueue(): void
    {
        $store = $this->store();
        $this->scanRow('a.rrd', 0);
        $this->scanRow('used.rrd', 1);
        $this->auditFails = true;

        self::assertSame(1, $store->queueAll(42, RrdCleanupAction::Delete));
        self::assertSame([['used.rrd', '1']], $this->rows('data_source_purge_temp'));
        self::assertSame([['a.rrd', '1']], $this->rows('data_source_purge_action'));
    }

    public function testAnUnexpectedRowIsRefusedRatherThanListedAsFileZero(): void
    {
        $database = $this->createMock(Connection::class);
        $database->method('fetchAllAssociative')->willReturn([['id' => null, 'name' => 'a.rrd', 'name_cache' => '', 'local_data_id' => 0,
            'data_template_id' => 0, 'data_template_name' => null, 'last_mod' => '2026-10-07 10:00:00', 'size' => 1]]);
        $store = new DbalRrdCleanerStore($database, $this->createStub(RrdCheckAccess::class), $this->createStub(AuditTrail::class), $this->createStub(LegacyConfiguration::class));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The RRD Cleaner tables returned an unexpected row.');
        $store->findUnused([1]);
    }

    private function store(string $osFamily = 'Linux'): DbalRrdCleanerStore
    {
        $this->installLegacy('rrd_cleaner_store', []);
        $access = $this->createMock(RrdCheckAccess::class);
        $access->method('assertCurrent')->willReturnCallback(function (int $actorId): void {
            self::assertSame(42, $actorId);
            self::assertTrue($this->connection()->isTransactionActive(), 'the realm is rechecked inside the write');
        });
        $audit = $this->createMock(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            if ($this->auditFails) {
                throw new \RuntimeException('audit table full');
            }
            $this->events[] = $event;
        });
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);

        return new DbalRrdCleanerStore($this->connection(), $access, $audit, $configuration, $osFamily);
    }

    private function connection(): Connection
    {
        if ($this->connection === null) {
            preg_match('/host=([^;]+)/', $this->installationDsn(), $host);
            preg_match('/port=(\d+)/', $this->installationDsn(), $port);
            $this->connection = DriverManager::getConnection([
                'driver' => 'pdo_mysql',
                'host' => $host[1] ?? '127.0.0.1',
                'port' => (int) ($port[1] ?? 3306),
                'dbname' => $this->schema,
                'user' => getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root',
                'password' => getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
            ]);
        }

        return $this->connection;
    }

    private function scanRow(string $name, int $inCacti): int
    {
        $this->connection()->executeStatement('INSERT INTO data_source_purge_temp (name, size, last_mod, in_cacti) VALUES (?, 1, NOW(), ?)', [$name, $inCacti]);

        return (int) $this->connection()->lastInsertId();
    }

    /** @return list<list<string>> name and in_cacti, or name and action, in name order */
    private function rows(string $table): array
    {
        $column = $table === 'data_source_purge_temp' ? 'in_cacti' : 'action';

        return array_map(static fn(array $row): array => array_map('strval', $row), $this->connection()->fetchAllNumeric('SELECT name, ' . $column . ' FROM ' . $table . ' ORDER BY name'));
    }

    /** @return list<array{?int, string, string, string}> */
    private function audited(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->actorId, $event->action, $event->decision, $event->outcome], $this->events);
    }
}
