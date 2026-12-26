<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Tests\Fixtures\InstallerReadFailureStream;
use Kadupul\Platform\Domain\Installer\MigrationStatus;
use Kadupul\Platform\Infrastructure\Legacy\InstallerAutomationRepair;
use Kadupul\Platform\Infrastructure\Legacy\InstallerCollectorConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallerCollectorSynchronization;
use Kadupul\Platform\Infrastructure\Legacy\InstallerColorImport;
use Kadupul\Platform\Infrastructure\Legacy\InstallerConfigurationWriter;
use Kadupul\Platform\Infrastructure\Legacy\InstallerDatabaseDiagnostics;
use Kadupul\Platform\Infrastructure\Legacy\InstallerDefaultSettings;
use Kadupul\Platform\Infrastructure\Legacy\InstallerLogger;
use Kadupul\Platform\Infrastructure\Legacy\InstallerMigrationDatabase;
use Kadupul\Platform\Infrastructure\Legacy\InstallerMigrationProgress;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise extracted rules through their actual native boundary and task-owned resources. */
require_once __DIR__ . '/InstallerSupportServicesFixture.php';

pest()->extend(InstallerSupportServicesFixture::class);

/** Stored empty rows, zero values, nested defaults and pre-upgrade LDAP policy retain their identities. */
test('default priming preserves stored values and only marks confirmed completion', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $stored = ['kept' => '0', 'empty' => '', 'ldap_encryption' => '1'];
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql, array $parameters): mixed => $stored[$parameters[0]] ?? false;
        self::$handlers['db_fetch_cell'] = static fn(): string => '0';
        self::$handlers['db_execute_prepared'] = static function (string $sql, array $parameters) use (&$stored): bool {
            $stored[$parameters[0]] ??= $parameters[1];
            return true;
        };
        $GLOBALS['settings'] = ['ignored' => null, 'main' => [
            'kept' => ['default' => 'replacement'], 'empty' => ['default' => 'replacement'],
            'fresh' => ['default' => 'new'], 'ldap_tls_certificate' => ['default' => 2],
            'nested' => ['items' => ['nested_value' => ['default' => 0], 'ignored' => [], 2 => 'malformed']],
            'ignored' => 'invalid',
        ]];
        \prime_default_settings();
        expect($stored)->toBe(['kept' => '0', 'empty' => '', 'ldap_encryption' => '1', 'fresh' => 'new', 'ldap_tls_certificate' => 0, 'nested_value' => 0]);
        expect($_SESSION['settings_primed'])->toBeTrue();
        $count = count(self::$calls);
        \prime_default_settings();
        expect(self::$calls)->toHaveCount($count);
        $defaults = new InstallerDefaultSettings($this->native);
        expect($defaults->ldapDefault(2, 'new_install'))->toBe(2);
        expect($defaults->ldapDefault(2, ''))->toBe(2);
        self::$handlers['db_fetch_cell_prepared'] = static fn(): string => '0';
        expect($defaults->ldapDefault(2, '1.2.30'))->toBe(2);
        self::$handlers['db_fetch_cell'] = static fn(): string => '1';
        expect($defaults->ldapDefault(2, '1.2.30'))->toBe(0);
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        self::$handlers['db_fetch_cell_prepared'] = static fn(): bool => false;
        unset($_SESSION['settings_primed']);
        try {
            \prime_default_settings();
            $this->fail('Failed priming marked complete.');
        } catch (\RuntimeException) {
            $this->assertArrayNotHasKey('settings_primed', $_SESSION);
        }
    });
});

