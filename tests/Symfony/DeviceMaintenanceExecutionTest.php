<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy {
    final class MaintenanceProbeFixture
    {
        public static array $calls = [];
        public static string|false $output = false;
        public static string $address = '10.20.30.40';
    }
    function cacti_http($url, $timeout, array $allowlist, &$status = 0, $connect = ''): string|false
    {
        MaintenanceProbeFixture::$calls[] = [$url, $timeout, $allowlist, $connect];
        return MaintenanceProbeFixture::$output;
    }
    function gethostbyname(string $name): string
    {
        return MaintenanceProbeFixture::$address;
    }
    function get_url_type(): string
    {
        return 'https';
    }
    function read_config_option(string $key): string
    {
        return '15';
    }

    function run_data_query(int $id, int $query): bool
    {
        $_SESSION['debug_log']['data_query'] = ['fixture-secret'];
        if ($query === 4) {
            throw new \RuntimeException('Discovery failed');
        }
        return false;
    }
    function debug_log_return(string $kind): string
    {
        return '<b>Failed</b><br>fixture-secret';
    }
    function push_out_host(int $id): void {}
}

namespace Kadupul\Tests {
    use Kadupul\Inventory\Domain\DeviceMaintenanceRequest;
    use Kadupul\Inventory\Domain\DeviceMaintenanceState;
    use Kadupul\Inventory\Domain\DeviceState;
    use Kadupul\Inventory\Infrastructure\Legacy\DeviceMaintenanceExecutor;
    use PHPUnit\Framework\TestCase;

    abstract class DeviceMaintenanceExecutionFixture extends TestCase
    {
        /** @return iterable<string, array{string, bool}> */
        public static function collectorCaches(): iterable
        {
            yield 'matching rows' => ['public', true];
            yield 'a stale community' => ['private', false];
        }

        /** @return iterable<string, array{bool}> */
        public static function rollbackOutcomes(): iterable
        {
            yield 'rolled back' => [false];
            yield 'rollback failing too' => [true];
        }
    }

    pest()->extend(DeviceMaintenanceExecutionFixture::class);

    dataset('collector caches', DeviceMaintenanceExecutionFixture::collectorCaches(...));

    dataset('rollback outcomes', DeviceMaintenanceExecutionFixture::rollbackOutcomes(...));

