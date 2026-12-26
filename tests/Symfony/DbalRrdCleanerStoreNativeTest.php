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
abstract class DbalRrdCleanerStoreNativeFixture extends TestCase
{
    use NativeLegacyInstallation;

    protected ?Connection $connection = null;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected bool $auditFails = false;

    protected function tearDown(): void
    {
        $this->connection?->close();
        $this->uninstallLegacy();
    }

    protected function store(string $osFamily = 'Linux'): DbalRrdCleanerStore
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

    protected function connection(): Connection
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

    protected function scanRow(string $name, int $inCacti): int
    {
        $this->connection()->executeStatement('INSERT INTO data_source_purge_temp (name, size, last_mod, in_cacti) VALUES (?, 1, NOW(), ?)', [$name, $inCacti]);

        return (int) $this->connection()->lastInsertId();
    }

    /** @return list<list<string>> name and in_cacti, or name and action, in name order */
    protected function rows(string $table): array
    {
        $column = $table === 'data_source_purge_temp' ? 'in_cacti' : 'action';

        return array_map(static fn(array $row): array => array_map('strval', $row), $this->connection()->fetchAllNumeric('SELECT name, ' . $column . ' FROM ' . $table . ' ORDER BY name'));
    }

    /** @return list<array{?int, string, string, string}> */
    protected function audited(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->actorId, $event->action, $event->decision, $event->outcome], $this->events);
    }
}

pest()->extend(DbalRrdCleanerStoreNativeFixture::class);

test('empty and oversized selections write nothing', function (): void {
    $store = $this->store();
    $this->scanRow('a.rrd', 0);

    expect($store->findUnused([]))->toBe([]);
    foreach ([[], range(1, RrdCleanerStore::MAX_SELECTION + 1)] as $ids) {
        try {
            $store->queue(42, RrdCleanupAction::Delete, $ids);
            self::fail('An invalid selection was queued.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe('Invalid RRD Cleaner selection.');
        }
    }
    expect($this->rows('data_source_purge_temp'))->toBe([['a.rrd', '0']]);
    expect($this->rows('data_source_purge_action'))->toBe([]);
    expect($this->events)->toBe([], 'nothing was attempted, so nothing was audited');
});

test('a selection no longer unused queues nothing', function (): void {
    $store = $this->store();
    $used = $this->scanRow('used.rrd', 1);

    // The file became used after the list was shown; an ID that is gone is ignored too.
    expect($store->queue(42, RrdCleanupAction::Archive, [$used, $used + 100]))->toBe(0);
    expect($this->rows('data_source_purge_temp'))->toBe([['used.rrd', '1']]);
    expect($this->rows('data_source_purge_action'))->toBe([]);
    expect($this->audited())->toBe([[42, 'platform.rrdcleaner.archive', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]]);
});

test('a rescan records full batches and empties the queue', function (): void {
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
    expect($store->replaceScan(42, $files))->toBe(400);

    expect((int) $this->connection()->fetchOne('SELECT COUNT(*) FROM data_source_purge_temp WHERE in_cacti = 0'))->toBe(400);
    expect(array_values(array_map('strval', (array) $this->connection()->fetchNumeric("SELECT local_data_id, in_cacti FROM data_source_purge_temp WHERE name = 'used.rrd'"))))->toBe(['5', '1']);
    expect(array_values(array_map('strval', (array) $this->connection()->fetchNumeric("SELECT size, UNIX_TIMESTAMP(last_mod) FROM data_source_purge_temp WHERE name = 'host/399.rrd'"))))->toBe(['399', '1700000399']);
    expect($this->connection()->fetchOne("SELECT 1 FROM data_source_purge_temp WHERE name = 'stale.rrd'"))->toBeFalse();
    expect($this->rows('data_source_purge_action'))->toBe([]);

    // A scan that finds nothing still replaces the list.
    expect($store->replaceScan(42, []))->toBe(0);
    expect($this->rows('data_source_purge_temp'))->toBe([['used.rrd', '1']]);
});

test('windows with local storage queues nothing but still rescans', function (): void {
    $store = $this->store('Windows');
    $unused = $this->scanRow('a.rrd', 0);
    $this->connection()->insert('data_source_purge_action', ['name' => 'queued.rrd', 'local_data_id' => 0, 'action' => RrdCleanupAction::Archive->value]);

    expect($store->cleanupSupported())->toBeFalse();
    foreach ([static fn() => $store->queue(42, RrdCleanupAction::Delete, [$unused]), static fn() => $store->queueAll(42, RrdCleanupAction::Delete)] as $write) {
        try {
            $write();
            self::fail('Cleanup was queued where it cannot run.');
        } catch (RrdCleanupUnsupported $error) {
            expect($error->getMessage())->toBe(RrdCleanupUnsupported::MESSAGE);
        }
    }
    expect($this->rows('data_source_purge_temp'))->toBe([['a.rrd', '0']]);
    expect($this->rows('data_source_purge_action'))->toBe([['queued.rrd', '3']]);

    // The rescan still runs, and keeps the queue only the operator can work through now.
    expect($store->replaceScan(42, [new RrdFileRecord('b.rrd', 1, 1700000000)]))->toBe(1);
    expect($this->rows('data_source_purge_temp'))->toBe([['b.rrd', '0']]);
    expect($this->rows('data_source_purge_action'))->toBe([['queued.rrd', '3']]);
    expect($this->audited())->toBe([
        [42, 'platform.rrdcleaner.delete', AuditEvent::DENIED, AuditEvent::DENIED],
        [42, 'platform.rrdcleaner.delete_all', AuditEvent::DENIED, AuditEvent::DENIED],
        [42, 'platform.rrdcleaner.rescan', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED],
    ]);

    // Proxy storage is the one Windows configuration whose files the poller can clean.
    expect($this->connection()->update('settings', ['value' => '1'], ['name' => 'storage_location']))->toBe(1);
    expect($store->cleanupSupported())->toBeTrue();
});

test('an audit failure cannot change a committed queue', function (): void {
    $store = $this->store();
    $this->scanRow('a.rrd', 0);
    $this->scanRow('used.rrd', 1);
    $this->auditFails = true;

    expect($store->queueAll(42, RrdCleanupAction::Delete))->toBe(1);
    expect($this->rows('data_source_purge_temp'))->toBe([['used.rrd', '1']]);
    expect($this->rows('data_source_purge_action'))->toBe([['a.rrd', '1']]);
});

test('an unexpected row is refused rather than listed as file zero', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('fetchAllAssociative')->willReturn([['id' => null, 'name' => 'a.rrd', 'name_cache' => '', 'local_data_id' => 0,
        'data_template_id' => 0, 'data_template_name' => null, 'last_mod' => '2026-10-07 10:00:00', 'size' => 1]]);
    $store = new DbalRrdCleanerStore($database, $this->createStub(RrdCheckAccess::class), $this->createStub(AuditTrail::class), $this->createStub(LegacyConfiguration::class));

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('The RRD Cleaner tables returned an unexpected row.');
    $store->findUnused([1]);
});