/** The writer uses the explicitly selected local PDO and leaves other settings intact. */
test('configuration writer uses exact local connection and reports failure', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $database = new \PDO('sqlite::memory:');
        $database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $database->exec("INSERT INTO settings VALUES ('retained', 'unchanged')");
        self::$handlers['db_execute_prepared'] = function (string $sql, array $parameters, bool $log, object $connection) use ($database): bool {
            expect($connection)->toBe($database);
            expect($log)->toBeFalse();
            return $connection->prepare($sql)->execute($parameters);
        };
        $writer = new InstallerConfigurationWriter($this->native);
        $writer->write('path_cactilog', '/wrong.txt', $this->directory, $database);
        $writer->write('path_stderrlog', '/accepted.log', $this->directory, $database);
        expect($database->query("SELECT value FROM settings WHERE name='retained'")->fetchColumn())->toBe('unchanged');
        expect($database->query("SELECT value FROM settings WHERE name='path_cactilog'")->fetchColumn())->toBe($this->directory . '/log/cacti.log');
        expect($database->query("SELECT value FROM settings WHERE name='path_stderrlog'")->fetchColumn())->toBe('/accepted.log');
        $writer->write('another', 'value', $this->directory, null);
        expect(self::$calls[array_key_last(self::$calls)][0])->toBe('set_config_option');
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        try {
            $writer->write('another', 'value', $this->directory, $database);
            $this->fail('Write failure ignored.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('could not be stored');
        }
        $this->expectException(\InvalidArgumentException::class);
        $writer->write('path_cactilog', [], $this->directory, null);
    });
});

/** Numeric string verbosity and force-echo remain independent from file logging. */
test('logger preserves levels formatting and checked file outcomes', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $logger = new InstallerLogger($this->native, new MockClock('2026-11-01 12:34:56 UTC'));
        foreach ([1 => 'always', 2 => 'general', 3 => 'info', 4 => 'notice', 5 => 'debug'] as $level => $name) {
            expect(InstallerLogger::label((string) $level))->toBe($name);
            expect(InstallerLogger::normalize((string) $level))->toBe((string) $level);
        }
        expect(InstallerLogger::label(2.5))->toBe('Unknown (2.5)');
        expect(InstallerLogger::normalize(null))->toBe(1);
        expect(InstallerLogger::normalize('invalid', 3))->toBe(3);
        ob_start();
        expect(InstallerLogger::normalize(-1))->toBe(1);
        expect(InstallerLogger::normalize(8))->toBe(5);
        expect(ob_get_clean())->toContain('Level too low');
        self::$installerOptions = ['log_install' => '5'];
        $logger->write('schema', 'first', FILE_APPEND, 3, false, false, $this->directory);
        expect(file_get_contents($this->directory . '/log/install-schema.log'))->toBe('[2026-11-01 12:34:56] [ info    ] first' . PHP_EOL);
        $logger->write('', 'second', FILE_APPEND, 3, false, false, $this->directory);
        $this->assertFileExists($this->directory . '/log/install-general.log');
        $logger->write('schema', 'replaced', 0, 3, false, false, $this->directory);
        $this->assertStringNotContainsString('first', file_get_contents($this->directory . '/log/install-schema.log'));
        self::$installerOptions = ['log_install' => '1'];
        ob_start();
        $logger->write('disabled', 'forced', FILE_APPEND, 5, true, true, $this->directory);
        expect(ob_get_clean())->toContain('forced');
        $this->assertFileDoesNotExist($this->directory . '/log/install-disabled.log');
        $logger->record(5, 'native-hook', '', true, $this->directory);
        expect(self::$calls[array_key_last(self::$calls)][0])->toBe('set_config_option');
        self::$installerOptions = ['log_install' => '5'];
        try {
            $logger->write('../outside', 'denied', FILE_APPEND, 1, false, false, $this->directory);
            $this->fail('Invalid section accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertFileDoesNotExist($this->directory . '/outside.log');
        }
        try {
            $logger->write('missing', 'failed', FILE_APPEND, 1, false, false, $this->directory . '/absent');
            $this->fail('Failed log write ignored.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('could not be written');
        }
        $this->expectException(\InvalidArgumentException::class);
        InstallerLogger::normalize('bad', []);
    });
});

