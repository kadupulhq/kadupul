<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\ForwardSchemaRepair;

use PDO;
use PDOStatement;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->tables = ['data_input_data', 'aggregate_graphs'];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database.');
    }
    $this->db = new class ($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]) extends PDO {
        public string $fault = '';
        public int $ddl = 0;
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if (str_starts_with($query, 'ALTER TABLE')) {
                ++$this->ddl;
                if ($this->fault === 'first DDL' || ($this->fault === 'second DDL' && str_contains($query, 'aggregate_graphs'))) {
                    $this->fault = '';
                    $query = 'ALTER TABLE kadupul_forward_absent ADD x int';
                }
            }
            return parent::prepare($query, $options);
        }
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            if ($this->fault === 'initial metadata'
                || ($this->fault === 'index readback' && $this->ddl === 1 && str_starts_with($query, 'SHOW INDEXES'))
                || ($this->fault === 'timestamp readback' && $this->ddl === 2 && str_starts_with($query, 'SHOW FULL COLUMNS'))) {
                $this->fault = '';
                $query = 'SHOW FULL COLUMNS FROM kadupul_forward_absent';
            }
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
    };
    $root = dirname(__DIR__, 2);
    require $root . '/include/global_constants.php';
    require __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require $root . '/lib/schema_repair_integrity.php';
    $GLOBALS['database_hostname'] = 'forward-fixture';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'forward-fixture';
    $GLOBALS['database_sessions'] = ['forward-fixture:0:forward-fixture' => $this->db];
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    execute('CREATE TABLE data_input_data (data_input_field_id mediumint unsigned NOT NULL DEFAULT 0, data_template_data_id int unsigned NOT NULL DEFAULT 0, PRIMARY KEY(data_input_field_id,data_template_data_id)) ENGINE=InnoDB');
    execute('CREATE TABLE aggregate_graphs (id int PRIMARY KEY, title_format varchar(128) NOT NULL, created timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB');
    execute("INSERT INTO aggregate_graphs VALUES (1,'old','2001-01-01 00:00:00')");
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if (!isset($this->db)) {
        return;
    }
    $this->db->fault = '';
    if ($this->db->inTransaction()) {
        $this->db->rollBack();
    }
    foreach (array_reverse($this->tables) as $table) {
        $this->db->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
});

function execute(string $sql): void
{
    expect(test()->db->exec($sql))->not->toBeFalse('Actual native fixture SQL failed.');
}

function assertRepaired(): void
{
    $indexes = test()->db->query('SHOW INDEXES FROM data_input_data')->fetchAll(PDO::FETCH_ASSOC);
    $index = array_values(array_filter($indexes, static fn(array $row): bool => $row['Key_name'] === 'data_input_field_id'));
    expect($index)->toHaveCount(1)
        ->and($index[0]['Column_name'])->toBe('data_input_field_id')
        ->and($index[0]['Index_type'])->toBe('BTREE')
        ->and((int) $index[0]['Non_unique'])->toBe(1)
        ->and($index[0]['Sub_part'])->toBeNull();
    execute("UPDATE aggregate_graphs SET title_format='changed' WHERE id=1");
    expect(test()->db->query('SELECT created FROM aggregate_graphs')->fetchColumn())->toBe('2001-01-01 00:00:00');
}

test('real missing index and timestamp repair is idempotent and preserves created data', function (): void {
    isolated(function (): void {
        expect(schema_repair_integrity())->toBeTrue()
            ->and($this->db->ddl)->toBe(2);
        assertRepaired();
        expect($GLOBALS['forward_schema_status'])->toBe([DB_STATUS_SUCCESS, DB_STATUS_SUCCESS])
            ->and(schema_repair_integrity())->toBeTrue()
            ->and($this->db->ddl)->toBe(2, 'An already repaired schema must perform no DDL.');
    });
});

dataset('failures', function (): iterable {
    foreach (['initial metadata', 'first DDL', 'second DDL', 'index readback', 'timestamp readback'] as $failure) {
        yield $failure => [$failure];
    }
});

