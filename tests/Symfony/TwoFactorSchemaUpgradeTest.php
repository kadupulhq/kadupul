<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\TwoFactorSchemaUpgrade;

use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use PDO;
use PDOStatement;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The 1.2.43 step on a real server: it creates the second-factor tables as
// cacti.sql does, the audit accepts both, a rerun keeps rows, another shape
// or a failed create stops the step before the version is written, and the
// key file is created on the primary only.

const TABLES = ['user_auth_two_factor', 'user_auth_two_factor_recovery', 'user_auth_two_factor_policy'];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database; the 1.2.43 upgrade was not run.');
    }
    $this->db = new class ($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]) extends PDO {
        public bool $failCreate = false;

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if ($this->failCreate && str_starts_with($query, 'CREATE TABLE')) {
                $query = 'CREATE TABLE kadupul_upgrade_absent.denied (x int)';
            }

            return parent::prepare($query, $options);
        }
    };
    $root = dirname(__DIR__, 2);
    require $root . '/include/global_constants.php';
    require __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require $root . '/install/upgrades/1_2_43.php';
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    $this->keys = sys_get_temp_dir() . '/two-factor-upgrade-' . bin2hex(random_bytes(6));
    $this->installation = sys_get_temp_dir() . '/two-factor-installation-' . bin2hex(random_bytes(6));
    configure(1);
    drop();
});

/** The upgrade reads $poller_id and $path_two_factor_key from the installation's config.php. */
function configure(int $collector): void
{
    (new Filesystem())->dumpFile(test()->installation . '/include/config.php', sprintf("<?php\n\$poller_id = %d;\n\$path_two_factor_key = %s;\n", $collector, var_export(test()->keys . '/two-factor.key', true)));
}

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if (isset($this->db)) {
        $this->db->failCreate = false;
        drop();
        (new Filesystem())->remove([$this->keys, $this->installation]);
    }
});

test('the upgrade creates what a fresh install creates and the audit accepts both', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (TABLES as $table) {
            expect(preg_match('/^CREATE TABLE ' . $table . ' \(.*?^\) [^;\n]*;/ms', $sql, $create))->toBe(1, $table)
                ->and($this->db->exec(rtrim($create[0], ';')))->not->toBeFalse($table);
        }
        $fresh = definitions();
        drop();

        upgrade_to_1_2_43($this->installation);

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definitions())->toBe($fresh);
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));
        foreach (TABLES as $table) {
            $audit = TableAudit::of(live($table), $baseline, PluginSchemaChanges::none(), true);
            expect($audit->status)->toBe(AuditTableStatus::Audited, $table)
                ->and([$audit->findings, $audit->errors, $audit->warnings, $audit->clauses])->toBe([[], 0, 0, []], $table);
        }
        expect(fileperms($this->keys . '/two-factor.key') & 0o777)->toBe(0o600, 'the primary creates the key');
    });
});

test('a rerun keeps the rows and the key', function (): void {
    isolated(function (): void {
        upgrade_to_1_2_43($this->installation);
        $key = (string) file_get_contents($this->keys . '/two-factor.key');
        expect($this->db->exec('INSERT INTO user_auth_two_factor_policy VALUES (4, 1800000000)'))->not->toBeFalse();

        upgrade_to_1_2_43($this->installation);

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and((string) $this->db->query('SELECT COUNT(*) FROM user_auth_two_factor_policy')->fetchColumn())->toBe('1')
            ->and(file_get_contents($this->keys . '/two-factor.key'))->toBe($key);
    });
});

test('a remote collector does not create a key', function (): void {
    isolated(function (): void {
        configure(2);

        upgrade_to_1_2_43($this->installation);

        expect($this->keys)->not->toBeDirectory();
    });
});

test('a key that cannot be created is logged and the schema still upgrades', function (): void {
    isolated(function (): void {
        $inside = $this->installation . '/keys/two-factor.key';
        (new Filesystem())->dumpFile($this->installation . '/include/config.php', sprintf("<?php\n\$poller_id = 1;\n\$path_two_factor_key = %s;\n", var_export($inside, true)));
        $GLOBALS['two_factor_upgrade_log'] = [];
        // The installer's logger; this test runs in its own process.
        function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP'): void
        {
            $GLOBALS['two_factor_upgrade_log'][] = [$environ, $message];
        }

        upgrade_to_1_2_43($this->installation);

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and($inside)->not->toBeFile()
            ->and($GLOBALS['two_factor_upgrade_log'])->toHaveCount(1);
        [$environ, $message] = $GLOBALS['two_factor_upgrade_log'][0];
        expect($environ)->toBe('INSTALL')
            ->and($message)->toStartWith('WARNING: The second-factor key ' . $inside . ' must be outside the installation');
    });
});

test('an existing table of another shape stops the step without touching it', function (): void {
    isolated(function (): void {
        expect($this->db->exec('CREATE TABLE user_auth_two_factor (user_id int unsigned NOT NULL PRIMARY KEY, secret varchar(64)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'))->not->toBeFalse()
            ->and($this->db->exec("INSERT INTO user_auth_two_factor VALUES (9, 'plain')"))->not->toBeFalse();

        expect(fn() => upgrade_to_1_2_43($this->installation))->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('user_auth_two_factor is missing or differs');
        }, message: 'The step accepted a table it did not define.');
        expect(array_map(static fn(array $row): array => array_map('strval', $row), $this->db->query('SELECT * FROM user_auth_two_factor')->fetchAll(PDO::FETCH_NUM)))->toBe([['9', 'plain']])
            ->and($this->keys)->not->toBeDirectory('no key before the tables are confirmed');
    });
});

test('a failed create stops the step and a retry succeeds', function (): void {
    isolated(function (): void {
        $this->db->failCreate = true;
        expect(fn() => upgrade_to_1_2_43($this->installation))->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('user_auth_two_factor is missing');
        }, message: 'The step continued after its CREATE TABLE failed.');
        expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR);

        $this->db->failCreate = false;
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_43($this->installation);
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definitions())->toHaveCount(3);
    });
});

/** @return array<string, string> SHOW CREATE TABLE by table */
function definitions(): array
{
    $found = [];
    foreach (TABLES as $table) {
        $statement = test()->db->query('SHOW CREATE TABLE ' . $table);
        expect($statement)->not->toBeFalse($table . ' was not created');
        $found[$table] = (string) $statement->fetch(PDO::FETCH_NUM)[1];
    }

    return $found;
}

function live(string $table): LiveTable
{
    $status = test()->db->query("SHOW TABLE STATUS LIKE '" . $table . "'")->fetch(PDO::FETCH_ASSOC);
    $pick = static fn(array $row, array $fields): array => array_map(static fn(string $f): ?string => $row[$f] === null ? null : (string) $row[$f], array_combine($fields, $fields));

    return new LiveTable(
        $table,
        new TableStatus($status['Engine'], $status['Collation'], $status['Row_format'], (int) $status['Rows']),
        array_map(static fn(array $row): array => $pick($row, ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra']), test()->db->query('SHOW FULL COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
        array_map(static fn(array $row): array => $pick($row, ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment']), test()->db->query('SHOW INDEXES FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
    );
}

function drop(): void
{
    foreach (TABLES as $table) {
        test()->db->exec('DROP TABLE IF EXISTS ' . $table);
    }
}