/** Migration status values and zero/skip/error distinctions match shipped native constants. */
test('migration database retains driver statuses and read signatures', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        expect(array_map(static fn(MigrationStatus $s): int => $s->value, MigrationStatus::cases()))->toBe([DB_STATUS_ERROR, DB_STATUS_WARNING, DB_STATUS_RESTART, DB_STATUS_SUCCESS, DB_STATUS_SKIPPED]);
        $db = new InstallerMigrationDatabase($this->native);
        expect($this->quiet(fn() => $db->execute('SELECT ?', [0])))->toBe(3);
        expect($db->execute('SELECT 1', [], false))->toBe(3);
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        expect($this->quiet(fn() => $db->execute('SELECT 1')))->toBe(0);
        self::$handlers['db_execute_prepared'] = static fn(): bool => true;
        foreach (['db_fetch_cell_prepared', 'db_fetch_row_prepared', 'db_fetch_assoc_prepared'] as $reader) {
            self::$handlers[$reader] = static fn(): string => 'observed';
            $GLOBALS['database_last_error'] = 'stale-failure';
            expect($this->quiet(fn() => $db->fetch($reader, 'SELECT ?', [1])))->toBe(['status' => 3, 'data' => 'observed']);
        }
        self::$handlers['db_error'] = static fn(): string => 'fixture-failed-read';
        expect($this->quiet(fn() => $db->fetch('db_fetch_cell_prepared', 'SELECT 1', [], false))['status'])->toBe(0);
        unset(self::$handlers['db_error']);
        $this->expectException(\InvalidArgumentException::class);
        $db->fetch('arbitrary_function', 'SELECT 1');
    });
});

/** Upgrade helpers preserve skip decisions and stop after refused index removal. */
test('migration schema operations keep all native outcomes', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $db = new InstallerMigrationDatabase($this->native);
        expect($this->quiet(fn() => $db->addKey('host', 'KEY', 'idx', ['id'])))->toBe(4);
        self::$handlers['db_index_matches'] = static fn(): int => 1;
        expect($this->quiet(fn() => $db->addKey('host', 'KEY', 'PRIMARY', 'id', 'BTREE')))->toBe(3);
        self::$handlers['db_index_exists'] = static fn(): bool => true;
        expect($this->quiet(fn() => $db->addKey('host', 'UNIQUE KEY', 'idx', ['id'])))->toBe(3);
        expect($this->quiet(fn() => $db->dropKey('host', 'KEY', 'PRIMARY')))->toBe(3);
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        expect($this->quiet(fn() => $db->addKey('host', 'KEY', 'idx', ['id'])))->toBe(0);
        expect($this->quiet(fn() => $db->dropTable('host')))->toBe(0);
        self::$handlers['db_execute_prepared'] = static fn(): bool => true;
        expect($this->quiet(fn() => $db->dropTable('host')))->toBe(3);
        self::$handlers['db_table_exists'] = static fn(string $table): bool => $table !== 'destination';
        expect($this->quiet(fn() => $db->renameTable('host', 'destination')))->toBe(3);
        expect($this->quiet(fn() => $db->renameTable('host', 'existing')))->toBe(4);
        expect($this->quiet(fn() => $db->dropColumn('host', 'field')))->toBe(3);
        self::$handlers['db_remove_column'] = static fn(): bool => false;
        expect($this->quiet(fn() => $db->dropColumn('host', 'field')))->toBe(0);
        self::$handlers['db_column_exists'] = static fn(): bool => false;
        expect($this->quiet(fn() => $db->dropColumn('host', 'field')))->toBe(4);
        expect($db->addColumn('host', ['name' => 'field'])['status'])->toBe(3);
        self::$handlers['db_add_column'] = static fn(): bool => false;
        expect($db->addColumn('host', ['name' => 'field'])['status'])->toBe(0);
        self::$handlers['db_column_exists'] = static fn(): bool => true;
        expect($db->addColumn('host', ['name' => 'field'])['status'])->toBe(3);
        expect($db->addColumn('host', ['name' => 'field'], false)['status'])->toBe(4);
        self::$handlers['db_table_exists'] = static fn(): bool => false;
        $missing = $db->addColumn('host', ['name' => 'field']);
        expect($missing['status'])->toBe(1);
        expect($missing['warning'])->toContain('missing');
        expect($this->quiet(fn() => \db_install_add_column('host', ['name' => 'field'])))->toBe(1);
        expect($GLOBALS['database_last_error'])->toContain('missing');
        expect($this->quiet(fn() => $db->dropTable('absent')))->toBe(4);
    });
});

