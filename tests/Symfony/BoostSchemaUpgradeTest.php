<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\BoostSchemaUpgrade;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use PDO;
use PDOStatement;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The 1.2.38 step: run-scoped Boost partition status and the Messenger
// transport table; and the 1.2.42 step: the durable, partition-keyed Boost
// assignment table. The database tests need KADUPUL_TEST_MYSQL_DSN.

const QUEUE = 'kadupul_messenger_messages';
const STATUS = 'poller_output_boost_processes';
const WORK_LIST = 'poller_output_boost_local_data_ids';

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->db = null;
    $root = dirname(__DIR__, 2);
    require_once $root . '/include/global_constants.php';
    require_once __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require_once $root . '/install/upgrades/1_2_38.php';
    require_once $root . '/install/upgrades/1_2_42.php';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        return;
    }
    $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    drop();
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if ($this->db !== null) {
        drop();
    }
});

test('upgrade adds run scoped status and queue table', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, status varchar(255) default NULL, PRIMARY KEY (sock_int_value)) ENGINE=MEMORY');
        $db->exec("INSERT INTO " . STATUS . " (status) VALUES ('5')");

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(columns(STATUS))->toBe('sock_int_value,run_id,process_handler,status')
            ->and(indexColumns(STATUS, 'run_partition', 0))->toBe(['run_id', 'process_handler'])
            ->and(runIdShape())->toBe('char(32)|YES|NULL')
            ->and(engine(STATUS))->toBe('MEMORY')
            ->and(columns(QUEUE))->toBe('id,body,headers,queue_name,created_at,available_at,delivered_at')
            ->and(engine(QUEUE))->toBe('InnoDB');

        $db->exec("INSERT INTO " . STATUS . " (run_id, process_handler, status) VALUES ('" . str_repeat('a', 32) . "', 1, '7')");
        $upsert = $db->prepare('INSERT INTO ' . STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)');
        expect($upsert->execute([str_repeat('a', 32), 1, '9']))->toBeTrue()
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . STATUS)->fetchColumn())->toBe('1')
            ->and((string) $db->query('SELECT status FROM ' . STATUS)->fetchColumn())->toBe('9');

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_38();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . STATUS)->fetchColumn())->toBe('1', 'a rerun keeps the rows');
    });
});

test('fresh install shape needs no alter', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach ([STATUS, QUEUE] as $table) {
            database()->exec(freshInstall($sql, $table));
        }

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(columns(STATUS))->toBe('sock_int_value,run_id,process_handler,status')
            ->and(runIdShape())->toBe('char(32)|YES|NULL');
    });
});

test('the assignment step leaves a fresh install untouched', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        database()->exec(freshInstall($sql, WORK_LIST));
        $fresh = createStatement(WORK_LIST);

        upgrade_to_1_2_42();

        expect($GLOBALS['forward_schema_status'])->toBe([], 'a table already in its final shape needs no statement')
            ->and(createStatement(WORK_LIST))->toBe($fresh);
    });
});

test('the assignment step creates a missing table in its fresh install shape', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        database()->exec(freshInstall($sql, WORK_LIST));
        $fresh = createStatement(WORK_LIST);
        database()->exec('DROP TABLE ' . WORK_LIST);

        upgrade_to_1_2_42();

        expect($GLOBALS['forward_schema_status'])->toBe([DB_STATUS_SUCCESS])
            ->and(createStatement(WORK_LIST))->toBe($fresh);
    });
});

