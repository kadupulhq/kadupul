<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerMigrationIntegration;

use Kadupul\Platform\Infrastructure\Legacy\InstallerAutomationRepair;
use Kadupul\Platform\Infrastructure\Legacy\InstallerCollectorConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallerColorImport;
use Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions;
use Symfony\Component\Filesystem\Filesystem;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// Native driver/schema acceptance for the extracted installer support services.

// Load declaration-only native libraries after establishing an explicitly owned database.
beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->created = false;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('An explicitly configured disposable MySQL/MariaDB server is required.');
    }
    expect(preg_match('/(?:^mysql:|;)host=([^;]+)/', $dsn, $host))->toBe(1);
    $this->databaseHost = $host[1];
    $this->databasePort = preg_match('/;port=([0-9]+)/', $dsn, $port) === 1 ? $port[1] : '3306';
    $this->administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'installer_services_' . bin2hex(random_bytes(10));
    $this->administrator->exec('CREATE DATABASE ' . $this->schema . ' CHARACTER SET utf8mb4');
    $this->created = true;
    $this->local = connection($this->schema);
    $this->directory = sys_get_temp_dir() . '/installer-native-' . bin2hex(random_bytes(10));
    mkdir($this->directory, 0700);
    mkdir($this->directory . '/log', 0700);
    mkdir($this->directory . '/include', 0700);
    $root = dirname(__DIR__, 2);
    // Production installer bootstrap disables ordinary metadata caches during DDL.
    define('IN_CACTI_INSTALL', true);
    require $root . '/include/global_constants.php';
    require $root . '/lib/functions.php';
    require $root . '/lib/database.php';
    require $root . '/install/functions.php';
    $GLOBALS['config'] = ['base_path' => $root, 'poller_id' => 1, 'is_web' => false, 'cacti_server_os' => 'unix', 'cacti_db_version' => 'new_install'];
    $GLOBALS['database_hostname'] = 'database';
    $GLOBALS['database_port'] = 3306;
    $GLOBALS['database_default'] = $this->schema;
    $GLOBALS['database_username'] = getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root';
    $GLOBALS['database_password'] = getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '';
    $GLOBALS['database_total_queries'] = 0;
    $GLOBALS['database_last_error'] = false;
    $GLOBALS['local_db_cnn_id'] = $this->local;
    $GLOBALS['cacti_upgrade_version'] = '1.3.0';
    $GLOBALS['database_upgrade_status'] = [];
    $GLOBALS['settings'] = [];
    $_SESSION = [];
    LegacyConnectionRegistry::setDefaultSession($this->local);
    $source = file_get_contents($root . '/cacti.sql');
    foreach (['settings', 'colors', 'poller'] as $table) {
        expect(preg_match('~CREATE TABLE [`]?' . $table . '[`]?\s*\(.*?;~s', $source, $match))->toBe(1);
        importTable($this->local, $match[0]);
    }
    $this->local->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['path_cactilog', $this->directory . '/log/cacti.log']);
});

/** Bind each connection to its owned schema without changing the native default implicitly. */
function connection(string $schema): \PDO
{
    $dsn = preg_replace('/;dbname=[^;]*/i', '', getenv('KADUPUL_TEST_MYSQL_DSN')) . ';dbname=' . $schema;
    return new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Import fixture DDL under the dump's own session mode, then restore runtime strictness. */
function importTable(\PDO $connection, string $ddl): void
{
    $mode = $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    expect($mode)->toBeString();
    $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect(preg_match('/SET @sqlmode= "";\s*SET SESSION sql_mode = @sqlmode;/', $source, $header))->toBe(1);
    try {
        foreach (explode(';', $header[0]) as $statement) {
            if (trim($statement) !== '') {
                $connection->exec($statement);
            }
        }
        $connection->exec($ddl);
    } finally {
        $connection->prepare('SET SESSION sql_mode = ?')->execute([$mode]);
    }
}

// Preserve failed setup evidence while always removing owned schemas and fixture files.
afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if ($this->created) {
        if (isset($this->local) && $this->local->inTransaction()) {
            $this->local->rollBack();
        }
        $this->administrator->exec('DROP DATABASE ' . $this->schema);
    }
    if (isset($this->directory)) {
        (new Filesystem())->remove($this->directory);
    }
});

