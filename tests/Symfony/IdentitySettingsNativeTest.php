<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentitySettingsNative;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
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
    foreach (['settings_user', 'settings_user_group', 'settings', 'user_auth_realm', 'user_auth_group_realm', 'user_auth', 'user_auth_group', 'user_auth_group_members', 'user_auth_perms', 'user_auth_group_perms', 'host', 'graph_tree', 'graph_templates', 'graph_local', 'graph_templates_graph'] as $table) {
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

test('ten readers use the actual schema all sorts and explicit projections', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $count = 0;
    foreach (screens() as $screen) {
        ++$count;
        foreach (array_keys($screen->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $filters = ListFilters::fromColumns($screen->columns(), ['rows' => '100', 'sort_column' => $column, 'sort_direction' => $direction]);
                $this->statements = [];
                $page = $catalog->read($screen, $filters, 4);
                expect($this->statements)->toHaveCount(2, $screen->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount($screen->settingLabels() === [] ? 2 : count($screen->settingLabels()), $screen->value)
                    ->and(json_encode($page->records))->not->toContain('credential-canary')
                    ->and(json_encode($page->records))->not->toContain('other-owner-canary');
                foreach ($page->records as $record) {
                    expect(array_diff(array_keys($record), [...array_keys($screen->columns()), 'id']))->toBe([]);
                }
            }
        }
        expect($catalog->read($screen, ListFilters::fromColumns($screen->columns(), ['filter' => "' OR 1=1 --"]), 4)->records)->toBe([]);
        try {
            $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 999);
            $this->fail('Missing owner cannot become an empty settings list.');
        } catch (\Kadupul\Navigation\Contract\Relationships\RelationshipParentNotFound) {
            expect(true)->toBeTrue();
        }
    }
    expect($count)->toBe(10);
});

test('credentials cannot be searched and missing overrides do not become defaults', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    foreach (screens() as $screen) {
        expect($catalog->read($screen, ListFilters::fromColumns($screen->columns(), ['filter' => 'credential-canary']), 4)->records)->toBe([]);
        if (!str_ends_with($screen->value, '-login-options')) {
            expect($catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 5)->records)->toBe([]);
        }
    }
    $this->database->insert('user_auth_group', ['id' => 4294967295, 'name' => 'large']);
    $screen = \Kadupul\Navigation\Contract\Relationships\RelationshipScreen::GroupDisplay;
    expect($catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4294967295)->records)->toBe([]);
});

test('explicit empty zero and null values and numeric unknown realms are retained', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $screens = \Kadupul\Navigation\Contract\Relationships\RelationshipScreen::class;
    foreach ([[$screens::UserDisplay, 'settings_user', 'user_id'], [$screens::GroupDisplay, 'settings_user_group', 'group_id']] as [$screen, $table, $owner]) {
        $this->database->update($table, ['value' => '0'], [$owner => 4, 'name' => 'page_refresh']);
        $this->database->update($table, ['value' => ''], [$owner => 4, 'name' => 'selected_theme']);
        $records = array_column($catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4)->records, null, 'name');
        expect($records['page_refresh']['value'])->toBe('0')
            ->and($records['selected_theme']['value'])->toBe('');
    }
    $records = array_column($catalog->read($screens::GroupLogin, ListFilters::fromColumns($screens::GroupLogin->columns(), []), 4)->records, null, 'name');
    expect($records['graph_settings']['value'])->toBeNull();
    foreach ([$screens::UserRealms, $screens::GroupRealms] as $screen) {
        $records = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), []), 4)->records;
        expect(array_map('intval', array_column($records, 'id')))->toBe([0, 9999]);
    }
});

test('stable pagination and value search stay within owner and allowlist', function (): void {
    seed();
    $catalog = new \Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships($this->database);
    $screen = \Kadupul\Navigation\Contract\Relationships\RelationshipScreen::UserGraphPreferences;
    $ids = [];
    foreach (['1', '2'] as $page) {
        $result = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), ['rows' => '10', 'page' => $page]), 4);
        expect(count($result->records))->toBeLessThanOrEqual(11);
        $ids = [...$ids, ...array_column(array_slice($result->records, 0, 10), 'id')];
    }
    $expected = array_keys($screen->settingLabels());
    sort($expected);
    expect(array_unique($ids))->toHaveCount(count($expected));
    sort($ids);
    expect($ids)->toBe($expected);
    $records = $catalog->read($screen, ListFilters::fromColumns($screen->columns(), ['filter' => 'owner4-show_graph_title']), 4)->records;
    expect(array_column($records, 'id'))->toBe(['show_graph_title'])
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM settings WHERE name = 'selected_theme'"))->toBe(1);
});

function screens(): array
{
    return array_values(array_filter(\Kadupul\Navigation\Contract\Relationships\RelationshipScreen::cases(), static fn($screen): bool => $screen->identitySettingsView()));
}

function seed(): void
{
    foreach ([4, 5, 7] as $id) {
        test()->database->insert('user_auth', ['id' => $id, 'username' => '0', 'password' => 'credential-canary', 'password_history' => 'credential-canary']);
        test()->database->insert('user_auth_group', ['id' => $id, 'name' => '0']);
    }
    test()->database->insert('settings', ['name' => 'selected_theme', 'value' => 'server-default']);
    foreach (['user_auth_realm' => 'user_id', 'user_auth_group_realm' => 'group_id'] as $table => $owner) {
        foreach ([0, 9999] as $realm) {
            test()->database->insert($table, [$owner => 4, 'realm_id' => $realm]);
        }
        test()->database->insert($table, [$owner => 7, 'realm_id' => 12]);
    }
    foreach (screens() as $screen) {
        if (str_ends_with($screen->value, '-login-options')) {
            continue;
        }
        $user = $screen->parentScreen() === ListScreen::Users;
        $table = $user ? 'settings_user' : 'settings_user_group';
        $owner = $user ? 'user_id' : 'group_id';
        foreach (array_keys($screen->settingLabels()) as $key) {
            test()->database->insert($table, [$owner => 4, 'name' => $key, 'value' => 'owner4-' . $key]);
            test()->database->insert($table, [$owner => 7, 'name' => $key, 'value' => 'other-owner-canary']);
        }
    }
    foreach (['settings_user' => 'user_id', 'settings_user_group' => 'group_id'] as $table => $owner) {
        foreach (['password', 'plugin_api_key', 'remember_me', 'unknown_setting'] as $key) {
            test()->database->insert($table, [$owner => 4, 'name' => $key, 'value' => 'credential-canary']);
        }
    }
}