test('real database failures remain visible and retryable', function (string $failure): void {
    isolated(function () use ($failure): void {
        $this->db->fault = $failure;
        expect(schema_repair_integrity())->toBeFalse()
            ->and($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
            ->and($this->db->query('SELECT created FROM aggregate_graphs')->fetchColumn())->toBe('2001-01-01 00:00:00');
        $indexes = $this->db->query('SHOW INDEXES FROM data_input_data')->fetchAll(PDO::FETCH_ASSOC);
        $present = array_any($indexes, static fn(array $row): bool => $row['Key_name'] === 'data_input_field_id');
        expect($present)->toBe(!in_array($failure, ['initial metadata', 'first DDL'], true), 'DDL already committed before later failure must remain visible.');
        $GLOBALS['forward_schema_status'] = [];
        expect(schema_repair_integrity())->toBeTrue()
            ->and($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
        assertRepaired();
    });
})->with('failures');

test('incompatible index is refused before either mutation', function (): void {
    isolated(function (): void {
        execute('CREATE UNIQUE INDEX data_input_field_id ON data_input_data(data_input_field_id)');
        expect(schema_repair_integrity())->toBeFalse()
            ->and($this->db->ddl)->toBe(0)
            ->and($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
            ->and(strtolower($this->db->query("SHOW FULL COLUMNS FROM aggregate_graphs WHERE Field='created'")->fetch(PDO::FETCH_ASSOC)['Extra']))->toContain('on update');
    });
});

test('caller transaction and its work are preserved without ddl', function (): void {
    isolated(function (): void {
        expect($this->db->beginTransaction())->toBeTrue();
        execute("INSERT INTO aggregate_graphs VALUES (2,'preserve','2001-01-01 00:00:00')");
        expect(schema_repair_integrity())->toBeFalse()
            ->and($this->db->inTransaction())->toBeTrue()
            ->and($this->db->ddl)->toBe(0)
            ->and($this->db->query('SELECT title_format FROM aggregate_graphs WHERE id=2')->fetchColumn())->toBe('preserve');
    });
});

test('temporary table shadow is refused without touching either persistent table', function (): void {
    isolated(function (): void {
        execute('CREATE TEMPORARY TABLE data_input_data (data_input_field_id int) ENGINE=InnoDB');
        $this->tables[] = 'data_input_data';
        expect(schema_repair_integrity())->toBeFalse()
            ->and($this->db->ddl)->toBe(0)
            ->and($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR);
        execute('DROP TEMPORARY TABLE data_input_data');
        expect(count($this->db->query('SHOW FULL COLUMNS FROM data_input_data')->fetchAll(PDO::FETCH_ASSOC)))->toBe(2)
            ->and(strtolower($this->db->query("SHOW FULL COLUMNS FROM aggregate_graphs WHERE Field='created'")->fetch(PDO::FETCH_ASSOC)['Extra']))->toContain('on update');
    });
});

test('unsupported timestamp attributes require manual review before any ddl', function (): void {
    isolated(function (): void {
        execute("ALTER TABLE aggregate_graphs MODIFY created timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'operator metadata'");
        expect(schema_repair_integrity())->toBeFalse()
            ->and($this->db->ddl)->toBe(0)
            ->and($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
            ->and($this->db->query("SHOW FULL COLUMNS FROM aggregate_graphs WHERE Field='created'")->fetch(PDO::FETCH_ASSOC)['Comment'])->toBe('operator metadata');
    });
});

test('whole historical and forward migration share the verified repair', function (): void {
    isolated(function (): void {
        $schemas = [
            'automation_devices' => '(snmp_priv_protocol char(4))',
            'automation_snmp_items' => '(snmp_priv_protocol char(4))',
            'snmpagent_managers' => '(snmp_priv_protocol char(4) NOT NULL)',
            'settings' => '(name varchar(128) PRIMARY KEY, value varchar(255))',
            'settings_user' => '(name varchar(128))',
            'snmp_query_graph' => '(snmp_query_id int, graph_template_id int)',
            'user_auth_row_cache' => '(class varchar(20), time timestamp)',
            'user_domains_ldap' => '(encryption int)',
        ];
        foreach ($schemas as $table => $schema) {
            $this->tables[] = $table;
            execute('CREATE TABLE `' . $table . '` ' . $schema . ' ENGINE=InnoDB');
        }
        $this->tables[] = 'poller_output_rejected';
        $root = dirname(__DIR__, 2);
        require $root . '/install/upgrades/1_2_31.php';
        require $root . '/install/upgrades/1_2_35.php';
        upgrade_to_1_2_31();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
        assertRepaired();
        expect($this->db->query('SELECT * FROM poller_output_rejected'))->not->toBeFalse();
        $before = $this->db->ddl;
        upgrade_to_1_2_35();
        expect($this->db->ddl)->toBe($before, 'The forward migration must share the already completed repair.')
            ->and($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
    });
});
