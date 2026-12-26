<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityRelationshipsNative;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Infrastructure\Persistence\DbalAdministrationListAccess;
use Psr\Log\AbstractLogger;

// Each case owns a schema and executes the shipped MySQL table definitions.

beforeEach(function (): void {
    $this->admin = null;
    $this->database = null;
    $this->schema = null;
    $this->statements = [];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native administration catalog verification.');
    }
    $this->admin = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'), getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'kadupul_relationship_test_' . bin2hex(random_bytes(8));
    $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
    $params = ['driver' => 'pdo_mysql', 'user' => getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'), 'password' => getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '')];
    foreach (explode(';', substr($dsn, 6)) as $part) {
        if (str_contains($part, '=')) {
            [$key, $value] = explode('=', $part, 2);
            if (in_array($key, ['host', 'port', 'unix_socket'], true)) {
                $params[$key] = $value;
            }
        }
    }
    $params['dbname'] = $this->schema;
    $params['charset'] = 'utf8mb4';
    $configuration = new Configuration();
    $logger = new class (fn(string $sql) => $this->statements[] = $sql) extends AbstractLogger {
        public function __construct(private \Closure $record) {}
        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if (isset($context['sql'])) {
                ($this->record)($context['sql']);
            }
        }
    };
    $configuration->setMiddlewares([new Middleware($logger)]);
    $this->database = DriverManager::getConnection($params, $configuration);
    $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
    $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($source)->not->toBeFalse();
    foreach (['settings', 'user_auth_realm', 'user_auth_group_realm', 'user_auth', 'user_auth_group', 'user_auth_group_members', 'user_auth_perms', 'user_auth_group_perms', 'host', 'graph_tree', 'graph_templates', 'graph_local', 'graph_templates_graph'] as $table) {
        expect(preg_match('/CREATE TABLE `?' . preg_quote($table, '/') . '`?\s*\([^;]*;/is', $source, $match))->toBe(1, $table);
        $this->database->executeStatement($match[0]);
    }
});

afterEach(function (): void {
    $this->database?->close();
    if ($this->admin !== null && $this->schema !== null) {
        $this->admin->exec('DROP DATABASE `' . $this->schema . '`');
    }
});

test('all ten views respect owner and resource identity and every sort', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $count = 0;
    foreach (\Kadupul\Navigation\Contract\Relationships\RelationshipScreen::cases() as $screen) {
        if (!$catalog->supports($screen) || $screen->identitySettingsView()) {
            continue;
        }
        ++$count;
        foreach (array_keys($screen->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $filters = ListFilters::fromColumns($screen->columns(), ['sort_column' => $column, 'sort_direction' => $direction]);
                $this->statements = [];
                $page = $catalog->read($screen, $filters, 4);
                expect($this->statements)->toHaveCount(2)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $screen->value)
                    ->and((int) $page->records[0]['id'])->toBe(7)
                    ->and(json_encode($page->records))->not->toContain('secret-canary')
                    ->and(array_diff(array_keys($page->records[0]), array_keys($screen->columns())))->toBe([]);
            }
        }
        expect($catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 5)->records)->toBe([])
            ->and($catalog->read($screen, ListFilters::fromColumns($screen->columns(), ['filter' => "' OR 1=1 --"]), 4)->records)->toBe([]);
        try {
            $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 999);
            $this->fail('Missing parent must not return an empty list.');
        } catch (\Kadupul\Navigation\Contract\Relationships\RelationshipParentNotFound) {
            expect(true)->toBeTrue();
        }
    }
    expect($count)->toBe(10);
});

test('duplicate graph metadata orphans and policies remain diagnostic', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $screens = \Kadupul\Navigation\Contract\Relationships\RelationshipScreen::class;
    $this->database->insert('graph_templates_graph', ['id' => 8, 'local_graph_id' => 7, 'title_cache' => 'Duplicate title']);
    $screen = $screens::UserGraphs;
    $page = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4);
    expect($page->records)->toHaveCount(1)
        ->and((int) $page->records[0]['policy'])->toBe(1);
    $this->database->executeStatement('UPDATE user_auth SET policy_graphs = 2 WHERE id = 4');
    $page = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4);
    expect((int) $page->records[0]['policy'])->toBe(2);
    $this->database->executeStatement('DELETE FROM graph_local WHERE id = 7');
    $record = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4)->records[0];
    expect((int) $record['id'])->toBe(7)
        ->and((int) $record['resolved'])->toBe(0)
        ->and($record['name'])->toBeNull()
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_group_members'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_perms'))->toBe(4);
});