    test('remote probe uses hardened allowlisted transport and redacts both hosts', function (): void {
        $primary = new \PDO('sqlite::memory:');
        $primary->exec("CREATE TABLE poller (id INTEGER, hostname TEXT); INSERT INTO poller VALUES (2, 'collector.example.test')");
        $remote = new \PDO('sqlite::memory:');
        $remote->exec("CREATE TABLE host (id INTEGER, poller_id INTEGER, deleted TEXT, snmp_community TEXT, snmp_username TEXT, snmp_password TEXT, snmp_priv_passphrase TEXT); INSERT INTO host VALUES (7,2,'','','','remote-secret','')");
        $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 2, 0), [], [], false);
        \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$calls = [];
        \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$output = json_encode(['diagnostics_sanitized' => true, 'output' => 'primary-secret remote-secret'], JSON_THROW_ON_ERROR);
        $executor = new DeviceMaintenanceExecutor('/kadupul/');
        $result = $executor->execute($primary, $remote, $state, new DeviceMaintenanceRequest('connectivity'), ['snmp_password' => 'primary-secret']);
        expect($result->output)->toBe('[redacted] [redacted]');
        expect(\Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$calls)->toBe([['https://collector.example.test/kadupul/remote_agent.php?action=ping&safe_diagnostics=1&host_id=7', 15, ['collector.example.test'], '10.20.30.40']]);
        foreach (['FATAL: Client authorization failed', '{"output":"unsafe-secret"}', '{"diagnostics_sanitized":false,"output":"unsafe-secret"}'] as $invalid) {
            \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$output = $invalid;
            try {
                $executor->execute($primary, $remote, $state, new DeviceMaintenanceRequest('connectivity'), []);
                self::fail('Untrusted remote response was accepted');
            } catch (\RuntimeException|\JsonException $error) {
                self::assertStringNotContainsString('unsafe-secret', $error->getMessage());
            }
        }
        \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$output = false;
        $this->expectException(\RuntimeException::class);
        $executor->execute($primary, $remote, $state, new DeviceMaintenanceRequest('connectivity'), []);
    });

    test('remote probe refuses a collector that resolves to a reserved address', function (): void {
        $primary = new \PDO('sqlite::memory:');
        $primary->exec("CREATE TABLE poller (id INTEGER, hostname TEXT); INSERT INTO poller VALUES (2, 'collector.example.test')");
        $remote = new \PDO('sqlite::memory:');
        $remote->exec("CREATE TABLE host (id INTEGER, poller_id INTEGER, deleted TEXT, snmp_community TEXT, snmp_username TEXT, snmp_password TEXT, snmp_priv_passphrase TEXT); INSERT INTO host VALUES (7,2,'','','','','')");
        $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 2, 0), [], [], false);
        \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$output = json_encode(['diagnostics_sanitized' => true, 'output' => 'reached'], JSON_THROW_ON_ERROR);
        foreach (['169.254.169.254', '::ffff:169.254.169.254', '0.0.0.0', 'fe80::1'] as $address) {
            \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$calls = [];
            \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$address = $address;
            try {
                (new DeviceMaintenanceExecutor('/kadupul/'))->execute($primary, $remote, $state, new DeviceMaintenanceRequest('connectivity'), []);
                self::fail('A reserved collector address was contacted: ' . $address);
            } catch (\RuntimeException $error) {
                expect(\Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$calls)->toBe([], $address);
            }
        }
        \Kadupul\Inventory\Infrastructure\Legacy\MaintenanceProbeFixture::$address = '10.20.30.40';
    });

    test('all query operations clear secrets on failure', function (): void {
        foreach (['reindex', 'reload-query', 'query-diagnostics'] as $operation) {
            $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0), [4 => 'Query'], [4 => 2], false);
            try {
                (new DeviceMaintenanceExecutor())->execute($this->createMock(\PDO::class), null, $state, new DeviceMaintenanceRequest($operation, $operation === 'reindex' ? 0 : 4), []);
                self::fail('Failure was swallowed');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toBe('Discovery failed');
                self::assertArrayNotHasKey('debug_log', $_SESSION);
            }
        }
    });

    test('failed discovery is not reported as completed and redacts diagnostics', function (): void {
        $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0), [3 => 'Query'], [3 => 2], false);
        $result = (new DeviceMaintenanceExecutor())->execute($this->createMock(\PDO::class), null, $state, new DeviceMaintenanceRequest('query-diagnostics', 3), ['snmp_password' => 'fixture-secret']);
        expect($result->completed)->toBeFalse();
        self::assertArrayNotHasKey('debug_log', $_SESSION);
        expect($result->output)->toBe("Failed\n[redacted]");
    });

    test('a cache refresh is confirmed only when the collector holds the same rows', function (string $remoteCommunity, bool $confirmed): void {
        $databases = [];
        foreach (['public', $remoteCommunity] as $community) {
            $database = new \PDO('sqlite::memory:');
            $columns = 'local_data_id, poller_id, action, hostname, snmp_version, snmp_community, snmp_port, snmp_timeout, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id, rrd_name, host_id INTEGER';
            $database->exec("CREATE TABLE poller_item ($columns)");
            $database->exec("INSERT INTO poller_item VALUES (1,2,0,'router',2,'$community',161,500,NULL,'','','','','','','traffic',7)");
            $databases[] = $database;
        }
        $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 2, 0), [], [], false);
        if (!$confirmed) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Collector polling cache could not be confirmed');
        }
        $result = (new DeviceMaintenanceExecutor())->execute($databases[0], $databases[1], $state, new DeviceMaintenanceRequest('refresh-cache'), []);
        expect($result->message)->toBe('Poller cache refreshed.');
    })->with('collector caches');

    test('refused debug settings report the first failure and store nothing', function (bool $rollbackFails): void {
        // SQLite refuses the row lock, as a server refuses a statement.
        $database = new class ('sqlite::memory:') extends \PDO {
            public bool $rollbackFails = false;

            public function rollBack(): bool
            {
                parent::rollBack();
                if ($this->rollbackFails) {
                    throw new \PDOException('Connection lost during rollback');
                }
                return true;
            }
        };
        $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $database->rollbackFails = $rollbackFails;
        $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0), [], [], false);
        try {
            (new DeviceMaintenanceExecutor())->execute($database, null, $state, new DeviceMaintenanceRequest('enable-debug'), []);
            self::fail('Unconfirmed settings were reported as saved.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Debug settings could not be confirmed');
        }
        expect($database->inTransaction())->toBeFalse();
        expect((int) $database->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe(0);
    })->with('rollback outcomes');
}