dataset('earlier assignment shapes', function (): iterable {
    // cacti.sql from 1.2.19 to 1.2.41, and the 1.2.38 upgrade.
    yield 'MEMORY' => ['CREATE TABLE ' . WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY'];
    // What poller_boost.php created at run time before 1.2.42.
    yield 'run-time InnoDB' => ['CREATE TABLE ' . WORK_LIST . ' (local_data_id int unsigned default "0", process_handler int unsigned default "0", PRIMARY KEY (local_data_id), INDEX process_handler(process_handler)) ENGINE=InnoDB'];
});

test('earlier assignment shapes migrate without losing one hundred thousand rows', function (string $create): void {
    isolated(function () use ($create): void {
        $db = database();
        $db->exec($create);
        $digit = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        expect($db->exec('INSERT INTO ' . WORK_LIST . ' (local_data_id, process_handler)
            SELECT d0.n + d1.n * 10 + d2.n * 100 + d3.n * 1000 + d4.n * 10000 + 1,
                IF(d0.n = 0, NULL, MOD(d0.n + d1.n * 10 + d2.n * 100 + d3.n * 1000 + d4.n * 10000, 16) + 1)
            FROM ' . $digit . ' d0 CROSS JOIN ' . $digit . ' d1 CROSS JOIN ' . $digit . ' d2
            CROSS JOIN ' . $digit . ' d3 CROSS JOIN ' . $digit . ' d4'))->not->toBeFalse();
        $before = assignmentDigest();
        expect($before)->toBe('100000|5000050000|10000');

        upgrade_to_1_2_42();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(engine(WORK_LIST))->toBe('InnoDB')
            ->and(indexColumns(WORK_LIST, 'PRIMARY', 0))->toBe(['process_handler', 'local_data_id'])
            ->and(indexColumns(WORK_LIST, 'process_handler', 1))->toBe([])
            ->and((string) $db->query("SELECT GROUP_CONCAT(IS_NULLABLE ORDER BY ORDINAL_POSITION SEPARATOR '|') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . WORK_LIST . "'")->fetchColumn())->toBe('NO|NO');
        // Every row is kept; a NULL partition becomes the column default 0.
        expect(assignmentDigest())->toBe('100000|5000050000|0')
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . WORK_LIST . ' WHERE process_handler = 0')->fetchColumn())->toBe('10000');

        // A rerun after success changes nothing.
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_42();
        expect($GLOBALS['forward_schema_status'])->toBe([])
            ->and(assignmentDigest())->toBe('100000|5000050000|0');

        $converted = createStatement(WORK_LIST);
        $db->exec('DROP TABLE ' . WORK_LIST);
        $db->exec(freshInstall((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'), WORK_LIST));
        expect($converted)->toBe(createStatement(WORK_LIST), 'an upgraded install matches a fresh one');
    });
})->with('earlier assignment shapes');

test('an unrecognised assignment shape stops the step without touching it', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (local_data_id, process_handler)) ENGINE=MEMORY');
        $db->exec('INSERT INTO ' . WORK_LIST . ' VALUES (7, 1), (7, 2)');
        $before = createStatement(WORK_LIST);

        expect(fn() => upgrade_to_1_2_42())->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toContain('poller_output_boost_local_data_ids')
                ->and($failure->getMessage())->toContain('rerun the upgrade');
        }, message: 'An unrecognised primary key must stop the upgrade.');

        expect($GLOBALS['forward_schema_status'])->toBe([])
            ->and(createStatement(WORK_LIST))->toBe($before)
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . WORK_LIST)->fetchColumn())->toBe('2');
    });
});

test('an extra index on the final key stops the step', function (): void {
    isolated(function (): void {
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $db->exec(freshInstall($sql, WORK_LIST));
        $db->exec('ALTER TABLE ' . WORK_LIST . ' ADD KEY local_data_id (local_data_id)');

        $this->expectException(RuntimeException::class);
        upgrade_to_1_2_42();
    });
});

test('a failed conversion keeps rows and a rerun completes it', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY');
        $db->exec('INSERT INTO ' . WORK_LIST . ' VALUES (7, 1), (8, NULL), (9, 2)');
        $before = createStatement(WORK_LIST);

        // Another session holds the table, so the upgrade cannot change it.
        $holder = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $holder->exec('LOCK TABLES ' . WORK_LIST . ' READ');
        $db->exec('SET SESSION lock_wait_timeout = 1');
        try {
            upgrade_to_1_2_42();
            $this->fail('A conversion that cannot run must stop the upgrade.');
        } catch (RuntimeException $failure) {
            expect($failure->getMessage())->toContain('Rerun the upgrade');
        } finally {
            $holder->exec('UNLOCK TABLES');
            $holder = null;
        }

        expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
            ->and(createStatement(WORK_LIST))->toBe($before)
            ->and(assignmentRows())->toBe('7:1,8:NULL,9:2');

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_42();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(engine(WORK_LIST))->toBe('InnoDB')
            ->and(assignmentRows())->toBe('7:1,8:0,9:2');
    });
});

