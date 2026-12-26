<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateInputEditorDatabase;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Kadupul\Graphing\Application\Port\GraphTemplateInputEditor;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateAccess;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateInputCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateInputEditor;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PDO;
use Psr\Log\NullLogger;

// The graph item input editor on MySQL or MariaDB with the shipped table
// definitions, in a schema of its own, with the real realm checks. A save
// must be one InnoDB transaction under the editor's row locks.

const TABLES = ['graph_templates', 'graph_template_input', 'graph_template_input_defs', 'graph_templates_item',
    'settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm',
    'data_template', 'data_template_rrd'];

beforeEach(function (): void {
    $this->administrator = null;
    $this->schema = '';
    $this->parameters = [];
    $this->afterTemplateLock = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->administrator = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'graph_input_' . bin2hex(random_bytes(8));
    $this->administrator->exec('CREATE DATABASE `' . $this->schema . '`');
    $this->administrator->exec('USE `' . $this->schema . '`');
    $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($schema)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`? \(.*?\n\) ENGINE=[^;]*;/s', $schema, $match))->toBe(1, $table);
        $this->administrator->exec($match[0]);
    }
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, strlen('mysql:')), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $this->parameters = ['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306), 'dbname' => $this->schema,
        'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'];
    $hook = function (): void {
        $callback = $this->afterTemplateLock;
        $this->afterTemplateLock = null;
        if ($callback !== null) {
            $callback();
        }
    };
    $this->database = DriverManager::getConnection($this->parameters, (new Configuration())->setMiddlewares([interleave($hook)]));
    $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    foreach ([
        "INSERT INTO settings (name, value) VALUES ('auth_method', '1'), ('guest_user', '0')",
        "INSERT INTO user_auth (id, username, password, enabled) VALUES (7, 'operator', '', 'on')",
        'INSERT INTO user_auth_realm (realm_id, user_id) VALUES (8, 7), (10, 7)',
        "INSERT INTO graph_templates (id, hash, name) VALUES (1, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'Traffic'), (2, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'Other')",
        // Template 1 owns items 11 to 13; template 2 owns item 21.
        "INSERT INTO graph_templates_item (id, hash, graph_template_id, local_graph_id, graph_type_id, consolidation_function_id, sequence, text_format) VALUES
                (11, '', 1, 0, 4, 1, 1, 'In'), (12, '', 1, 0, 9, 4, 2, 'Cur'), (13, '', 1, 0, 7, 3, 3, 'Max'), (21, '', 2, 0, 4, 1, 1, 'Foreign')",
        // Graph 100 was built from template 1.
        "INSERT INTO graph_templates_item (id, hash, local_graph_template_item_id, local_graph_id, graph_template_id, text_format) VALUES
                (1011, '', 11, 100, 1, 'Inbound'), (1012, '', 12, 100, 1, 'Old 12'), (1013, '', 13, 100, 1, 'Old 13')",
        "INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (5, '0123456789abcdef0123456789abcdef', 1, 'Legend', 'Text', 'text_format')",
        'INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (5, 11)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(7, 'operator'));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->editor = new DbalGraphTemplateInputEditor($this->database, new DbalGraphTemplateAccess($console, $this->database), $this->createStub(AuditTrail::class), $configuration, new NullLogger());
    $this->catalog = new DbalGraphTemplateInputCatalog($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->administrator !== null && $this->schema !== '') {
        $this->administrator->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

test('a save commits the input its items and the pushed values together', function (): void {
    expect($this->editor->save(7, 1, 5, 'Renamed', 'Desc', 'text_format', [11, 12], revision()))->toBe(5)
        ->and([$this->catalog->find(1, 5)?->name, $this->catalog->find(1, 5)?->itemIds])->toBe(['Renamed', [11, 12]])
        ->and(texts())->toBe(['Inbound', 'Inbound', 'Old 13']);
    $created = $this->editor->save(7, 1, null, str_repeat('é', 255), '', 'color_id', [13], null);
    expect($this->catalog->find(1, $created)?->itemIds)->toBe([13])
        ->and(preg_match('/\A[0-9a-f]{32}\z/', (string) $this->database->fetchOne('SELECT hash FROM graph_template_input WHERE id = ?', [$created])))->toBe(1);
    $this->editor->remove(7, 1, $created, $this->catalog->find(1, $created)->revision ?? '');
    expect($this->catalog->find(1, $created))->toBeNull()
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM graph_template_input_defs WHERE graph_template_input_id = ?', [$created]))->toBe(0);
});

test('a null value on the lowest member is pushed not replaced by a later members text', function (): void {
    // Graph 101: the lowest member (11) holds NULL, a later member (12) holds text.
    foreach ([
        'INSERT INTO graph_templates_item (id, hash, local_graph_template_item_id, local_graph_id, graph_template_id, text_format) VALUES
                (2011, \'\', 11, 101, 1, NULL), (2012, \'\', 12, 101, 1, \'Later text\'), (2013, \'\', 13, 101, 1, \'Old 13\')',
        'INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (5, 12)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->editor->save(7, 1, 5, 'Legend', 'Text', 'text_format', [11, 12, 13], revision());
    expect($this->database->fetchOne('SELECT text_format FROM graph_templates_item WHERE id = 2013'))->toBeNull()
        ->and($this->database->fetchOne('SELECT text_format FROM graph_templates_item WHERE id = 2012'))->toBe('Later text')
        ->and($this->database->fetchOne('SELECT text_format FROM graph_templates_item WHERE id = 1013'))->toBe('Inbound');
});

test('graphs are updated per distinct value across chunked lists', function (): void {
    // More graphs than one IN list holds, with two distinct values, one of them NULL.
    $this->database->executeStatement('INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (5, 12)');
    $id = 5000;
    for ($graph = 200; $graph < 1300; $graph++) {
        $text = $graph % 2 === 0 ? 'Even' : null;
        $this->database->executeStatement(
            'INSERT INTO graph_templates_item (id, hash, local_graph_template_item_id, local_graph_id, graph_template_id, text_format) VALUES (?, \'\', 11, ?, 1, ?), (?, \'\', 12, ?, 1, ?), (?, \'\', 13, ?, 1, \'Old\')',
            [$id, $graph, $text, $id + 1, $graph, 'Higher', $id + 2, $graph],
        );
        $id += 3;
    }
    $this->editor->save(7, 1, 5, 'Legend', 'Text', 'text_format', [11, 12, 13], revision());
    expect([
        ['Even', (int) $this->database->fetchOne("SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_template_item_id = 13 AND local_graph_id >= 200 AND text_format = 'Even'")],
        [null, (int) $this->database->fetchOne('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_template_item_id = 13 AND local_graph_id >= 200 AND text_format IS NULL')],
    ])->toBe([['Even', 550], [null, 550]])
        ->and(texts())->toBe(['Inbound', 'Old 12', 'Inbound']);
});

test('a failure partway through the rewrite rolls everything back', function (): void {
    // The input row is updated and values are pushed out before the
    // item set is deleted and reinserted; the reinsert then fails.
    $this->administrator?->exec("CREATE TRIGGER refuse_item_13 BEFORE INSERT ON graph_template_input_defs FOR EACH ROW
            BEGIN IF NEW.graph_template_item_id = 13 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END");
    $before = rows();
    expect(fn() => $this->editor->save(7, 1, 5, 'Renamed', 'Desc', 'text_format', [11, 12, 13], revision()))->toThrow(function (\Throwable $error): void {
        expect($error->getMessage())->toContain('refused');
    }, message: 'The refused item set was saved.');
    expect($this->database->isTransactionActive())->toBeFalse()
        ->and(rows())->toBe($before);
});

test('a foreign item is refused with nothing written', function (): void {
    $before = rows();
    foreach ([[11, 21], [1012], [11, 99]] as $items) {
        expect(fn() => $this->editor->save(7, 1, 5, 'Renamed', '', 'text_format', $items, revision()))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe(GraphTemplateInputEditor::RELATIONSHIP);
        }, message: 'A foreign item was accepted: ' . implode(',', $items));
        expect(rows())->toBe($before);
    }
});

test('a stale revision is refused with nothing written', function (): void {
    $revision = revision();
    $this->database->executeStatement("UPDATE graph_template_input SET name = 'Changed elsewhere' WHERE id = 5");
    $before = rows();
    foreach (['save', 'remove'] as $operation) {
        expect(fn() => $operation === 'save'
                ? $this->editor->save(7, 1, 5, 'Mine', '', 'text_format', [11, 12], $revision)
                : $this->editor->remove(7, 1, 5, $revision))->toThrow(function (\InvalidArgumentException $error): void {
                    expect($error->getMessage())->toBe(GraphTemplateInputEditor::STALE);
                }, message: 'A stale ' . $operation . ' was accepted.');
        expect(rows())->toBe($before);
    }
});

test('a change committed while the save runs is seen as stale', function (): void {
    // Another session renames the input after the save has opened its
    // transaction and taken its first lock. The save's locking read must
    // see that commit rather than its snapshot, so it refuses as stale
    // instead of overwriting the rename.
    $this->afterTemplateLock = function (): void {
        $other = DriverManager::getConnection($this->parameters);
        $other->executeStatement("UPDATE graph_template_input SET name = 'Renamed elsewhere' WHERE id = 5");
        $other->close();
    };
    expect(fn() => $this->editor->save(7, 1, 5, 'Mine', '', 'text_format', [11, 12], revision()))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(GraphTemplateInputEditor::STALE);
    }, message: 'A save overwrote a concurrent change.');
    expect($this->afterTemplateLock)->toBeNull('the concurrent change ran')
        ->and([$this->catalog->find(1, 5)?->name, $this->catalog->find(1, 5)?->itemIds])->toBe(['Renamed elsewhere', [11]]);
});

test('a save blocked by another writer gives up without writing', function (): void {
    $other = DriverManager::getConnection($this->parameters);
    $other->beginTransaction();
    $other->fetchOne('SELECT id FROM graph_template_input WHERE id = 5 FOR UPDATE');
    $before = rows();
    $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        $this->editor->save(7, 1, 5, 'Renamed', '', 'text_format', [11, 12], revision());
        $this->fail('The save did not wait for the input row lock.');
    } catch (\Throwable $error) {
        expect($error->getMessage())->toContain('Lock wait timeout');
    } finally {
        $other->rollBack();
        $other->close();
    }
    expect(rows())->toBe($before);
});

test('revoking the realm before the write refuses it', function (): void {
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 7 AND realm_id = 8');
    $before = rows();
    $this->expectException(GraphTemplateAccessDenied::class);
    try {
        $this->editor->save(7, 1, 5, 'Renamed', '', 'text_format', [11], revision());
    } finally {
        expect(rows())->toBe($before);
    }
});

function interleave(\Closure $hook): Middleware
{
    return new class ($hook) implements Middleware {
        public function __construct(private \Closure $hook) {}

        public function wrap(Driver $driver): Driver
        {
            return new class ($driver, $this->hook) extends AbstractDriverMiddleware {
                public function __construct(Driver $driver, private \Closure $hook)
                {
                    parent::__construct($driver);
                }

                public function connect(#[\SensitiveParameter] array $params): DriverConnection
                {
                    return new class (parent::connect($params), $this->hook) extends AbstractConnectionMiddleware {
                        public function __construct(DriverConnection $connection, private \Closure $hook)
                        {
                            parent::__construct($connection);
                        }

                        public function prepare(string $sql): Statement
                        {
                            $statement = parent::prepare($sql);
                            if (!str_starts_with($sql, 'SELECT id FROM graph_templates WHERE id = ?')) {
                                return $statement;
                            }
                            return new class ($statement, $this->hook) extends AbstractStatementMiddleware {
                                public function __construct(Statement $statement, private \Closure $hook)
                                {
                                    parent::__construct($statement);
                                }

                                public function execute(): Result
                                {
                                    $result = parent::execute();
                                    ($this->hook)();
                                    return $result;
                                }
                            };
                        }
                    };
                }
            };
        }
    };
}

test('the data sources offered are the templates own and the one the item already has', function (): void {
    $this->database->executeStatement("INSERT INTO data_template (id, name) VALUES (1, 'Traffic'), (2, 'Errors'), (3, 'Traffic')");
    // Items 73 and 74 belong to a Data Source made from template 1, not to the template.
    $this->database->executeStatement("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES
            (70, 0, 1, 'traffic_out'), (71, 0, 1, 'traffic_in'), (72, 0, 2, 'errors'), (73, 9, 1, 'traffic_in'), (74, 9, 1, 'traffic_out'), (69, 0, 3, 'traffic_in')");
    $own = [['id' => 71, 'template' => 'Traffic', 'source' => 'traffic_in'], ['id' => 70, 'template' => 'Traffic', 'source' => 'traffic_out']];
    expect($this->catalog->dataSources(1, 0))->toBe($own)
        ->and($this->catalog->dataSources(1, 70))->toBe($own)
        ->and($this->catalog->dataSources(1, 73))->toBe($own)
        ->and($this->catalog->dataSources(1, 72))->toBe([['id' => 72, 'template' => 'Errors', 'source' => 'errors'], ...$own])
        ->and($this->catalog->dataSources(1, 69))->toBe([['id' => 69, 'template' => 'Traffic', 'source' => 'traffic_in'], ...$own])
        ->and($this->catalog->dataSources(9, 0))->toBe([]);
    // A list that cannot be read is not an empty one.
    $this->database->executeStatement('DROP TABLE data_template');
    $this->expectException(TableNotFoundException::class);
    $this->catalog->dataSources(1, 0);
});

function revision(): string
{
    $input = test()->catalog->find(1, 5);
    expect($input)->not->toBeNull();
    return $input->revision;
}

/** @return list<string> */
function texts(): array
{
    return array_map(strval(...), test()->database->fetchFirstColumn('SELECT text_format FROM graph_templates_item WHERE local_graph_id = 100 ORDER BY local_graph_template_item_id'));
}

/** @return array<string, list<array<string, mixed>>> */
function rows(): array
{
    $rows = [];
    foreach (['graph_template_input', 'graph_template_input_defs', 'graph_templates_item'] as $table) {
        $rows[$table] = test()->database->fetchAllAssociative("SELECT * FROM $table ORDER BY 1, 2");
    }
    return $rows;
}
