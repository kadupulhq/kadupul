<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Inventory\Infrastructure\Legacy\PollerCacheBufferWrite;
use Kadupul\Inventory\Infrastructure\Legacy\QueuedCollectorPurge;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Legacy/LegacyReferenceWriteTransaction.php';
require_once dirname(__DIR__, 2) . '/src/Platform/Contract/ReferenceWriteTransactionRunner.php';
require_once dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php';
require_once dirname(__DIR__, 2) . '/src/Inventory/Infrastructure/Legacy/ConfirmedRows.php';
require_once dirname(__DIR__, 2) . '/src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php';
require_once dirname(__DIR__, 2) . '/src/Inventory/Infrastructure/Legacy/QueuedCollectorPurge.php';
require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/** Fixed-code business/failure contracts, without devices or interleaved writers. */
abstract class PollerCacheBufferWriteFixture extends TestCase
{
    protected static ?PDO $administrator = null;

    protected static array $schemas = [];

    protected static array $dsns = [];

    protected static string $user;

    protected static string $password;

    protected PDO $primary;

    protected PDO $remote;

    protected string $prefix;

    protected string $suffix;

    protected array $previousGlobals = [];

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            return;
        }
        self::$user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        self::$password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        self::$administrator = new PDO($dsn, self::$user, self::$password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            foreach (['primary', 'remote'] as $role) {
                $schema = 'buffer_guard_' . bin2hex(random_bytes(10));
                self::$administrator->exec('CREATE DATABASE `' . $schema . '`');
                self::$schemas[] = $schema;
                self::$dsns[$role] = preg_replace('/dbname=[^;]+/', 'dbname=' . $schema, $dsn);
            }
        } catch (\Throwable $error) {
            self::tearDownAfterClass();
            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$schemas as $schema) {
            self::$administrator->exec('DROP DATABASE `' . $schema . '`');
        }
        self::$schemas = [];
        self::$dsns = [];
        self::$administrator = null;
    }

    protected function setUp(): void
    {
        foreach (['config', 'database_sessions', 'database_hostname', 'database_port', 'database_default', 'database_total_queries', '_SESSION'] as $name) {
            $this->previousGlobals[$name] = [
                'exists' => array_key_exists($name, $GLOBALS),
                'value' => $GLOBALS[$name] ?? null,
            ];
        }
        if (count(self::$dsns) !== 2) {
            self::markTestSkipped('Owned MySQL/MariaDB schemas required.');
        }
        $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::$dsns as $role => $dsn) {
            $this->$role = new BufferReceiptPdo($dsn, self::$user, self::$password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $database = $this->$role;
            // Legacy install DDL contains historical zero timestamp defaults.
            $database->exec("SET SESSION sql_mode = ''");
            foreach (['host', 'data_local', 'poller_item', 'settings'] as $table) {
                $database->exec('DROP TABLE IF EXISTS `' . $table . '`');
                self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \((.*?)\) ENGINE=.*?;/s', $schema, $match));
                $database->exec($match[0]);
            }
            $database->exec("INSERT INTO host(id,poller_id,hostname) VALUES(7,3,'owned')");
            $database->exec('INSERT INTO data_local(id,host_id) VALUES(11,7),(12,0),(77,0)');
        }
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/utility.php');
        self::assertIsString($source);
        $function = \test_php_function_source($source, 'poller_update_poller_cache_from_buffer');
        $tokens = token_get_all('<?php ' . $function);
        $declarations = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_VARIABLE
                || !in_array($token[1], ['$sql_prefix', '$sql_suffix'], true)
                || isset($declarations[$token[1]])) {
                continue;
            }
            $declaration = '';
            for ($cursor = $index; isset($tokens[$cursor]); $cursor++) {
                $part = $tokens[$cursor];
                $declaration .= is_array($part) ? $part[1] : $part;
                if ($part === ';') {
                    break;
                }
            }
            self::assertStringContainsString('=', $declaration);
            $declarations[$token[1]] = $declaration;
        }
        self::assertCount(2, $declarations);
        // Execute actual unchanged SQL prefix/suffix declarations, not a mirror.
        $sql_prefix = $sql_suffix = '';
        eval(implode("\n", $declarations));
        $this->prefix = $sql_prefix;
        $this->suffix = $sql_suffix;
    }

    protected function tearDown(): void
    {
        foreach ($this->previousGlobals as $name => $previous) {
            if ($previous['exists']) {
                $GLOBALS[$name] = $previous['value'];
            } else {
                unset($GLOBALS[$name]);
            }
        }
        $this->previousGlobals = [];
    }

    protected function tuple(int $id = 11, int $poller = 3, int $host = 7, string $payload = 'plugin ! scalar'): string
    {
        $values = [$id, $poller, $host, 1, 'owned', '', 0, 500, '', '', '', '', '', '', '', 161, 'traffic', '/owned/fixture.rrd', 1, 300, 0, $payload, '', '', 1];
        return '(' . implode(', ', array_map(fn($value): string => is_int($value) ? (string) $value : $this->primary->quote($value), $values)) . ')';
    }

    protected function apply(array $ids = [11], ?array $items = null, int $poller = 3, ?PDO $remote = null, ?PDO $primary = null, ?array &$skipped = null): ?int
    {
        $reported = [];
        $result = (new PollerCacheBufferWrite(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->write(
            $primary ?? $this->primary,
            $ids,
            $items ?? [$this->tuple()],
            $poller,
            $this->prefix,
            $this->suffix,
            fn(): PDO => $remote ?? $this->remote,
            static function (): void {},
            static function (array $missing) use (&$reported): void {
                $reported = $missing;
            }
        );
        if ($skipped !== null) {
            $skipped = $reported;
        }
        return $result;
    }

    protected function seedPollerItem(int $localDataId, int $poller = 3, int $host = 7, string $payload = 'stale'): void
    {
        $tuple = $this->tuple($localDataId, $poller, $host, $payload);
        foreach ([$this->primary, $this->remote] as $database) {
            $database->exec($this->prefix . ' ' . $tuple . $this->suffix);
        }
    }

    protected function rows(PDO $database): array
    {
        return $database->query('SELECT local_data_id,poller_id,host_id,arg1,present FROM poller_item ORDER BY local_data_id,rrd_name')->fetchAll(PDO::FETCH_ASSOC);
    }

    protected function refused(callable $operation): void
    {
        $error = null;
        try {
            $operation();
        } catch (RuntimeException $caught) {
            $error = $caught;
        }
        self::assertInstanceOf(RuntimeException::class, $error);
    }
}

pest()->extend(PollerCacheBufferWriteFixture::class);

test('healthy current owner preserves payload and defaults', function (): void {
    self::assertIsInt($this->apply());
    expect($this->rows($this->remote))->toBe($this->rows($this->primary));
    expect($this->rows($this->primary)[0]['arg1'])->toBe('plugin ! scalar');
    expect((int) $this->rows($this->primary)[0]['present'])->toBe(1);
    expect($this->primary->inTransaction())->toBeFalse();
    expect($this->remote->inTransaction())->toBeFalse();
});

test('actual query output type selection and malformed commit cleanup', function (): void {
    $root = dirname(__DIR__, 2);
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive()
        ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    $directory = sys_get_temp_dir() . '/output-type-coverage-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $environment = array_merge(getenv(), [
        'KADUPUL_OUTPUT_TYPE_DSN' => self::$dsns['primary'],
        'KADUPUL_OUTPUT_TYPE_USER' => self::$user,
        'KADUPUL_OUTPUT_TYPE_PASSWORD' => self::$password,
        'KADUPUL_OUTPUT_TYPE_COVERAGE' => $coverage === null ? '' : $directory,
    ]);
    $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-d', 'pcov.directory=' . $root,
        '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
        $root . '/tests/Fixtures/poller-output-type-native.php', $root], $root, $environment);
    $process->setTimeout(30);
    try {
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        expect($process->getErrorOutput())->toBe('');
        $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($result['selected']['13'])->toBe(['traffic_in']);
        expect($result['selected']['empty'])->toBe(['traffic_in', 'traffic_out']);
        expect($result['selected']['missing'])->toBe(['traffic_in', 'traffic_out']);
        foreach (['1 OR 1=1', ' 13', '-1', '1e3'] as $invalid) {
            expect($result['selected'][$invalid])->toBe([]);
            expect($result['committed'][$invalid])->toBe([]);
            expect($result['queries'][$invalid])->toBe(0);
        }
        expect($result['committed']['13'])->toBe(['traffic_in']);
        expect($result['committed']['empty'])->toBe(['traffic_in', 'traffic_out']);
        expect($result['committed']['missing'])->toBe(['traffic_in', 'traffic_out']);
        expect($result['parameters']['13'])->toBe([17, 11, '13']);
        expect($result['parameters']['empty'])->toBe([17, 11]);
        expect($result['parameters']['missing'])->toBe([17, 11]);
        expect(count($result['warnings']))->toBe(8);
        foreach ($result['warnings'] as $warning) {
            expect($warning[1])->toBe('PCACHE');
            expect($warning[0])->toContain('local_data_id 11 and data_template_data_id 21');
        }
        if ($coverage !== null) {
            require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $sources = ['lib/utility.php', 'lib/database.php', 'lib/api_poller.php', 'lib/data_query.php', 'lib/xml.php', 'lib/functions.php',
                'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php',
                'src/Inventory/Infrastructure/Legacy/ConfirmedRows.php', 'src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php', 'src/Inventory/Infrastructure/Legacy/QueuedCollectorPurge.php',
                'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php', 'src/Platform/Infrastructure/Legacy/LegacyReferenceWriteTransaction.php',
                'cacti.sql', 'resource/snmp_queries/interface.xml', 'tests/Helpers/NativeChildCoverageEvidence.php', 'tests/Fixtures/rrd-process-coverage.php'];
            $markers = ['selection-valid', 'selection-empty', 'selection-missing', 'malformed-refused', 'commit-cleanup', 'operator-warning'];
            $hits = ['lib/utility.php', 'lib/database.php', 'lib/api_poller.php', 'lib/data_query.php', 'lib/xml.php',
                'src/Inventory/Infrastructure/Legacy/ConfirmedRows.php', 'src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php', 'src/Inventory/Infrastructure/Legacy/QueuedCollectorPurge.php',
                'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php', 'src/Platform/Infrastructure/Legacy/LegacyReferenceWriteTransaction.php'];
            $arguments = [$reports[0], $root, 'tests/Fixtures/poller-output-type-native.php', 'query-output-types-v1', $sources, $markers, $hits];
            $measured = \NativeChildCoverageEvidence::load(...$arguments);
            $warningLine = null;
            foreach (file($root . '/lib/utility.php') as $line => $text) {
                if (str_contains($text, 'WARNING: Invalid output_type for local_data_id')) {
                    $warningLine = $line + 1;
                    break;
                }
            }
            self::assertIsInt($warningLine);
            self::assertNotEmpty($measured->getData()->lineCoverage()[realpath($root . '/lib/utility.php')][$warningLine] ?? [], 'The changed malformed-output diagnostic must execute.');
            expect(\NativeChildCoverageEvidence::verifyRejections(...[...$arguments, 'lib/boost.php']))->toBe(count($sources) + count($markers) + 10);
            $coverage->merge($measured);
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});