// Prepared native helpers execute actual DDL and preserve the caller's settings transaction.
test('native migration helpers use the installed schema and preserve caller work', function (): void {
    isolated(function (): void {
        ob_start();
        try {
            expect(\db_install_execute('CREATE TABLE migration_fixture (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB'))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_add_column('migration_fixture', ['name' => 'value', 'type' => 'varchar(64)', 'NULL' => true]))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_add_key('migration_fixture', 'KEY', 'value_idx', ['value']))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_add_key('migration_fixture', 'KEY', 'value_idx', ['value']))->toBe(DB_STATUS_SKIPPED)
                ->and(\db_install_execute('INSERT INTO migration_fixture VALUES (?, ?)', [1, 'native-value']))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_fetch_cell('SELECT value FROM migration_fixture WHERE id = ?', [1]))->toBe(['status' => DB_STATUS_SUCCESS, 'data' => 'native-value']);
            $GLOBALS['database_last_error'] = 'stale prior error';
            expect(\db_install_fetch_row('SELECT * FROM migration_fixture')['status'])->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_fetch_assoc('SELECT * FROM migration_fixture')['status'])->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_drop_key('migration_fixture', 'KEY', 'value_idx'))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_drop_column('migration_fixture', 'value'))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_rename_table('migration_fixture', 'renamed_fixture'))->toBe(DB_STATUS_SUCCESS)
                ->and(\db_install_drop_table('renamed_fixture'))->toBe(DB_STATUS_SUCCESS);
            $this->local->exec("INSERT INTO settings (name, value) VALUES ('rename_old','kept'), ('rename_new','previous')");
            $this->local->beginTransaction();
            \db_install_swap_setting('rename_old', 'rename_new');
            expect($this->local->inTransaction())->toBeTrue()
                ->and($this->local->query("SELECT value FROM settings WHERE name='rename_new'")->fetchColumn())->toBe('kept');
            $this->local->rollBack();
            expect($this->local->query("SELECT value FROM settings WHERE name='rename_old'")->fetchColumn())->toBe('kept')
                ->and($this->local->query("SELECT value FROM settings WHERE name='rename_new'")->fetchColumn())->toBe('previous')
                ->and(LegacyConnectionRegistry::select(false))->toBe($this->local);
        } finally {
            ob_end_clean();
        }
    });
});