/** A failed lookup or destination write must not delete the old setting. */
test('setting rename keeps failed operations retryable', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $db = new InstallerMigrationDatabase($this->native);
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql): string => str_contains($sql, 'COUNT') ? '0' : 'old-value';
        $this->quiet(fn() => $db->swapSetting('old', 'new'));
        expect(array_values(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'))[0][1][1])->toBe(['new', 'old']);
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql): string => str_contains($sql, 'COUNT') ? '1' : 'old-value';
        $this->quiet(fn() => $db->swapSetting('old', 'new'));
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        try {
            $this->quiet(fn() => $db->swapSetting('old', 'new'));
            $this->fail('Failed write accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('replacement failed');
        }
        self::$handlers['db_error'] = static fn(): bool => true;
        try {
            $this->quiet(fn() => $db->swapSetting('old', 'new'));
            $this->fail('Failed first read accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('lookup failed');
        }
        $reads = 0;
        self::$handlers['db_error'] = static function () use (&$reads): bool {
            return ++$reads > 1;
        };
        try {
            $this->quiet(fn() => $db->swapSetting('old', 'new'));
            $this->fail('Failed second read accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('lookup failed');
        }
    });
});

/** Progress keeps status/SQL structure while withholding bound values and checking cache writes. */
test('migration progress retains version cache without bound values', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $progress = new InstallerMigrationProgress($this->native);
        $cache = [];
        $this->quiet(function () use ($progress, &$cache) {
            return $progress->record(3, 'UPDATE settings SET value = ?', ['private-fixture-canary'], '1.3.0', false, $cache);
        });
        expect($cache['1.3.0'][0]['sql'])->toBe('UPDATE settings SET value = ?');
        $this->assertStringNotContainsString('private-fixture-canary', json_encode($cache));
        $file = tempnam($this->directory, 'cache-');
        $cache['file'] = $file;
        $this->quiet(function () use ($progress, &$cache) {
            return $progress->record(0, 'SELECT ?, ?', [0], '1.3.0', 'failed', $cache);
        });
        expect(file_get_contents($file))->toContain('2 parameters expected, 1 provided');
        foreach ([4, 1, 99] as $status) {
            $this->quiet(function () use ($progress, &$cache, $status) {
                return $progress->record($status, 'SELECT 1', null, '1.3.0', false, $cache);
            });
        }
        $bad = ['1.3.0' => 'not-a-list'];
        try {
            $this->quiet(function () use ($progress, &$bad) {
                return $progress->record(3, 'SELECT 1', null, '1.3.0', false, $bad);
            });
            $this->fail('Malformed cache accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('Invalid');
        }
        $bad = ['file' => $this->directory . '/missing'];
        try {
            $this->quiet(function () use ($progress, &$bad) {
                return $progress->record(3, 'SELECT 1', null, '1.3.0', false, $bad);
            });
            $this->fail('Missing cache accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('unavailable');
        }
        $bad = ['file' => __FILE__];
        try {
            $this->quiet(function () use ($progress, &$bad) {
                return $progress->record(3, 'SELECT 1', null, '1.3.0', false, $bad);
            });
            $this->fail('Foreign cache destination accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('destination');
        }
        $this->expectException(\RuntimeException::class);
        $this->quiet(function () use ($progress, &$cache) {
            return $progress->record(3, 'SELECT 1', null, 'file', false, $cache);
        });
    });
});