test('actual common wrapper uses captured primary and default host zero', function (): void {
    if (!function_exists('poller_update_poller_cache_from_buffer')) {
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/utility.php');
        expect($source)->toBeString();
        eval('namespace { ' . \test_php_function_source($source, 'poller_update_poller_cache_from_buffer') . ' }');
    }
    $GLOBALS['config'] = ['poller_id' => 1, 'is_web' => false, 'config_options_array' => 'malformed prior cache'];
    $GLOBALS['database_hostname'] = 'owned';
    $GLOBALS['database_port'] = 1;
    $GLOBALS['database_default'] = 'fixture';
    $GLOBALS['database_sessions'] = ['owned:1:fixture' => $this->primary];
    $items = [$this->tuple(12, 1, 0, 'actual wrapper')];
    expect(\poller_update_poller_cache_from_buffer([12], $items))->toBeTrue();
    expect($this->rows($this->primary)[0]['arg1'])->toBe('actual wrapper');
    expect($this->rows($this->remote))->toBe([]);
    self::assertIsInt($GLOBALS['config']['config_options_array']['time_last_change_poller_item']);
    $GLOBALS['config']['is_web'] = true;
    $_SESSION['sess_config_array'] = 'malformed prior cache';
    \poller_update_poller_cache_from_buffer([12], $items);
    self::assertIsInt($_SESSION['sess_config_array']['time_last_change_poller_item']);
    expect(QueuedCollectorPurge::primary(['poller_id' => 3, 'connection' => 'online'], [], 'unused', $this->primary))->toBe($this->primary);
    $this->refused(fn() => QueuedCollectorPurge::primary(['poller_id' => 3, 'connection' => 'offline'], [], 'unused', $this->remote));
});

