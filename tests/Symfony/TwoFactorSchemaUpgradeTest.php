<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The 1.2.43 step on a real server: it creates the second-factor tables as
 * cacti.sql does, the audit accepts both, a rerun keeps rows, another shape
 * or a failed create stops the step before the version is written, and the
 * key file is created on the primary only.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TwoFactorSchemaUpgradeTest extends TestCase
{
    private const array TABLES = ['user_auth_two_factor', 'user_auth_two_factor_recovery', 'user_auth_two_factor_policy'];

    private PDO $db;
    private string $keys;
    private string $installation;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database; the 1.2.43 upgrade was not run.');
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
        $this->configure(1);
        $this->drop();
    }

    /** The upgrade reads $poller_id and $path_two_factor_key from the installation's config.php. */
    private function configure(int $collector): void
    {
        (new Filesystem())->dumpFile($this->installation . '/include/config.php', sprintf("<?php\n\$poller_id = %d;\n\$path_two_factor_key = %s;\n", $collector, var_export($this->keys . '/two-factor.key', true)));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->failCreate = false;
            $this->drop();
            (new Filesystem())->remove([$this->keys, $this->installation]);
        }
    }

    public function testTheUpgradeCreatesWhatAFreshInstallCreatesAndTheAuditAcceptsBoth(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/^CREATE TABLE ' . $table . ' \(.*?^\) [^;\n]*;/ms', $sql, $create), $table);
            self::assertNotFalse($this->db->exec(rtrim($create[0], ';')), $table);
        }
        $fresh = $this->definitions();
        $this->drop();

        upgrade_to_1_2_43($this->installation);

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame($fresh, $this->definitions());
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));
        foreach (self::TABLES as $table) {
            $audit = TableAudit::of($this->live($table), $baseline, PluginSchemaChanges::none(), true);
            self::assertSame(AuditTableStatus::Audited, $audit->status, $table);
            self::assertSame([[], 0, 0, []], [$audit->findings, $audit->errors, $audit->warnings, $audit->clauses], $table);
        }
        self::assertSame(0o600, fileperms($this->keys . '/two-factor.key') & 0o777, 'the primary creates the key');
    }

    public function testARerunKeepsTheRowsAndTheKey(): void
    {
        upgrade_to_1_2_43($this->installation);
        $key = (string) file_get_contents($this->keys . '/two-factor.key');
        self::assertNotFalse($this->db->exec('INSERT INTO user_auth_two_factor_policy VALUES (4, 1800000000)'));

        upgrade_to_1_2_43($this->installation);

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('1', (string) $this->db->query('SELECT COUNT(*) FROM user_auth_two_factor_policy')->fetchColumn());
        self::assertSame($key, file_get_contents($this->keys . '/two-factor.key'));
    }

    public function testARemoteCollectorDoesNotCreateAKey(): void
    {
        $this->configure(2);

        upgrade_to_1_2_43($this->installation);

        self::assertDirectoryDoesNotExist($this->keys);
    }

    public function testAKeyThatCannotBeCreatedIsLoggedAndTheSchemaStillUpgrades(): void
    {
        $inside = $this->installation . '/keys/two-factor.key';
        (new Filesystem())->dumpFile($this->installation . '/include/config.php', sprintf("<?php\n\$poller_id = 1;\n\$path_two_factor_key = %s;\n", var_export($inside, true)));
        $GLOBALS['two_factor_upgrade_log'] = [];
        // The installer's logger; this test runs in its own process.
        function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP'): void
        {
            $GLOBALS['two_factor_upgrade_log'][] = [$environ, $message];
        }

        upgrade_to_1_2_43($this->installation);

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertFileDoesNotExist($inside);
        self::assertCount(1, $GLOBALS['two_factor_upgrade_log']);
        [$environ, $message] = $GLOBALS['two_factor_upgrade_log'][0];
        self::assertSame('INSTALL', $environ);
        self::assertStringStartsWith('WARNING: The second-factor key ' . $inside . ' must be outside the installation', $message);
    }

    public function testAnExistingTableOfAnotherShapeStopsTheStepWithoutTouchingIt(): void
    {
        self::assertNotFalse($this->db->exec('CREATE TABLE user_auth_two_factor (user_id int unsigned NOT NULL PRIMARY KEY, secret varchar(64)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));
        self::assertNotFalse($this->db->exec("INSERT INTO user_auth_two_factor VALUES (9, 'plain')"));

        try {
            upgrade_to_1_2_43($this->installation);
            self::fail('The step accepted a table it did not define.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('user_auth_two_factor is missing or differs', $e->getMessage());
        }
        self::assertSame([['9', 'plain']], array_map(static fn(array $row): array => array_map('strval', $row), $this->db->query('SELECT * FROM user_auth_two_factor')->fetchAll(PDO::FETCH_NUM)));
        self::assertDirectoryDoesNotExist($this->keys, 'no key before the tables are confirmed');
    }

    public function testAFailedCreateStopsTheStepAndARetrySucceeds(): void
    {
        $this->db->failCreate = true;
        try {
            upgrade_to_1_2_43($this->installation);
            self::fail('The step continued after its CREATE TABLE failed.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('user_auth_two_factor is missing', $e->getMessage());
        }
        self::assertContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);

        $this->db->failCreate = false;
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_43($this->installation);
        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertCount(3, $this->definitions());
    }

    /** @return array<string, string> SHOW CREATE TABLE by table */
    private function definitions(): array
    {
        $found = [];
        foreach (self::TABLES as $table) {
            $statement = $this->db->query('SHOW CREATE TABLE ' . $table);
            self::assertNotFalse($statement, $table . ' was not created');
            $found[$table] = (string) $statement->fetch(PDO::FETCH_NUM)[1];
        }

        return $found;
    }

    private function live(string $table): LiveTable
    {
        $status = $this->db->query("SHOW TABLE STATUS LIKE '" . $table . "'")->fetch(PDO::FETCH_ASSOC);
        $pick = static fn(array $row, array $fields): array => array_map(static fn(string $f): ?string => $row[$f] === null ? null : (string) $row[$f], array_combine($fields, $fields));

        return new LiveTable(
            $table,
            new TableStatus($status['Engine'], $status['Collation'], $status['Row_format'], (int) $status['Rows']),
            array_map(static fn(array $row): array => $pick($row, ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra']), $this->db->query('SHOW FULL COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
            array_map(static fn(array $row): array => $pick($row, ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment']), $this->db->query('SHOW INDEXES FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
        );
    }

    private function drop(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