/** Probe outcomes include failed create/drop and always close a successfully opened connection. */
test('database diagnostics preserve boolean string protocol', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $diagnostics = new InstallerDatabaseDiagnostics($this->native);
        expect($diagnostics->connection([]))->toBe('{"status":"false"}');
        $connection = new \stdClass();
        self::$handlers['db_connect_real'] = static fn(): object => $connection;
        expect($diagnostics->connection(['fixture-host']))->toBe('{"status":"true"}');
        expect(self::$calls[array_key_last(self::$calls)])->toBe(['db_close', [$connection]]);
        expect($diagnostics->temporaryTable())->toBeTrue();
        self::$handlers['db_execute'] = static fn(): bool => false;
        expect($diagnostics->temporaryTable())->toBeFalse();
        $calls = 0;
        self::$handlers['db_execute'] = static function () use (&$calls): bool {
            return ++$calls === 1;
        };
        expect($diagnostics->temporaryTable())->toBeFalse();
    });
});

/** Release CSV values remain bound data, including quotes, and failures do not become success. */
test('color import uses bound values and distinguishes missing or malformed catalogs', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $import = new InstallerColorImport($this->directory, $this->native);
        expect($import->import())->toBeFalse();
        mkdir($this->directory . '/install', 0700);
        $file = $this->directory . '/install/colors.csv';
        file_put_contents($file, "1,ABCDEF,Owner's color\n2,012345,Other\n");
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql, array $args): mixed => $args[0] === 'ABCDEF' ? 'ABCDEF' : false;
        expect($import->import())->toBeTrue();
        $writes = array_values(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'));
        expect($writes[0][1][1])->toBe(["Owner's color", 'ABCDEF']);
        $this->assertStringNotContainsString("Owner's", $writes[0][1][0]);
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        try {
            $import->import();
            $this->fail('Color write failure ignored.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('stored');
        }
        self::$handlers['db_error'] = static fn(): bool => true;
        try {
            $import->import();
            $this->fail('Color read failure ignored.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('lookup failed');
        }
        unset(self::$handlers['db_error']);
        file_put_contents($file, 'invalid');
        $this->expectException(\RuntimeException::class);
        $import->import();
    });
});

/** Replication results preserve skipped, stale, failed and confirmed collectors independently. */
test('collector synchronization preserves partial outcomes', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        self::$installerOptions['poller_interval'] = '60';
        $sync = new InstallerCollectorSynchronization($this->native);
        expect($sync->run())->toBe(['success' => [], 'failed' => [], 'skipped' => [], 'timeout' => [], 'total' => 0]);
        self::$handlers['db_fetch_assoc'] = static fn(): array => [
            ['id' => '2', 'status' => '0', 'gap' => '1'], ['id' => '3', 'status' => '2', 'gap' => '121'],
            ['id' => '4', 'status' => '2', 'gap' => '2'], ['id' => '5', 'status' => '2', 'gap' => '2'],
        ];
        self::$handlers['replicate_out'] = static fn(string $id): bool => $id === '4';
        expect($sync->run())->toBe(['success' => ['4'], 'failed' => ['5'], 'skipped' => ['2'], 'timeout' => ['3'], 'total' => 4]);
        foreach ([false, [null], [['id' => '2', 'status' => 'bad', 'gap' => '1']]] as $bad) {
            self::$handlers['db_fetch_assoc'] = static fn(): mixed => $bad;
            try {
                $sync->run();
                $this->fail('Malformed collector read accepted.');
            } catch (\RuntimeException $error) {
                expect(strtolower($error->getMessage()))->toContain('collector');
            }
        }
        self::$installerOptions['poller_interval'] = 'invalid';
        $this->expectException(\RuntimeException::class);
        $sync->run();
    });
});

/** A never-run collector's zero timestamp produces SQL NULL, not a numeric age. */
test('collector synchronization accepts unknown age without replication', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        self::$installerOptions['poller_interval'] = '60';
        self::$handlers['db_fetch_assoc'] = static fn(): array => [
            ['id' => '2', 'status' => '0', 'gap' => null],
            ['id' => '3', 'status' => '3', 'gap' => null],
            ['id' => '4', 'status' => '4', 'gap' => null],
            ['id' => '5', 'status' => '5', 'gap' => null],
            ['id' => '6', 'status' => '6', 'gap' => null],
            ['id' => '7', 'status' => '2', 'gap' => null],
        ];
        expect((new InstallerCollectorSynchronization($this->native))->run())->toBe([
            'success' => [], 'failed' => [], 'skipped' => ['2', '3', '4', '5', '6'],
            'timeout' => ['7'], 'total' => 6,
        ]);
        expect(array_values(array_filter(self::$calls, static fn(array $call): bool => in_array($call[0], ['replicate_out', 'db_execute_prepared'], true))))->toBe([]);
    });
});

