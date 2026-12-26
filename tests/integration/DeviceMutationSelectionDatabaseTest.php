<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\DeviceMutationSelectionDatabase;

use Closure;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceMutationSelection;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

// Run production selection SQL against isolated copies of the install schema.

const TABLES = ['settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'user_auth_perms', 'user_auth_group_perms', 'host', 'graph_local', 'sites', 'poller'];

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    $this->prefix = 'selection_' . bin2hex(random_bytes(8)) . '_';
    $this->database = connect();
    $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    foreach (TABLES as $table) {
        if (!preg_match('/CREATE TABLE `?' . preg_quote($table, '/') . '`? \(.*?;\n/s', $schema, $match)) {
            throw new RuntimeException('Missing install table: ' . $table);
        }
        $this->database->exec(sql($match[0]));
    }
    foreach ([
        "INSERT INTO settings (name, value) VALUES ('auth_method','1'),('guest_user','0'),('graph_auth_method','1')",
        "INSERT INTO user_auth (id, username, enabled, locked, policy_graphs, policy_hosts, policy_graph_templates) VALUES (7,'selection-operator','on','',1,1,1)",
        'INSERT INTO user_auth_realm (user_id, realm_id) VALUES (7,8),(7,3)',
        "INSERT INTO host (id, description, hostname, site_id, poller_id, deleted) VALUES (11,'selection-device','127.0.0.1',0,1,'')",
        "INSERT INTO sites (id, name) VALUES (7,'earlier destination'),(9,'new destination')",
        "INSERT INTO poller (id, name, disabled) VALUES (1,'primary',''),(3,'enabled destination',''),(5,'disabled destination','on')",
    ] as $sql) {
        $this->database->exec(sql($sql));
    }
    $this->database->beginTransaction();
});

afterEach(function (): void {
    if (!isset($this->database)) {
        return;
    }
    if ($this->database->inTransaction()) {
        $this->database->rollBack();
    }
    foreach (array_reverse(TABLES) as $table) {
        $this->database->exec('DROP TABLE IF EXISTS ' . $this->prefix . $table);
    }
});

test('site zero selection locks new destinations once in numeric order', function (): void {
    $locked = lock([9, 7, 9]);
    expect(array_keys($locked['site_locks']))->toBe([7, 9])
        ->and((int) $locked['site_locks'][9][0]['id'])->toBe(9)
        ->and((int) $locked['rows'][0]['site_id'])->toBe(0);
});

test('no sites and explicit unassignment return an empty lock map', function (): void {
    expect(lock()['site_locks'])->toBe([])
        ->and(lock([0])['site_locks'])->toBe([]);
});

test('destination collectors include their enabled state in numeric order', function (): void {
    $locked = lock([], [3, 1, 3]);
    expect(array_keys($locked['poller_locks']))->toBe([1, 3])
        ->and($locked['poller_locks'][3][0]['disabled'])->toBe('')
        ->and($locked['pollers'])->toBe([1, 3]);
});

test('missing destination site remains unavailable to the worker', function (): void {
    expect(lock([99])['site_locks'][99])->toBe([]);
});

test('disabled or missing destination collector stops the selection', function (): void {
    foreach ([5, 99] as $pollerId) {
        expect(fn() => (new DeviceMutationSelection())->lock($this->database, 7, [11], static function (string $status): void {}, [], [$pollerId]))->toThrow(function (RuntimeException $error): void {
            expect($error->getMessage())->toBe('Assignment collector unavailable');
        }, message: 'Collector ' . $pollerId . ' was accepted as an assignment destination');
    }
});

test('disabled or missing cleanup collector stops the selection', function (): void {
    foreach ([5, 99] as $pollerId) {
        expect(fn() => (new DeviceMutationSelection())->lock($this->database, 7, [11], static function (string $status): void {}, [], [], [$pollerId]))->toThrow(function (RuntimeException $error): void {
            expect($error->getMessage())->toBe('Pending cleanup collector unavailable');
        }, message: 'Collector ' . $pollerId . ' was accepted as a cleanup collector');
    }
});

test('concurrent destination changes wait until the owning transaction ends', function (): void {
    lock([9], [3]);
    $other = connect();
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    foreach (['UPDATE sites SET name=\'changed\' WHERE id=9', 'UPDATE poller SET disabled=\'on\' WHERE id=3'] as $sql) {
        expect(fn() => $other->exec(sql($sql)))->toThrow(function (PDOException $error): void {
            expect((int) $error->errorInfo[1])->toBe(1205);
        }, message: 'Destination changed while the assignment transaction owned its lock');
    }
    $this->database->rollBack();
    expect($other->exec(sql("UPDATE sites SET name='changed' WHERE id=9")))->toBe(1)
        ->and($other->exec(sql("UPDATE poller SET disabled='on' WHERE id=3")))->toBe(1);
});

/** @return array<string, mixed> */
function lock(array $sites = [], array $pollers = []): array
{
    $status = null;
    $locked = (new DeviceMutationSelection())->lock(test()->database, 7, [11], static function (string $next) use (&$status): void {
        $status = $next;
    }, $sites, $pollers);
    expect($status)->toBeNull()
        ->and(test()->database->inTransaction())->toBeTrue();
    return $locked;
}

function sql(string $sql): string
{
    return preg_replace_callback('/\b(' . implode('|', TABLES) . ')\b/', fn(array $match): string => test()->prefix . $match[1], $sql);
}

function connect(): PDO
{
    $rewrite = sql(...);
    return new class (getenv('KADUPUL_TEST_MYSQL_DSN'), getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', $rewrite) extends PDO {
        public function __construct(string $dsn, string $user, string $password, private Closure $rewrite)
        {
            parent::__construct($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
            $this->exec("SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION'");
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(($this->rewrite)($query), $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            return $fetchMode === null ? parent::query(($this->rewrite)($query)) : parent::query(($this->rewrite)($query), $fetchMode, ...$fetchModeArgs);
        }
    };
}