dataset('failed assignment statements', function (): iterable {
    $memory = 'CREATE TABLE ' . WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY';

    // Rows are untouched before the partition UPDATE and keep 8:0 after it.
    yield 'existence check' => [$memory, 'SELECT COUNT(*) FROM information_schema.TABLES', 'could not be inspected', '7:1,8:NULL,9:2'];
    yield 'create' => ['', 'CREATE TABLE IF NOT EXISTS ' . WORK_LIST, 'could not be created', ''];
    yield 'shape read' => [$memory, "SELECT CONCAT_WS('|'", 'differs from its required InnoDB definition', '7:1,8:0,9:2'];
    yield 'primary key read' => [$memory, 'AND INDEX_NAME = ?', 'could not be inspected', '7:1,8:NULL,9:2'];
    yield 'conversion' => [$memory, 'ALTER TABLE ' . WORK_LIST, 'could not be converted to InnoDB', '7:1,8:0,9:2'];
});

// Each statement the assignment step depends on can fail. The step must
// stop with an operator message and leave the existing rows in place.
test('a failed assignment statement stops the step and keeps rows', function (string $create, string $failing, string $message, string $rows): void {
    isolated(function () use ($create, $failing, $message, $rows): void {
        $db = database();
        if ($create !== '') {
            $db->exec($create);
            $db->exec('INSERT INTO ' . WORK_LIST . ' VALUES (7, 1), (8, NULL), (9, 2)');
        }
        // The database refuses exactly one statement; every other one runs for real.
        $GLOBALS['forward_schema_pdo'] = new class ($db, $failing) {
            public function __construct(private PDO $db, private string $failing) {}

            public function prepare(string $sql): PDOStatement|false
            {
                return str_contains($sql, $this->failing) ? false : $this->db->prepare($sql);
            }

            public function query(string $sql): PDOStatement|false
            {
                return $this->db->query($sql);
            }
        };

        try {
            upgrade_to_1_2_42();
            $this->fail('A failed assignment statement must stop the upgrade.');
        } catch (RuntimeException $failure) {
            expect($failure->getMessage())->toContain($message)
                ->and($failure->getMessage())->toContain('erun the upgrade');
        } finally {
            $GLOBALS['forward_schema_pdo'] = $db;
        }

        if ($create === '') {
            expect((string) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . WORK_LIST . "'")->fetchColumn())->toBe('0');
        } else {
            expect(assignmentRows())->toBe($rows);
        }
    });
})->with('failed assignment statements');

test('an earlier attempts not null run id is made nullable', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id char(32) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value), UNIQUE KEY run_partition (run_id, process_handler)) ENGINE=MEMORY');

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(runIdShape())->toBe('char(32)|YES|NULL')
            ->and(indexColumns(STATUS, 'run_partition', 0))->toBe(['run_id', 'process_handler']);

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_38();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(runIdShape())->toBe('char(32)|YES|NULL');
    });
});

test('a run id of another type stops the step without touching it', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id varchar(64) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value), UNIQUE KEY run_partition (run_id, process_handler)) ENGINE=MEMORY');

        expect(fn() => upgrade_to_1_2_38())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain(STATUS . ' is missing or differs');
        }, message: 'The step accepted a run_id column it did not define.');
        expect(runIdShape())->toBe('varchar(64)|NO|');
    });
});

test('legacy child rows coexist and are not counted for a run', function (): void {
    isolated(function (): void {
        $db = database();
        upgrade_to_1_2_38();

        // A 1.2.37 child after a rollback writes only its status.
        $legacy = $db->prepare('INSERT INTO ' . STATUS . ' (status) VALUES (?)');
        expect($legacy->execute(['4']))->toBeTrue()
            ->and($legacy->execute(['6']))->toBeTrue()
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . STATUS . ' WHERE run_id IS NULL')->fetchColumn())->toBe('2');

        $current = str_repeat('a', 32);
        $insert = $db->prepare('INSERT INTO ' . STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?)');
        expect($insert->execute([$current, 1, '5']))->toBeTrue();

        expect(scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', $current))->toBe('1')
            ->and(scalar('SELECT SUM(status) FROM poller_output_boost_processes WHERE run_id = ?', $current))->toBe('5');
    });
});

test('a queue table of another shape stops the step without touching it', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . QUEUE . ' (id bigint NOT NULL PRIMARY KEY, body text NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->exec("INSERT INTO " . QUEUE . " VALUES (1, 'x')");

        expect(fn() => upgrade_to_1_2_38())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain(QUEUE . ' is missing or differs');
        }, message: 'The step accepted a table it did not define.');
        expect((string) $db->query('SELECT COUNT(*) FROM ' . QUEUE)->fetchColumn())->toBe('1');
    });
});