/** Only named release-owned automation rules are repaired; user changes are preserved. */
test('automation repair keeps release hashes and skips user renamed rules', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $repair = new InstallerAutomationRepair($this->native);
        $repair->repair();
        expect(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'))->toHaveCount(0);
        self::$handlers['db_fetch_row_prepared'] = static fn(string $sql, array $args): array => $args[0] === 1 ? ['id' => 1] : [];
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql): string => str_contains($sql, 'snmp_query_graph') ? '18' : '8';
        $repair->repair();
        $writes = array_values(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'));
        expect($writes)->toHaveCount(1);
        expect($writes[0][1][1])->toBe(['8', '18', 1]);
        self::$calls = [];
        self::$handlers['db_fetch_row_prepared'] = static fn(string $sql, array $args): array => ['id' => $args[0]];
        self::$handlers['db_fetch_cell_prepared'] = static fn(string $sql, array $args): int|false => in_array($args[0], ['9343eab1f4d88b0e61ffc9d020f35414', '46c4ee688932cf6370459527eceb8ef3'], true) ? 8 : false;
        $repair->repair();
        $writes = array_values(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'));
        expect($writes)->toHaveCount(1);
        expect($writes[0][1][1])->toBe([8, 8, 3]);
    });
});

/** Remote registration selects its explicit connection and preserves adjacent configuration text. */
test('collector configuration uses remote session and atomic literal assignment', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        mkdir($this->directory . '/include', 0700);
        $file = $this->directory . '/include/config.php';
        $source = '<?php // $poller_id in a comment' . "\n" . '$poller_id = 1;' . "\n" . '$retained = "literal $poller_id";' . "\n";
        file_put_contents($file, $source);
        chmod($file, 0600);
        $connection = new \stdClass();
        self::$handlers['db_connect_real'] = static fn(): object => $connection;
        self::$handlers['db_fetch_cell_prepared'] = function (string $sql, array $args, string $column, bool $log, object $db) use ($connection): string {
            expect($column)->toBe('');
            expect($db)->toBe($connection);
            return '7';
        };
        $configuration = new InstallerCollectorConfiguration($this->directory, $this->native);
        expect($configuration->update(['remote-arguments'], []))->toBe('');
        expect(file_get_contents($file))->toBe(str_replace('$poller_id = 1;', '$poller_id = 7;', $source));
        expect(fileperms($file) & 0777)->toBe(0600);
        expect(self::$calls[array_key_last(self::$calls)])->toBe(['db_close', [$connection]]);
        $fallback = new InstallerCollectorConfiguration($this->directory, new NativeInstallerFunctions(static fn(): bool => false));
        expect($fallback->update([], []))->toBe('');
        file_put_contents($file, '<?php $poller_id = 1; $poller_id; // retained read');
        expect($configuration->update([], []))->toBe('');
        expect(file_get_contents($file))->toBe('<?php $poller_id = 7; $poller_id; // retained read');
        self::$handlers['db_fetch_cell_prepared'] = static fn(): bool => false;
        self::$handlers['sql_save'] = static fn(): int => 9;
        expect($configuration->update([], ['dbdefault' => 'local']))->toBe('');
        self::$handlers['sql_save'] = static fn(): int => 0;
        expect($configuration->update([], []))->toContain('poller id');
        self::$handlers['db_error'] = static fn(): string => 'failed';
        expect($configuration->update([], []))->toContain('poller id');
        unset(self::$handlers['db_error']);
        self::$handlers['db_connect_real'] = static fn(): bool => false;
        expect($configuration->update([], []))->toBe('Failed to connect database');
        self::$handlers['db_connect_real'] = static fn(): object => $connection;
        self::$handlers['db_fetch_cell_prepared'] = static fn(): string => '7';
        foreach (['<?php $other = 1;', '<?php $poller_id=1; $poller_id=2;', '<?php invalid syntax'] as $malformed) {
            file_put_contents($file, $malformed);
            expect($configuration->update([], []))->toBe('Failed to update configuration file');
            expect(file_get_contents($file))->toBe($malformed);
        }
        file_put_contents($file, '');
        expect($configuration->update([], []))->toBe('Failed to read configuration file');
        unlink($file);
        expect($configuration->update([], []))->toBe('Configuration file is not writable');
    });
});