test('stable pagination retains all exceptions without reading credentials', function (): void {
    seed();
    for ($id = 8; $id <= 31; ++$id) {
        $this->database->insert('user_auth_perms', ['user_id' => 4, 'item_id' => $id, 'type' => 3]);
    }
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $screen = \Kadupul\Navigation\Contract\Relationships\RelationshipScreen::UserDevices;
    $ids = [];
    foreach (['1', '2', '3'] as $page) {
        $filters = ListFilters::fromColumns($screen->columns(), ['page' => $page, 'rows' => '10', 'sort_column' => 'id']);
        $result = $catalog->read($screen, $filters, 4);
        expect(count($result->records))->toBeLessThanOrEqual(11);
        $ids = [...$ids, ...array_map('intval', array_column(array_slice($result->records, 0, 10), 'id'))];
    }
    expect($ids)->toBe(range(7, 31));
    foreach ($this->statements as $sql) {
        if (!str_starts_with($sql, 'SELECT')) {
            continue;
        }
        expect($sql)->not->toMatch('/password|password_history|SELECT \* FROM user_auth/i');
    }
});

test('all ten views require current console and user administration grants', function (): void {
    seed();
    $actor = new \Kadupul\IdentityAccess\Contract\Actor(42, 'operator');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(static function () use (&$actor) {
        return $actor;
    });
    $this->database->insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on']);
    $this->database->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
    $access = new \Kadupul\Navigation\Infrastructure\Persistence\ParentRelationshipAccess(new DbalAdministrationListAccess($console, $this->database));
    $screens = array_filter(\Kadupul\Navigation\Contract\Relationships\RelationshipScreen::cases(), static fn($screen): bool => $screen->identityView());
    $deny = static function () use ($access, $screens): void {
        foreach ($screens as $screen) {
            try {
                $access->authorize($screen);
                test()->fail('User administration grant is required.');
            } catch (AdministrationListDenied) {
                expect(true)->toBeTrue();
            }
        }
    };
    $deny();
    $this->database->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);
    foreach ($screens as $screen) {
        $access->authorize($screen);
        expect(true)->toBeTrue();
    }
    $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);
    $this->database->insert('user_auth_group_members', ['user_id' => 42, 'group_id' => 7]);
    $this->database->insert('user_auth_group_realm', ['group_id' => 7, 'realm_id' => 1]);
    foreach ($screens as $screen) {
        $access->authorize($screen);
        expect(true)->toBeTrue();
    }
    $this->database->update('user_auth_group', ['enabled' => ''], ['id' => 7]);
    $deny();
    $this->database->update('user_auth_group', ['enabled' => 'on'], ['id' => 7]);
    foreach (['enabled' => '', 'locked' => 'on', 'must_change_password' => 'on'] as $column => $value) {
        $this->database->update('user_auth', [$column => $value], ['id' => 42]);
        $deny();
        $this->database->update('user_auth', [$column => $column === 'enabled' ? 'on' : ''], ['id' => 42]);
    }
    $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
    $deny();
    $actor = null;
    $deny();
});

function seed(): void
{
    foreach ([4, 5, 7] as $id) {
        test()->database->insert('user_auth', ['id' => $id, 'username' => $id === 7 ? 'member' : '0', 'realm' => 3, 'password' => 'secret-canary', 'password_history' => 'secret-canary']);
        test()->database->insert('user_auth_group', ['id' => $id, 'name' => $id === 7 ? 'group' : '0']);
    }
    test()->database->insert('user_auth_group_members', ['user_id' => 4, 'group_id' => 7]);
    test()->database->insert('user_auth_group_members', ['user_id' => 7, 'group_id' => 4]);
    foreach (['user_auth_perms' => 'user_id', 'user_auth_group_perms' => 'group_id'] as $table => $owner) {
        foreach ([1, 2, 3, 4] as $type) {
            test()->database->insert($table, [$owner => 4, 'item_id' => 7, 'type' => $type]);
        }
    }
    test()->database->insert('host', ['id' => 7, 'description' => 'Device']);
    test()->database->insert('graph_templates', ['id' => 7, 'name' => 'Template']);
    test()->database->insert('graph_tree', ['id' => 7, 'name' => 'Tree']);
    test()->database->insert('graph_local', ['id' => 7]);
    test()->database->insert('graph_templates_graph', ['id' => 7, 'local_graph_id' => 7, 'title_cache' => 'Graph']);
}