test('reindex cache rebuild reports success to its callers', function (): void {
    $source = file_get_contents(dirname(__DIR__, 2) . '/lib/poller.php');
    expect($source)->toBeString();
    $library = sys_get_temp_dir() . '/reindex-return-' . bin2hex(random_bytes(8));
    expect(mkdir($library, 0700))->toBeTrue();
    file_put_contents($library . '/data_query.php', '<?php');
    file_put_contents($library . '/snmp.php', '<?php');
    // The function runs in its own namespace so these stubs cannot shadow the real database layer.
    eval('namespace Kadupul\\ReindexReturnProbe { const SQL_NO_CACHE = \'\';'
        . ' function db_fetch_row_prepared() { return []; }'
        . ' function db_fetch_cell_prepared() { return null; }'
        . ' function get_data_query_array() { return []; }'
        . ' function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }'
        . \test_php_function_source($source, 'update_reindex_cache') . ' }');
    $GLOBALS['config'] = ['library_path' => $library];
    try {
        // A device with no host-query association has no index to rebuild, and the caller still sees success.
        expect(\Kadupul\ReindexReturnProbe\update_reindex_cache(7, 3))->toBeTrue();
    } finally {
        unlink($library . '/data_query.php');
        unlink($library . '/snmp.php');
        rmdir($library);
    }
});