/** An unconfirmed database acknowledgement is a failed synchronization outcome after remote publication. */
test('replication acknowledgement failure does not publish overall success', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        self::$installerOptions['poller_interval'] = '60';
        self::$handlers['db_fetch_assoc'] = static fn(): array => [['id' => '4', 'status' => '2', 'gap' => '1']];
        self::$handlers['replicate_out'] = static fn(): bool => true;
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        $result = (new InstallerCollectorSynchronization($this->native))->run();
        expect($result['success'])->toBe([]);
        expect($result['failed'])->toBe(['4']);
    });
});

/** Automation failures stop before publishing broken template references or a successful result. */
test('automation failures never become a confirmed repair', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $repair = new InstallerAutomationRepair($this->native);
        self::$handlers['db_error'] = static fn(): string => 'failed';
        try {
            $repair->repair();
            $this->fail('Failed rule lookup accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('lookup failed');
        }
        unset(self::$handlers['db_error']);
        self::$handlers['db_fetch_row_prepared'] = static fn(): array => ['id' => 1];
        self::$handlers['db_fetch_cell_prepared'] = static function (): bool {
            $GLOBALS['database_last_error'] = 'failed';
            return false;
        };
        try {
            $repair->repair();
            $this->fail('Failed template lookup accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('references');
        }
        $GLOBALS['database_last_error'] = false;
        $reads = 0;
        self::$handlers['db_fetch_cell_prepared'] = static function () use (&$reads): int {
            if (++$reads === 2) {
                $GLOBALS['database_last_error'] = 'failed';
            }
            return 8;
        };
        try {
            $repair->repair();
            $this->fail('Failed graph-template lookup accepted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('references');
        }
        expect($reads)->toBe(2);
        expect(array_filter(self::$calls, static fn(array $call): bool => $call[0] === 'db_execute_prepared'))->toHaveCount(0);
        $GLOBALS['database_last_error'] = false;
        self::$handlers['db_fetch_cell_prepared'] = static fn(): int => 8;
        self::$handlers['db_execute_prepared'] = static fn(): bool => false;
        $this->expectException(\RuntimeException::class);
        $repair->repair();
    });
});

/** Configuration write and verification failures retain explicit failure outcomes and close the remote session. */
test('collector configuration failure stages retain the original file', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        mkdir($this->directory . '/include', 0700);
        $file = $this->directory . '/include/config.php';
        $source = '<?php $poller_id = (int) (1);';
        file_put_contents($file, $source);
        $connection = new \stdClass();
        self::$handlers['db_connect_real'] = static fn(): object => $connection;
        self::$handlers['db_fetch_cell_prepared'] = static fn(): int => 7;
        $files = $this->createMock(Filesystem::class);
        $files->method('dumpFile')->willThrowException(new \Symfony\Component\Filesystem\Exception\IOException('fixture replacement refused'));
        $configuration = new InstallerCollectorConfiguration($this->directory, $this->native, $files);
        expect($configuration->update([], []))->toBe('Failed to update configuration file');
        expect(file_get_contents($file))->toBe($source);
        $files = $this->createMock(Filesystem::class);
        $configuration = new InstallerCollectorConfiguration($this->directory, $this->native, $files);
        expect($configuration->update([], []))->toBe('Failed to confirm configuration file');
        self::$handlers['db_fetch_cell_prepared'] = static function () use ($file): int {
            file_put_contents($file, '<?php $poller_id = 2; // changed');
            return 7;
        };
        expect($configuration->update([], []))->toBe('Configuration file changed during installation');
        expect(file_get_contents($file))->toBe('<?php $poller_id = 2; // changed');
        self::$handlers['db_fetch_cell_prepared'] = static fn(): int => 7;
        file_put_contents($file, '<?php function local_only() { $poller_id = 3; }');
        expect($configuration->update([], []))->toBe('Failed to update configuration file');
        expect(self::$calls[array_key_last(self::$calls)])->toBe(['db_close', [$connection]]);
    });
});

