<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;

/**
 * The 1.2.38 step: run-scoped Boost partition status and the Messenger
 * transport table; and the 1.2.42 step: the durable, partition-keyed Boost
 * assignment table. The database tests need KADUPUL_TEST_MYSQL_DSN.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BoostSchemaUpgradeTest extends TestCase
{
    private const string QUEUE = 'kadupul_messenger_messages';
    private const string STATUS = 'poller_output_boost_processes';
    private const string WORK_LIST = 'poller_output_boost_local_data_ids';

    private ?PDO $db = null;

    protected function setUp(): void
    {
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
        $this->drop();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->drop();
        }
    }

    public function testUpgradeAddsRunScopedStatusAndQueueTable(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, status varchar(255) default NULL, PRIMARY KEY (sock_int_value)) ENGINE=MEMORY');
        $db->exec("INSERT INTO " . self::STATUS . " (status) VALUES ('5')");

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('sock_int_value,run_id,process_handler,status', $this->columns(self::STATUS));
        self::assertSame(['run_id', 'process_handler'], $this->indexColumns(self::STATUS, 'run_partition', 0));
        self::assertSame('char(32)|YES|NULL', $this->runIdShape());
        self::assertSame('MEMORY', $this->engine(self::STATUS));
        self::assertSame('id,body,headers,queue_name,created_at,available_at,delivered_at', $this->columns(self::QUEUE));
        self::assertSame('InnoDB', $this->engine(self::QUEUE));

        $db->exec("INSERT INTO " . self::STATUS . " (run_id, process_handler, status) VALUES ('" . str_repeat('a', 32) . "', 1, '7')");
        $upsert = $db->prepare('INSERT INTO ' . self::STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)');
        self::assertTrue($upsert->execute([str_repeat('a', 32), 1, '9']));
        self::assertSame('1', (string) $db->query('SELECT COUNT(*) FROM ' . self::STATUS)->fetchColumn());
        self::assertSame('9', (string) $db->query('SELECT status FROM ' . self::STATUS)->fetchColumn());

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_38();
        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('1', (string) $db->query('SELECT COUNT(*) FROM ' . self::STATUS)->fetchColumn(), 'a rerun keeps the rows');
    }

    public function testFreshInstallShapeNeedsNoAlter(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach ([self::STATUS, self::QUEUE] as $table) {
            $this->database()->exec(self::freshInstall($sql, $table));
        }

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('sock_int_value,run_id,process_handler,status', $this->columns(self::STATUS));
        self::assertSame('char(32)|YES|NULL', $this->runIdShape());
    }

    public function testTheAssignmentStepLeavesAFreshInstallUntouched(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $this->database()->exec(self::freshInstall($sql, self::WORK_LIST));
        $fresh = $this->createStatement(self::WORK_LIST);

        upgrade_to_1_2_42();

        self::assertSame([], $GLOBALS['forward_schema_status'], 'a table already in its final shape needs no statement');
        self::assertSame($fresh, $this->createStatement(self::WORK_LIST));
    }

    public function testTheAssignmentStepCreatesAMissingTableInItsFreshInstallShape(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $this->database()->exec(self::freshInstall($sql, self::WORK_LIST));
        $fresh = $this->createStatement(self::WORK_LIST);
        $this->database()->exec('DROP TABLE ' . self::WORK_LIST);

        upgrade_to_1_2_42();

        self::assertSame([DB_STATUS_SUCCESS], $GLOBALS['forward_schema_status']);
        self::assertSame($fresh, $this->createStatement(self::WORK_LIST));
    }

    /** @return iterable<string, array{string}> */
    public static function earlierAssignmentShapes(): iterable
    {
        // cacti.sql from 1.2.19 to 1.2.41, and the 1.2.38 upgrade.
        yield 'MEMORY' => ['CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY'];
        // What poller_boost.php created at run time before 1.2.42.
        yield 'run-time InnoDB' => ['CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int unsigned default "0", process_handler int unsigned default "0", PRIMARY KEY (local_data_id), INDEX process_handler(process_handler)) ENGINE=InnoDB'];
    }

    #[DataProvider('earlierAssignmentShapes')]
    public function testEarlierAssignmentShapesMigrateWithoutLosingOneHundredThousandRows(string $create): void
    {
        $db = $this->database();
        $db->exec($create);
        $digit = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        self::assertNotFalse($db->exec('INSERT INTO ' . self::WORK_LIST . ' (local_data_id, process_handler)
            SELECT d0.n + d1.n * 10 + d2.n * 100 + d3.n * 1000 + d4.n * 10000 + 1,
                IF(d0.n = 0, NULL, MOD(d0.n + d1.n * 10 + d2.n * 100 + d3.n * 1000 + d4.n * 10000, 16) + 1)
            FROM ' . $digit . ' d0 CROSS JOIN ' . $digit . ' d1 CROSS JOIN ' . $digit . ' d2
            CROSS JOIN ' . $digit . ' d3 CROSS JOIN ' . $digit . ' d4'));
        $before = $this->assignmentDigest();
        self::assertSame('100000|5000050000|10000', $before);

        upgrade_to_1_2_42();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('InnoDB', $this->engine(self::WORK_LIST));
        self::assertSame(['process_handler', 'local_data_id'], $this->indexColumns(self::WORK_LIST, 'PRIMARY', 0));
        self::assertSame([], $this->indexColumns(self::WORK_LIST, 'process_handler', 1));
        self::assertSame('NO|NO', (string) $db->query("SELECT GROUP_CONCAT(IS_NULLABLE ORDER BY ORDINAL_POSITION SEPARATOR '|') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::WORK_LIST . "'")->fetchColumn());
        // Every row is kept; a NULL partition becomes the column default 0.
        self::assertSame('100000|5000050000|0', $this->assignmentDigest());
        self::assertSame('10000', (string) $db->query('SELECT COUNT(*) FROM ' . self::WORK_LIST . ' WHERE process_handler = 0')->fetchColumn());

        // A rerun after success changes nothing.
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_42();
        self::assertSame([], $GLOBALS['forward_schema_status']);
        self::assertSame('100000|5000050000|0', $this->assignmentDigest());

        $converted = $this->createStatement(self::WORK_LIST);
        $db->exec('DROP TABLE ' . self::WORK_LIST);
        $db->exec(self::freshInstall((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'), self::WORK_LIST));
        self::assertSame($this->createStatement(self::WORK_LIST), $converted, 'an upgraded install matches a fresh one');
    }

    public function testAnUnrecognisedAssignmentShapeStopsTheStepWithoutTouchingIt(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (local_data_id, process_handler)) ENGINE=MEMORY');
        $db->exec('INSERT INTO ' . self::WORK_LIST . ' VALUES (7, 1), (7, 2)');
        $before = $this->createStatement(self::WORK_LIST);

        try {
            upgrade_to_1_2_42();
            self::fail('An unrecognised primary key must stop the upgrade.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('poller_output_boost_local_data_ids', $failure->getMessage());
            self::assertStringContainsString('rerun the upgrade', $failure->getMessage());
        }

        self::assertSame([], $GLOBALS['forward_schema_status']);
        self::assertSame($before, $this->createStatement(self::WORK_LIST));
        self::assertSame('2', (string) $db->query('SELECT COUNT(*) FROM ' . self::WORK_LIST)->fetchColumn());
    }

    public function testAnExtraIndexOnTheFinalKeyStopsTheStep(): void
    {
        $db = $this->database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $db->exec(self::freshInstall($sql, self::WORK_LIST));
        $db->exec('ALTER TABLE ' . self::WORK_LIST . ' ADD KEY local_data_id (local_data_id)');

        $this->expectException(RuntimeException::class);
        upgrade_to_1_2_42();
    }

    public function testAFailedConversionKeepsRowsAndARerunCompletesIt(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY');
        $db->exec('INSERT INTO ' . self::WORK_LIST . ' VALUES (7, 1), (8, NULL), (9, 2)');
        $before = $this->createStatement(self::WORK_LIST);

        // Another session holds the table, so the upgrade cannot change it.
        $holder = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $holder->exec('LOCK TABLES ' . self::WORK_LIST . ' READ');
        $db->exec('SET SESSION lock_wait_timeout = 1');
        try {
            upgrade_to_1_2_42();
            self::fail('A conversion that cannot run must stop the upgrade.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Rerun the upgrade', $failure->getMessage());
        } finally {
            $holder->exec('UNLOCK TABLES');
            $holder = null;
        }

        self::assertContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame($before, $this->createStatement(self::WORK_LIST));
        self::assertSame('7:1,8:NULL,9:2', $this->assignmentRows());

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_42();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('InnoDB', $this->engine(self::WORK_LIST));
        self::assertSame('7:1,8:0,9:2', $this->assignmentRows());
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function failedAssignmentStatements(): iterable
    {
        $memory = 'CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int(10) unsigned NOT NULL DEFAULT 0, process_handler int(10) unsigned DEFAULT 0, PRIMARY KEY (local_data_id), KEY process_handler (process_handler)) ENGINE=MEMORY';

        // Rows are untouched before the partition UPDATE and keep 8:0 after it.
        yield 'existence check' => [$memory, 'SELECT COUNT(*) FROM information_schema.TABLES', 'could not be inspected', '7:1,8:NULL,9:2'];
        yield 'create' => ['', 'CREATE TABLE IF NOT EXISTS ' . self::WORK_LIST, 'could not be created', ''];
        yield 'shape read' => [$memory, "SELECT CONCAT_WS('|'", 'differs from its required InnoDB definition', '7:1,8:0,9:2'];
        yield 'primary key read' => [$memory, 'AND INDEX_NAME = ?', 'could not be inspected', '7:1,8:NULL,9:2'];
        yield 'conversion' => [$memory, 'ALTER TABLE ' . self::WORK_LIST, 'could not be converted to InnoDB', '7:1,8:0,9:2'];
    }

    /**
     * Each statement the assignment step depends on can fail. The step must
     * stop with an operator message and leave the existing rows in place.
     */
    #[DataProvider('failedAssignmentStatements')]
    public function testAFailedAssignmentStatementStopsTheStepAndKeepsRows(string $create, string $failing, string $message, string $rows): void
    {
        $db = $this->database();
        if ($create !== '') {
            $db->exec($create);
            $db->exec('INSERT INTO ' . self::WORK_LIST . ' VALUES (7, 1), (8, NULL), (9, 2)');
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
            self::fail('A failed assignment statement must stop the upgrade.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString($message, $failure->getMessage());
            self::assertStringContainsString('erun the upgrade', $failure->getMessage());
        } finally {
            $GLOBALS['forward_schema_pdo'] = $db;
        }

        if ($create === '') {
            self::assertSame('0', (string) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::WORK_LIST . "'")->fetchColumn());
        } else {
            self::assertSame($rows, $this->assignmentRows());
        }
    }

    public function testAnEarlierAttemptsNotNullRunIdIsMadeNullable(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id char(32) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value), UNIQUE KEY run_partition (run_id, process_handler)) ENGINE=MEMORY');

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('char(32)|YES|NULL', $this->runIdShape());
        self::assertSame(['run_id', 'process_handler'], $this->indexColumns(self::STATUS, 'run_partition', 0));

        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_38();
        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('char(32)|YES|NULL', $this->runIdShape());
    }

    public function testARunIdOfAnotherTypeStopsTheStepWithoutTouchingIt(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id varchar(64) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value), UNIQUE KEY run_partition (run_id, process_handler)) ENGINE=MEMORY');

        try {
            upgrade_to_1_2_38();
            self::fail('The step accepted a run_id column it did not define.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(self::STATUS . ' is missing or differs', $e->getMessage());
        }
        self::assertSame('varchar(64)|NO|', $this->runIdShape());
    }

    public function testLegacyChildRowsCoexistAndAreNotCountedForARun(): void
    {
        $db = $this->database();
        upgrade_to_1_2_38();

        // A 1.2.37 child after a rollback writes only its status.
        $legacy = $db->prepare('INSERT INTO ' . self::STATUS . ' (status) VALUES (?)');
        self::assertTrue($legacy->execute(['4']));
        self::assertTrue($legacy->execute(['6']));
        self::assertSame('2', (string) $db->query('SELECT COUNT(*) FROM ' . self::STATUS . ' WHERE run_id IS NULL')->fetchColumn());

        $current = str_repeat('a', 32);
        $insert = $db->prepare('INSERT INTO ' . self::STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?)');
        self::assertTrue($insert->execute([$current, 1, '5']));

        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', $current));
        self::assertSame('5', $this->scalar('SELECT SUM(status) FROM poller_output_boost_processes WHERE run_id = ?', $current));
    }

    public function testAQueueTableOfAnotherShapeStopsTheStepWithoutTouchingIt(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::QUEUE . ' (id bigint NOT NULL PRIMARY KEY, body text NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->exec("INSERT INTO " . self::QUEUE . " VALUES (1, 'x')");

        try {
            upgrade_to_1_2_38();
            self::fail('The step accepted a table it did not define.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(self::QUEUE . ' is missing or differs', $e->getMessage());
        }
        self::assertSame('1', (string) $db->query('SELECT COUNT(*) FROM ' . self::QUEUE)->fetchColumn());
    }

    public function testAQueueTableWithAnotherCollationStopsTheStep(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::QUEUE . ' (id bigint NOT NULL auto_increment, body longtext NOT NULL, headers longtext NOT NULL, queue_name varchar(190) NOT NULL, created_at datetime NOT NULL, available_at datetime NOT NULL, delivered_at datetime default NULL, PRIMARY KEY (id), KEY IDX_7CB5BDEEFB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id)) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci');

        try {
            upgrade_to_1_2_38();
            self::fail('The step accepted a queue table with another collation.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(self::QUEUE . ' is missing or differs', $e->getMessage());
        }
    }

    public function testARetryAfterColumnsWereAddedWithoutTheKeyTruncatesStaleRows(): void
    {
        $db = $this->database();
        $db->exec('CREATE TABLE ' . self::STATUS . ' (sock_int_value bigint(20) unsigned NOT NULL auto_increment, run_id char(32) NOT NULL default \'\', process_handler int(10) unsigned NOT NULL default 0, status varchar(255) default NULL, PRIMARY KEY (sock_int_value)) ENGINE=MEMORY');
        $db->exec("INSERT INTO " . self::STATUS . " (status) VALUES ('1'), ('2')");

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame(['run_id', 'process_handler'], $this->indexColumns(self::STATUS, 'run_partition', 0));
        self::assertSame('char(32)|YES|NULL', $this->runIdShape());
        self::assertSame('0', (string) $db->query('SELECT COUNT(*) FROM ' . self::STATUS)->fetchColumn());
    }

    public function testMasterCountsOnlyTheCurrentRun(): void
    {
        $db = $this->database();
        upgrade_to_1_2_38();
        $current = str_repeat('a', 32);
        $earlier = str_repeat('b', 32);
        $insert = $db->prepare('INSERT INTO ' . self::STATUS . ' (run_id, process_handler, status) VALUES (?, ?, ?)');
        foreach ([[$current, 1, '4'], [$current, 2, '6'], [$earlier, 1, '-1'], [$earlier, 2, '100'], [$earlier, 3, '100']] as $row) {
            self::assertTrue($insert->execute($row));
        }

        // The statements poller_boost.php runs after the children finish.
        $failed = $this->scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ? AND status < 0', $current);
        $updates = $this->scalar('SELECT SUM(status) FROM poller_output_boost_processes WHERE run_id = ?', $current);
        $reported = $this->scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', $current);

        self::assertSame('0', $failed);
        self::assertSame('10', $updates);
        self::assertSame('2', $reported);
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ? AND status < 0', $earlier));
    }

    public function testUpgradeCreatesTheBoostWorkListOnlyWhenItIsMissing(): void
    {
        // #1088: no earlier upgrade created this cacti.sql table, and the installer now requires it.
        $db = $this->database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertNotFalse($db->exec(self::freshInstall($sql, self::WORK_LIST)));
        $fresh = $this->createStatement(self::WORK_LIST);
        self::assertNotFalse($db->exec('DROP TABLE ' . self::WORK_LIST));

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame('MEMORY', $this->engine(self::WORK_LIST), '1.2.38 creates the shape of its own release');
        upgrade_to_1_2_42();
        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame($fresh, $this->createStatement(self::WORK_LIST), 'and 1.2.42 brings it to the fresh-install shape');

        // A table Boost already created, in its own shape and with rows, is kept as it is.
        self::assertNotFalse($db->exec('DROP TABLE ' . self::WORK_LIST));
        self::assertNotFalse($db->exec('CREATE TABLE ' . self::WORK_LIST . ' (local_data_id int unsigned default 0, process_handler int unsigned default 0, PRIMARY KEY (local_data_id), INDEX process_handler(process_handler)) ENGINE=InnoDB'));
        self::assertNotFalse($db->exec('INSERT INTO ' . self::WORK_LIST . ' (local_data_id, process_handler) VALUES (7, 1)'));
        $existing = $this->createStatement(self::WORK_LIST);
        $GLOBALS['forward_schema_status'] = [];

        upgrade_to_1_2_38();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame($existing, $this->createStatement(self::WORK_LIST));
        self::assertSame('1', (string) $db->query('SELECT COUNT(*) FROM ' . self::WORK_LIST)->fetchColumn());
    }

    public function testFreshInstallAndUpgradeCreateTheSameTables(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (upgrade_boost_queue_tables() as $table => $definition) {
            self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS ' . $table . ' (', $definition['create']);
            self::assertSame(self::normalized(self::freshInstall($sql, $table)), self::normalized($definition['create']), $table);
        }
        self::assertSame(self::normalized(self::freshInstall($sql, self::WORK_LIST)), self::normalized(upgrade_boost_assignment_table_definition()));
    }

    public function testQueueTableMatchesTheLockedTransportSchema(): void
    {
        $connection = new Connection(['table_name' => self::QUEUE], DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $add = new ReflectionMethod($connection, 'addTableToSchema');
        $statements = (new MariaDBPlatform())->getCreateTablesSQL($add->invoke($connection, new Schema())->getTables());
        self::assertCount(1, $statements);

        $definition = upgrade_boost_queue_tables()[self::QUEUE]['create'];
        self::assertCount(7, self::columnDefinitions($statements[0]));
        self::assertSame(self::columnDefinitions($statements[0]), self::columnDefinitions($definition));
        self::assertSame(self::indexOf($statements[0]), self::indexOf($definition), 'the index name is derived from the table name and must match the transport');
    }

    /** Row count, sum of ids and NULL partitions. */
    private function assignmentDigest(): string
    {
        return (string) $this->database()->query('SELECT CONCAT_WS(\'|\', COUNT(*), SUM(local_data_id), SUM(process_handler IS NULL)) FROM ' . self::WORK_LIST)->fetchColumn();
    }

    private function assignmentRows(): string
    {
        return (string) $this->database()->query("SELECT GROUP_CONCAT(CONCAT(local_data_id, ':', IFNULL(process_handler, 'NULL')) ORDER BY local_data_id) FROM " . self::WORK_LIST)->fetchColumn();
    }

    private function createStatement(string $table): string
    {
        return (string) $this->database()->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
    }

    private function database(): PDO
    {
        if ($this->db === null) {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the 1.2.38 upgrade was not run.');
        }

        return $this->db;
    }

    private function columns(string $table): string
    {
        return (string) $this->database()->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'")->fetchColumn();
    }

    /**
     * COLUMN_TYPE|IS_NULLABLE|COLUMN_DEFAULT of run_id. MariaDB reports a NULL
     * default as the text NULL and quotes a string default; MySQL returns SQL
     * NULL and the bare string, so both are reduced to the MySQL form.
     */
    private function runIdShape(): string
    {
        $shape = (string) $this->database()->query("SELECT CONCAT_WS('|', COLUMN_TYPE, IS_NULLABLE, IFNULL(COLUMN_DEFAULT, 'NULL')) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::STATUS . "' AND COLUMN_NAME = 'run_id'")->fetchColumn();

        return (string) preg_replace("/\\|'(.*)'$/", '|$1', $shape);
    }

    private function scalar(string $sql, string $run): string
    {
        $statement = $this->database()->prepare($sql);
        $statement->execute([$run]);

        return (string) $statement->fetchColumn();
    }

    private function engine(string $table): string
    {
        return (string) $this->database()->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'")->fetchColumn();
    }

    /** @return list<string> */
    private function indexColumns(string $table, string $index, int $nonUnique): array
    {
        $rows = $this->database()->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "' AND INDEX_NAME = '" . $index . "' AND NON_UNIQUE = " . $nonUnique . ' ORDER BY SEQ_IN_INDEX');

        return array_map('strval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    private function drop(): void
    {
        foreach ([self::STATUS, self::QUEUE, self::WORK_LIST] as $table) {
            $this->db?->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private static function freshInstall(string $sql, string $table): string
    {
        self::assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;\n]*;/ms', $sql, $found), $table . ' must be created once in cacti.sql');

        return rtrim($found[0], ';');
    }

    private static function normalized(string $create): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(['CREATE TABLE IF NOT EXISTS ', '`'], ['CREATE TABLE ', ''], $create));
    }

    /** @return list<string> each column with its modifiers sorted and case folded */
    private static function columnDefinitions(string $create): array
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

    private static function indexOf(string $create): string
    {
        self::assertSame(1, preg_match('/(?:INDEX|KEY) (IDX_\w+) \(([^)]+)\)/', $create, $found));

        return $found[1] . ' (' . $found[2] . ')';
    }
}
