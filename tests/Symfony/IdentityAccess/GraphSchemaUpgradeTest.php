<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\IdentityAccess\GraphSchemaUpgrade;

use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use PDO;
use RuntimeException;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The 1.2.46 step on a real server: the graph grant table as cacti.sql creates
// it, which the audit accepts, and the graph realm of the admin account.

const TABLES = ['kadupul_graph_grant', 'user_auth', 'user_auth_realm'];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database; the 1.2.46 upgrade was not run.');
    }
    $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    $root = dirname(__DIR__, 3);
    require $root . '/include/global_constants.php';
    require dirname(__DIR__) . '/Fixtures/forward_schema_repair_bridge.php';
    require $root . '/install/upgrades/1_2_46.php';
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    foreach (TABLES as $table) {
        $this->db->exec('DROP TABLE IF EXISTS ' . $table);
    }
    foreach (['user_auth', 'user_auth_realm'] as $table) {
        preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', (string) file_get_contents($root . '/cacti.sql'), $create);
        $this->db->exec($create[0]);
    }
    $this->db->exec("INSERT INTO user_auth (id, username) VALUES (1, 'admin')");
});

afterEach(function (): void {
    if (inIsolatedProcess() && isset($this->db)) {
        foreach (TABLES as $table) {
            $this->db->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }
});

test('the upgrade creates what a fresh install creates, grants the realm and reruns', function (): void {
    isolated(function (): void {
        $root = dirname(__DIR__, 3);
        expect(preg_match('/^CREATE TABLE kadupul_graph_grant \(.*?^\) [^;\n]*;/ms', (string) file_get_contents($root . '/cacti.sql'), $create))->toBe(1)
            ->and($this->db->exec(rtrim($create[0], ';')))->not->toBeFalse();
        $fresh = definition();
        $this->db->exec('DROP TABLE kadupul_graph_grant');

        upgrade_to_1_2_46();
        $this->db->exec("INSERT INTO kadupul_graph_grant VALUES ('user', 1, 'ks_00000000000000000000000001', 'allow', 1, 1, 1)");
        upgrade_to_1_2_46();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definition())->toBe($fresh)
            ->and((string) $this->db->query('SELECT COUNT(*) FROM kadupul_graph_grant')->fetchColumn())->toBe('1')
            ->and((string) $this->db->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 1 AND realm_id = 31')->fetchColumn())->toBe('1');
        $audit = TableAudit::of(live(), AuditSchemaDump::parse((string) file_get_contents($root . '/docs/audit_schema.sql')), PluginSchemaChanges::none(), true);
        expect($audit->status)->toBe(AuditTableStatus::Audited)
            ->and([$audit->findings, $audit->errors, $audit->warnings, $audit->clauses])->toBe([[], 0, 0, []]);
    });
});

test('a table of another shape stops the step before the realm is granted', function (): void {
    isolated(function (): void {
        $this->db->exec('CREATE TABLE kadupul_graph_grant (scope_id char(29) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        expect(fn() => upgrade_to_1_2_46())->toThrow(RuntimeException::class, 'kadupul_graph_grant is missing or differs');
        expect((string) $this->db->query('SELECT COUNT(*) FROM user_auth_realm')->fetchColumn())->toBe('0');
    });
});

function definition(): string
{
    $statement = test()->db->query('SHOW CREATE TABLE kadupul_graph_grant');
    expect($statement)->not->toBeFalse('kadupul_graph_grant was not created');

    return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $statement->fetch(PDO::FETCH_NUM)[1]);
}

function live(): LiveTable
{
    $db = test()->db;
    $status = $db->query("SHOW TABLE STATUS LIKE 'kadupul_graph_grant'")->fetch(PDO::FETCH_ASSOC);
    $pick = static fn(array $row, array $fields): array => array_map(static fn(string $f): ?string => $row[$f] === null ? null : (string) $row[$f], array_combine($fields, $fields));

    return new LiveTable(
        'kadupul_graph_grant',
        new TableStatus($status['Engine'], $status['Collation'], $status['Row_format'], (int) $status['Rows']),
        array_map(static fn(array $row): array => $pick($row, ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra']), $db->query('SHOW FULL COLUMNS FROM kadupul_graph_grant')->fetchAll(PDO::FETCH_ASSOC)),
        array_map(static fn(array $row): array => $pick($row, ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment']), $db->query('SHOW INDEXES FROM kadupul_graph_grant')->fetchAll(PDO::FETCH_ASSOC)),
    );
}