test('a queue table with another collation stops the step', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . QUEUE . ' (id bigint NOT NULL auto_increment, body longtext NOT NULL, headers longtext NOT NULL, queue_name varchar(190) NOT NULL, created_at datetime NOT NULL, available_at datetime NOT NULL, delivered_at datetime default NULL, PRIMARY KEY (id), KEY IDX_7CB5BDEEFB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id)) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci');

        expect(fn() => upgrade_to_1_2_38())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain(QUEUE . ' is missing or differs');
        }, message: 'The step accepted a queue table with another collation.');
    });
});

test('a retry after columns were added without the key truncates stale rows', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('CREATE TABLE ' . STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id char(32) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value)) ENGINE=MEMORY');
        $db->exec("INSERT INTO " . STATUS . " (status) VALUES ('1'), ('2')");

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(indexColumns(STATUS, 'run_partition', 0))->toBe(['run_id', 'process_handler'])
            ->and(runIdShape())->toBe('char(32)|YES|NULL')
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . STATUS)->fetchColumn())->toBe('0');
    });
});

test('master counts only the current run', function (): void {
    isolated(function (): void {
        $db = database();
        upgrade_to_1_2_38();
        $current = str_repeat('a', 32);
        $earlier = str_repeat('b', 32);
        $insert = $db->prepare('INSERT INTO ' . STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?)');
        foreach ([[$current, 1, '4'], [$current, 2, '6'], [$earlier, 1, '-1'], [$earlier, 2, '100'], [$earlier, 3, '100']] as $row) {
            expect($insert->execute($row))->toBeTrue();
        }

        // The statements poller_boost.php runs after the children finish.
        $failed = scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ? AND status < 0', $current);
        $updates = scalar('SELECT SUM(status) FROM poller_output_boost_processes WHERE run_id = ?', $current);
        $reported = scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', $current);

        expect($failed)->toBe('0')
            ->and($updates)->toBe('10')
            ->and($reported)->toBe('2')
            ->and(scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ? AND status < 0', $earlier))->toBe('1');
    });
});

test('upgrade creates the boost work list only when it is missing', function (): void {
    isolated(function (): void {
        // #1088: no earlier upgrade created this cacti.sql table, and the installer now requires it.
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($db->exec(freshInstall($sql, WORK_LIST)))->not->toBeFalse();
        $fresh = createStatement(WORK_LIST);
        expect($db->exec('DROP TABLE ' . WORK_LIST))->not->toBeFalse();

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(engine(WORK_LIST))->toBe('MEMORY', '1.2.38 creates the shape of its own release');
        upgrade_to_1_2_42();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(createStatement(WORK_LIST))->toBe($fresh, 'and 1.2.42 brings it to the fresh-install shape');

        // A table Boost already created, in its own shape and with rows, is kept as it is.
        expect($db->exec('DROP TABLE ' . WORK_LIST))->not->toBeFalse()
            ->and($db->exec('CREATE TABLE ' . WORK_LIST . ' (local_data_id int unsigned default 0, process_handler int unsigned default 0, PRIMARY KEY (local_data_id), INDEX process_handler(process_handler)) ENGINE=InnoDB'))->not->toBeFalse()
            ->and($db->exec('INSERT INTO ' . WORK_LIST . ' (local_data_id, process_handler) VALUES (7, 1)'))->not->toBeFalse();
        $existing = createStatement(WORK_LIST);
        $GLOBALS['forward_schema_status'] = [];

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(createStatement(WORK_LIST))->toBe($existing)
            ->and((string) $db->query('SELECT COUNT(*) FROM ' . WORK_LIST)->fetchColumn())->toBe('1');
    });
});

test('fresh install and upgrade create the same tables', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (upgrade_boost_queue_tables() as $table => $definition) {
            expect($definition['create'])->toStartWith('CREATE TABLE IF NOT EXISTS ' . $table . ' (')
                ->and(normalized($definition['create']))->toBe(normalized(freshInstall($sql, $table)), $table);
        }
        expect(normalized(upgrade_boost_assignment_table_definition()))->toBe(normalized(freshInstall($sql, WORK_LIST)));
    });
});