test('deleted host and malformed plugin identity refuse', function (): void {
    $this->primary->exec("UPDATE host SET deleted='on' WHERE id=7");
    $this->refused(fn() => $this->apply());
    $this->refused(fn() => $this->apply([11], ['not a tuple']));
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('actual disabled and invalid snmp producer omissions allow cleanup', function (): void {
    $base = dirname(__DIR__, 2);
    require_once $base . '/lib/database.php';
    require_once $base . '/lib/api_poller.php';
    if (!defined('POLLER_ACTION_SNMP')) {
        require $base . '/include/global_constants.php';
    }
    foreach (['cacti_sizeof', 'cacti_count', 'clean_up_lines'] as $function) {
        if (!function_exists($function)) {
            $source = file_get_contents($base . '/lib/functions.php');
            expect($source)->toBeString();
            eval('namespace { ' . \test_php_function_source($source, $function) . ' }');
        }
    }
    $GLOBALS['database_hostname'] = 'owned';
    $GLOBALS['database_port'] = 1;
    $GLOBALS['database_default'] = 'fixture';
    $GLOBALS['database_sessions'] = ['owned:1:fixture' => $this->primary];
    $GLOBALS['database_total_queries'] = 0;
    $GLOBALS['config'] = ['is_web' => false, 'poller_id' => 1];
    $this->apply();
    $this->primary->exec("INSERT INTO host(id,poller_id,disabled) VALUES(8,3,'on'),(9,3,'')");
    $this->primary->exec('UPDATE host SET snmp_version=0 WHERE id=9');
    $disabled = \api_poller_cache_item_add(8, [], 11, 300, POLLER_ACTION_SNMP, 'traffic', 1);
    $invalid = \api_poller_cache_item_add(9, [], 11, 300, POLLER_ACTION_SNMP, 'traffic', 1);
    expect($disabled)->toBeNull();
    expect($invalid)->toBeNull();
    self::assertIsInt($this->apply([11], [$disabled, $invalid, false, '']));
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('host zero uses default primary and does not connect remote', function (): void {
    $calls = 0;
    $result = (new PollerCacheBufferWrite(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->write($this->primary, [12], [$this->tuple(12, 1, 0)], 1, $this->prefix, $this->suffix, function () use (&$calls): bool {
        $calls++;
        return false;
    }, static function (): void {}, static function (array $missing): void {});
    self::assertIsInt($result);
    expect($calls)->toBe(0);
    expect((int) $this->rows($this->primary)[0]['host_id'])->toBe(0);
});

test('empty items still clean selected cache', function (): void {
    $this->apply();
    self::assertIsInt($this->apply([11], []));
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('no selection preserves timestamp without polling writes', function (): void {
    self::assertIsInt($this->apply([], []));
    expect((string) $this->primary->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe('1');
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('batch keeps every raw payload across packets', function (): void {
    $items = [];
    for ($i = 0; $i < 6; $i++) {
        $items[] = $this->tuple(11, 3, 7, str_repeat('x', 55000) . $i);
    }
    self::assertIsInt($this->apply([11], $items));
    expect($this->rows($this->primary)[0]['arg1'])->toBe(str_repeat('x', 55000) . '5');
    expect($this->rows($this->remote))->toBe($this->rows($this->primary));
});

test('unavailable remote keeps primary and one warning', function (): void {
    $warnings = 0;
    $result = (new PollerCacheBufferWrite(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->write($this->primary, [11], [$this->tuple()], 3, $this->prefix, $this->suffix, static fn(): bool => false, function () use (&$warnings): void {
        $warnings++;
    }, static function (array $missing): void {});
    self::assertIsInt($result);
    expect($warnings)->toBe(1);
    expect($this->rows($this->primary))->toHaveCount(1);
    expect($this->rows($this->remote))->toBe([]);
});

test('mismatched owner refuses before any mutation', function (): void {
    $this->primary->exec('UPDATE host SET poller_id=1 WHERE id=7');
    $this->refused(fn() => $this->apply());
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('orphaned device skips one data source and rebuilds others', function (): void {
    $this->primary->exec("INSERT INTO host(id,poller_id,hostname) VALUES(8,3,'valid')");
    $this->primary->exec('INSERT INTO data_local(id,host_id) VALUES(13,8),(14,999)');
    $this->remote->exec("INSERT INTO host(id,poller_id,hostname) VALUES(8,3,'valid')");
    $this->remote->exec('INSERT INTO data_local(id,host_id) VALUES(13,8),(14,999)');
    $this->seedPollerItem(14, 3, 999, 'orphan stale');
    $items = [$this->tuple(13, 3, 8, 'valid rebuild'), $this->tuple(14, 3, 999, 'orphan tuple')];
    $skipped = [];
    self::assertIsInt($this->apply([13, 14], $items, skipped: $skipped));
    expect($skipped)->toBe([14]);
    expect($this->rows($this->primary))->toHaveCount(1);
    expect((int) $this->rows($this->primary)[0]['local_data_id'])->toBe(13);
    expect($this->rows($this->primary)[0]['arg1'])->toBe('valid rebuild');
    expect($this->rows($this->remote))->toBe($this->rows($this->primary));
});

test('all orphaned devices skip and clean stale cache', function (): void {
    $this->primary->exec('INSERT INTO data_local(id,host_id) VALUES(14,999),(15,1000)');
    $this->remote->exec('INSERT INTO data_local(id,host_id) VALUES(14,999),(15,1000)');
    $this->seedPollerItem(14, 3, 999, 'first orphan');
    $this->seedPollerItem(15, 3, 1000, 'second orphan');
    $skipped = [];
    self::assertIsInt($this->apply([14, 15], [$this->tuple(14, 3, 999, 'orphan'), $this->tuple(15, 3, 1000, 'orphan')], skipped: $skipped));
    expect($skipped)->toBe([14, 15]);
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('missing host and source refuse before cleanup', function (): void {
    $this->seedPollerItem(11, 3, 7, 'missing host stale');
    $this->primary->exec('DELETE FROM host WHERE id=7');
    $skipped = [];
    self::assertIsInt($this->apply([11], [], skipped: $skipped));
    expect($skipped)->toBe([11]);
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
    $this->refused(fn() => $this->apply([999], []));
});

test('caller savepoint success keeps unrelated work pending', function (): void {
    $this->primary->beginTransaction();
    $this->remote->beginTransaction();
    $this->primary->exec("INSERT INTO settings VALUES('caller','pending')");
    $this->apply();
    expect($this->primary->inTransaction())->toBeTrue();
    expect($this->remote->inTransaction())->toBeTrue();
    expect($this->primary->query("SELECT value FROM settings WHERE name='caller'")->fetchColumn())->toBe('pending');
    $this->primary->rollBack();
    $this->remote->rollBack();
    expect($this->rows($this->primary))->toBe([]);
    expect($this->rows($this->remote))->toBe([]);
});

test('caller failure rolls back only operation', function (): void {
    $this->primary->beginTransaction();
    $this->primary->exec("INSERT INTO settings VALUES('caller','pending')");
    $this->remote->exec("CREATE TRIGGER refuse_cache BEFORE INSERT ON poller_item FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture refusal'");
    $this->refused(fn() => $this->apply());
    expect($this->primary->inTransaction())->toBeTrue();
    expect($this->primary->query("SELECT value FROM settings WHERE name='caller'")->fetchColumn())->toBe('pending');
    expect($this->rows($this->primary))->toBe([]);
    $this->primary->rollBack();
});

test('prepare execute fetch and write failure refuse', function (): void {
    foreach (['prepare', 'execute', 'fetch', 'write'] as $fault) {
        $this->primary->fault = $fault;
        $this->refused(fn() => $this->apply());
        $this->primary->fault = null;
        expect($this->rows($this->primary))->toBe([]);
        expect($this->rows($this->remote))->toBe([]);
        expect($this->primary->inTransaction())->toBeFalse();
    }
});

test('commit failure has explicit partial outcome', function (): void {
    $this->primary->fault = 'commit';
    $this->refused(fn() => $this->apply());
    expect($this->primary->inTransaction())->toBeFalse();
    expect($this->rows($this->primary))->toBe([]);
    // The other server already committed; never claim distributed rollback.
    expect($this->rows($this->remote))->toHaveCount(1);
});

test('stored ownership changes refuse and roll back both units', function (): void {
    foreach ([$this->primary, $this->remote] as $database) {
        $database->exec('CREATE TRIGGER changed_cache_owner BEFORE INSERT ON poller_item FOR EACH ROW SET NEW.host_id=8');
        $this->refused(fn() => $this->apply());
        expect($this->rows($this->primary))->toBe([]);
        expect($this->rows($this->remote))->toBe([]);
        expect($this->primary->inTransaction())->toBeFalse();
        expect($this->remote->inTransaction())->toBeFalse();
        $database->exec('DROP TRIGGER changed_cache_owner');
    }
});

test('readback preserves other pollers and records outside cleanup', function (): void {
    foreach ([$this->primary, $this->remote] as $database) {
        $database->exec("INSERT INTO poller_item(local_data_id,poller_id,host_id,rrd_name,arg1,present) VALUES(11,2,99,'historical','retain',0)");
    }
    self::assertIsInt($this->apply([], [$this->tuple()]));
    expect($this->rows($this->remote))->toBe($this->rows($this->primary));
    expect($this->rows($this->primary))->toHaveCount(2);
    expect($this->rows($this->primary)[0]['arg1'])->toBe('retain');
    expect((int) $this->rows($this->primary)[0]['present'])->toBe(0);
    expect($this->rows($this->primary)[1]['arg1'])->toBe('plugin ! scalar');
});

test('changed timestamp refuses without claiming remote rollback', function (): void {
    $this->primary->exec("CREATE TRIGGER changed_cache_timestamp BEFORE INSERT ON settings FOR EACH ROW SET NEW.value=IF(NEW.name='time_last_change_poller_item','changed',NEW.value)");
    $this->refused(fn() => $this->apply());
    expect($this->rows($this->primary))->toBe([]);
    expect((int) $this->primary->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe(0);
    expect($this->rows($this->remote))->toHaveCount(1);
    expect($this->primary->inTransaction())->toBeFalse();
});

test('cleanup readback refuses retained selected rows', function (): void {
    $this->apply();
    $before = $this->rows($this->primary);
    $this->primary->exec('CREATE TRIGGER retain_cache_marker BEFORE UPDATE ON poller_item FOR EACH ROW SET NEW.present=OLD.present');
    $this->refused(fn() => $this->apply([11], []));
    expect($this->rows($this->primary))->toBe($before);
    expect($this->rows($this->remote))->toBe($before);
    expect($this->primary->inTransaction())->toBeFalse();
    expect($this->remote->inTransaction())->toBeFalse();
});

final class BufferReceiptPdo extends PDO
{
    public ?string $fault = null;

    public function __construct(string $dsn, string $user, string $password, array $options)
    {
        parent::__construct($dsn, $user, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BufferReceiptStatement::class, [$this]]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->fault === 'prepare' && str_starts_with($query, 'SELECT id, host_id')) {
            return false;
        }
        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        return $this->fault === 'commit' ? false : parent::commit();
    }
}

final class BufferReceiptStatement extends PDOStatement
{
    private bool $failedRead = false;

    protected function __construct(private BufferReceiptPdo $database) {}

    public function execute(?array $params = null): bool
    {
        if ($this->database->fault === 'execute' && str_starts_with($this->queryString, 'SELECT id, host_id')
            || $this->database->fault === 'write' && str_starts_with($this->queryString, 'INSERT INTO poller_item')) {
            return false;
        }
        return parent::execute($params);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        $this->failedRead = $this->database->fault === 'fetch' && str_starts_with($this->queryString, 'SELECT id, host_id');
        return $rows;
    }

    public function errorCode(): ?string
    {
        return $this->failedRead ? 'HY000' : parent::errorCode();
    }
}