/** Real filesystem permission refusal must remain an error for log and migration-cache appends. */
test('append permission failures never become successful diagnostics', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $path = $this->directory . '/log/install-refused.log';
        $cachePath = $this->directory . '/migration-cache';
        file_put_contents($path, 'original');
        file_put_contents($cachePath, 'original');
        chmod($this->directory, 0755);
        chmod($this->directory . '/log', 0755);
        chmod($path, 0400);
        chmod($cachePath, 0400);
        self::$installerOptions['log_install'] = '5';
        $identity = posix_geteuid();
        if ($identity === 0) {
            expect(posix_seteuid(65534))->toBeTrue();
        }
        try {
            try {
                (new InstallerLogger($this->native))->write('refused', 'failed', FILE_APPEND, 1, false, false, $this->directory);
                $this->fail('Log append refusal ignored.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('could not be written');
            }
            self::$installerOptions['log_install'] = '1';
            $cache = ['file' => $cachePath];
            try {
                $this->quiet(function () use (&$cache): void {
                    (new InstallerMigrationProgress($this->native))->record(0, 'SELECT 1', null, '1.3.0', false, $cache);
                });
                $this->fail('Cache append refusal ignored.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('could not be written');
            }
        } finally {
            if ($identity === 0) {
                expect(posix_seteuid(0))->toBeTrue();
            }
            chmod($this->directory, 0700);
            chmod($this->directory . '/log', 0700);
        }
        expect(file_get_contents($path))->toBe('original');
        expect(file_get_contents($cachePath))->toBe('original');
    });
});

/** PHP stream errors must not turn an unread or prematurely stopped CSV into an empty successful import. */
test('color import rejects open and late read failures', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        stream_wrapper_register('installerfail', InstallerReadFailureStream::class);
        try {
            foreach ([false, true] as $open) {
                InstallerReadFailureStream::$open = $open;
                clearstatcache();
                try {
                    (new InstallerColorImport('installerfail://release', $this->native))->import();
                    $this->fail('Failed CSV read accepted.');
                } catch (\RuntimeException $error) {
                    expect($error->getMessage())->toContain($open ? 'completely read' : 'could not be read');
                }
            }
        } finally {
            stream_wrapper_unregister('installerfail');
        }
    });
});

/** The native backend selects the injected providers instead of falling back to procedural catalog calls. */
test('native backend uses the injected catalog services', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $root = dirname(__DIR__, 2);
        self::$handlers['get_cacti_base_tables'] = static fn(): array => [];
        $backend = new \Kadupul\Platform\Infrastructure\Legacy\NativeInstallerBackend(
            $root,
            $this->createMock(\Kadupul\IdentityAccess\Contract\ConsoleOperator::class),
            $this->native,
            templateCatalog: new \Kadupul\Platform\Infrastructure\Legacy\InstallerTemplateCatalog($root),
            tableCatalog: new \Kadupul\Platform\Infrastructure\Legacy\InstallerTableCatalog($this->native),
        );
        $reader = new \ReflectionMethod($backend, 'nativeList');
        expect($reader->invoke($backend, 'install_setup_get_templates'))->toHaveCount(30);
        expect($reader->invoke($backend, 'install_setup_get_tables'))->toBe([]);
        expect(array_filter(self::$calls, static fn(array $call): bool => in_array($call[0], ['install_setup_get_templates', 'install_setup_get_tables'], true)))->toBe([]);
    });
});