test('queue table matches the locked transport schema', function (): void {
    isolated(function (): void {
        $connection = new Connection(['table_name' => QUEUE], DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $add = new ReflectionMethod($connection, 'addTableToSchema');
        $statements = (new MariaDBPlatform())->getCreateTablesSQL($add->invoke($connection, new Schema())->getTables());
        expect($statements)->toHaveCount(1);

        $definition = upgrade_boost_queue_tables()[QUEUE]['create'];
        expect(columnDefinitions($statements[0]))->toHaveCount(7)
            ->and(columnDefinitions($definition))->toBe(columnDefinitions($statements[0]))
            ->and(indexOf($definition))->toBe(indexOf($statements[0]), 'the index name is derived from the table name and must match the transport');
    });
});

/** Row count, sum of ids and NULL partitions. */
function assignmentDigest(): string
{
    return (string) database()->query('SELECT CONCAT_WS(\'|\', COUNT(*), SUM(local_data_id), SUM(process_handler IS NULL)) FROM ' . WORK_LIST)->fetchColumn();
}

function assignmentRows(): string
{
    return (string) database()->query("SELECT GROUP_CONCAT(CONCAT(local_data_id, ':', IFNULL(process_handler, 'NULL')) ORDER BY local_data_id) FROM " . WORK_LIST)->fetchColumn();
}

function createStatement(string $table): string
{
    return (string) database()->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
}

function database(): PDO
{
    if (test()->db === null) {
        test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the 1.2.38 upgrade was not run.');
    }

    return test()->db;
}

function columns(string $table): string
{
    return (string) database()->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'")->fetchColumn();
}

/**
 * COLUMN_TYPE|IS_NULLABLE|COLUMN_DEFAULT of run_id. MariaDB reports a NULL
 * default as the text NULL and quotes a string default; MySQL returns SQL
 * NULL and the bare string, so both are reduced to the MySQL form.
 */
function runIdShape(): string
{
    $shape = (string) database()->query("SELECT CONCAT_WS('|', COLUMN_TYPE, IS_NULLABLE, IFNULL(COLUMN_DEFAULT, 'NULL')) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . STATUS . "' AND COLUMN_NAME = 'run_id'")->fetchColumn();

    return (string) preg_replace("/\\|'(.*)'$/", '|$1', $shape);
}

function scalar(string $sql, string $run): string
{
    $statement = database()->prepare($sql);
    $statement->execute([$run]);

    return (string) $statement->fetchColumn();
}

function engine(string $table): string
{
    return (string) database()->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'")->fetchColumn();
}

/** @return list<string> */
function indexColumns(string $table, string $index, int $nonUnique): array
{
    $rows = database()->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "' AND INDEX_NAME = '" . $index . "' AND NON_UNIQUE = " . $nonUnique . ' ORDER BY SEQ_IN_INDEX');

    return array_map('strval', $rows->fetchAll(PDO::FETCH_COLUMN));
}

function drop(): void
{
    foreach ([STATUS, QUEUE, WORK_LIST] as $table) {
        test()->db?->exec('DROP TABLE IF EXISTS ' . $table);
    }
}

function freshInstall(string $sql, string $table): string
{
    expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;\n]*;/ms', $sql, $found))->toBe(1, $table . ' must be created once in cacti.sql');

    return rtrim($found[0], ';');
}

function normalized(string $create): string
{
    return (string) preg_replace('/\s+/', ' ', str_replace(['CREATE TABLE IF NOT EXISTS ', '`'], ['CREATE TABLE ', ''], $create));
}

/** @return list<string> each column with its modifiers sorted and case folded */
function columnDefinitions(string $create): array
{
    preg_match_all('/(?:\(|,|^)\s*(id|body|headers|queue_name|created_at|available_at|delivered_at) ([^,]+?)(?=,\s*(?:[a-z_]+ [a-z]|PRIMARY|INDEX|KEY)|\s*\)\s*(?:ENGINE|$)|,\s*(?:INDEX|KEY|PRIMARY)|\n)/im', $create, $found, PREG_SET_ORDER);
    $columns = [];
    foreach ($found as $match) {
        $words = preg_split('/\s+/', strtolower(trim($match[2])), -1, PREG_SPLIT_NO_EMPTY);
        $type = array_shift($words);
        sort($words);
        $columns[] = strtolower($match[1]) . ' ' . $type . ' ' . implode(' ', $words);
    }

    return $columns;
}

function indexOf(string $create): string
{
    expect(preg_match('/(?:INDEX|KEY) (IDX_\w+) \(([^)]+)\)/', $create, $found))->toBe(1);

    return $found[1] . ' (' . $found[2] . ')';
}