// Shipped rules may refer to bundled templates that the operator did not select.
test('automation repair preserves rules for unselected templates', function (): void {
    isolated(function (): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($source)->toBeString();
        foreach (['automation_graph_rules', 'snmp_query', 'snmp_query_graph'] as $table) {
            expect(preg_match('~CREATE TABLE [`]?' . $table . '[`]?\s*\(.*?;~s', $source, $match))->toBe(1);
            importTable($this->local, $match[0]);
        }
        expect(preg_match('~INSERT INTO `automation_graph_rules` VALUES .*?;~s', $source, $seed))->toBe(1);
        $this->local->exec($seed[0]);
        $before = $this->local->query('SELECT * FROM automation_graph_rules ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        expect($before)->not->toBeEmpty();
        (new InstallerAutomationRepair(new NativeInstallerFunctions()))->repair();
        expect($this->local->query('SELECT * FROM automation_graph_rules ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC))->toBe($before);
    });
});

// A handled earlier native query error must not poison a new repair or hide its own failures.
test('automation repair resets prior errors but still rejects current read failures', function (): void {
    isolated(function (): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($source)->toBeString();
        foreach (['automation_graph_rules', 'snmp_query', 'snmp_query_graph'] as $table) {
            expect(preg_match('~CREATE TABLE [`]?' . $table . '[`]?\s*\(.*?;~s', $source, $match))->toBe(1);
            importTable($this->local, $match[0]);
        }
        expect(preg_match('~INSERT INTO `automation_graph_rules` VALUES .*?;~s', $source, $seed))->toBe(1);
        $this->local->exec($seed[0]);
        $before = $this->local->query('SELECT * FROM automation_graph_rules ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        expect(\db_fetch_cell_prepared('SELECT unavailable_fixture_column FROM snmp_query'))->toBeFalse()
            ->and(\db_error())->not->toBeEmpty();
        $repair = new InstallerAutomationRepair(new NativeInstallerFunctions());
        $repair->repair();
        expect(\db_error())->toBeFalse()
            ->and($this->local->query('SELECT * FROM automation_graph_rules ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC))->toBe($before);
        $this->local->exec('DROP TABLE snmp_query');
        expect(fn() => $repair->repair())->toThrow(function (\RuntimeException $error) use (&$before): void {
            expect($error->getMessage())->toContain('template references')
                ->and(\db_error())->not->toBeEmpty()
                ->and($this->local->query('SELECT * FROM automation_graph_rules ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC))->toBe($before);
        }, message: 'A new native template read failure was accepted.');
    });
});

// Release color imports are idempotent and execute native bound writes on the actual schema.
test('native color import is idempotent without changing custom colors', function (): void {
    isolated(function (): void {
        $this->local->exec("INSERT INTO colors (name, hex, read_only) VALUES ('Custom','A1B2C3','')");
        $import = new InstallerColorImport(dirname(__DIR__, 2), new NativeInstallerFunctions());
        expect($import->import())->toBeTrue();
        $first = $this->local->query('SELECT name, hex, read_only FROM colors ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        expect(count($first))->toBeGreaterThan(100)
            ->and($import->import())->toBeTrue()
            ->and($this->local->query('SELECT name, hex, read_only FROM colors ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC))->toBe($first)
            ->and($this->local->query("SELECT name FROM colors WHERE hex='A1B2C3'")->fetchColumn())->toBe('Custom');
    });
});

// Distinct local/remote IDs prove that collector registration reads the supplied remote session.
test('collector registration uses remote identity rather than the local default', function (): void {
    isolated(function (): void {
        $remoteSchema = 'installer_remote_' . bin2hex(random_bytes(10));
        $this->administrator->exec('CREATE DATABASE ' . $remoteSchema . ' CHARACTER SET utf8mb4');
        try {
            $remote = connection($remoteSchema);
            importTable($remote, 'CREATE TABLE poller LIKE ' . $this->schema . '.poller');
            $hostname = gethostname();
            $remote->prepare('INSERT INTO poller (id, hostname, last_update, last_status, last_sync) VALUES (?, ?, NOW(), NOW(), NOW())')->execute([7, $hostname]);
            $this->local->prepare('INSERT INTO poller (id, hostname, last_update, last_status, last_sync) VALUES (?, ?, NOW(), NOW(), NOW())')->execute([9, $hostname]);
            $file = $this->directory . '/include/config.php';
            file_put_contents($file, '<?php $poller_id = 1; // retained comment');
            $service = new InstallerCollectorConfiguration($this->directory, new NativeInstallerFunctions());
            expect($service->update([$this->databaseHost, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', $remoteSchema, 'mysql', $this->databasePort, 1, false, false, false, false], []))->toBe('')
                ->and(file_get_contents($file))->toBe('<?php $poller_id = 7; // retained comment')
                ->and(LegacyConnectionRegistry::select(false))->toBe($this->local)
                ->and($remote->query('SELECT id FROM poller')->fetchAll(\PDO::FETCH_ASSOC))->toBe([['id' => 7]])
                ->and($this->local->query('SELECT id FROM poller')->fetchAll(\PDO::FETCH_ASSOC))->toBe([['id' => 9]])
                ->and(function_exists('__'))->toBeFalse();
            $remote->exec('DELETE FROM poller');
            expect(fn() => $service->update([$this->databaseHost, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', $remoteSchema, 'mysql', $this->databasePort, 1, false, false, false, false], []))->toThrow(function (\RuntimeException $error): void {
                expect($error->getMessage())->toContain('authenticated native installer runtime');
            }, message: 'Incomplete native runtime initialized a collector.');
            expect((int) $remote->query('SELECT COUNT(*) FROM poller')->fetchColumn())->toBe(0);

        } finally {
            $this->administrator->exec('DROP DATABASE ' . $remoteSchema);
        }
    });
});

// An incomplete native bootstrap fails before path discovery or diagnostic writes.
test('path catalog requires the native translation runtime', function (): void {
    isolated(function (): void {
        expect(function_exists('__'))->toBeFalse();
        $service = new \Kadupul\Platform\Infrastructure\Legacy\InstallerToolPaths(new NativeInstallerFunctions());
        $this->expectException(\RuntimeException::class);
        $service->tool('php_binary', ['unix' => '/bin/php'], ['cacti_server_os' => 'unix'], []);
    });
});
