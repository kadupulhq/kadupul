<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\RuleCriteriaStoreDatabase;

use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\Automation\Infrastructure\Persistence\DbalRuleCriteriaStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PDO;

// The criteria store on the supported database engines, over tables made from
// cacti.sql: the locking reads, the primary collector and InnoDB checks and
// the isolation level that the SQLite unit tests cannot exercise. The scenarios
// are those of AutomationRuleWriterDatabaseTest, which pins what the legacy
// pages write, so the same rows are expected from both paths.

const TABLES = ['automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rules', 'automation_tree_rule_items',
    'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];

beforeEach(function (): void {
    $this->revoked = false;
    $this->audit = [];
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'rulecrit_' . bin2hex(random_bytes(6));
    $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
    $this->admin->exec('USE `' . $this->schema . '`');
    $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    foreach (TABLES as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match))->toBe(1, $table);
        $this->admin->exec($match[0]);
    }
    foreach ([
        "INSERT INTO automation_graph_rules (id, name, snmp_query_id, graph_type_id, enabled) VALUES (1, 'Traffic', 1, 12, 'on'), (2, 'Disk', 3, 17, '')",
        "INSERT INTO automation_graph_rule_items (id, rule_id, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 0, 'ifOperStatus', 7, 'Up'), (2, 1, 2, 1, 'ifIP', 16, ''), (3, 1, 3, 1, 'ifHwAddr', 16, ''), (4, 2, 1, 0, 'ifOperStatus', 7, 'Up')",
        "INSERT INTO automation_match_rule_items (id, rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 1, 0, 'h.snmp_sysDescr', 8, ''), (2, 1, 1, 2, 1, 'h.snmp_version', 12, '2'), (3, 1, 3, 1, 0, 'ht.name', 1, 'Linux'), (4, 1, 3, 2, 1, 'h.hostname', 1, 'core'), (5, 2, 1, 1, 0, 'ht.name', 1, 'Linux')",
        "INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (1, 'New Device', 1, 0, 3, 1, 'on'), (2, 'New Graph', 1, 0, 2, 1, '')",
        "INSERT INTO automation_tree_rule_items (id, rule_id, sequence, field, sort_type, propagate_changes, search_pattern, replace_pattern) VALUES (1, 1, 1, 'ht.name', 1, '', 'x', ''), (2, 1, 2, 'h.hostname', 1, 'on', 'x', ''), (3, 1, 3, '0', 2, '', 'Header', ''), (4, 2, 1, 'gtg.title_cache', 1, '', 'y', '')",
    ] as $sql) {
        $this->admin->exec($sql);
    }
    $dsn = [];
    parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $dsn);
    $parameters = ['driver' => 'pdo_mysql', 'dbname' => $this->schema, 'user' => getenv($prefix . 'USER') ?: 'root', 'password' => getenv($prefix . 'PASSWORD') ?: ''];
    $parameters += isset($dsn['unix_socket']) ? ['unix_socket' => $dsn['unix_socket']] : ['host' => $dsn['host'] ?? '127.0.0.1', 'port' => (int) ($dsn['port'] ?? 3306)];
    $this->database = DriverManager::getConnection($parameters);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        if ($this->revoked) {
            throw new \RuntimeException('revoked');
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalRuleCriteriaStore($this->database, $access, $audit, $configuration);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if (isset($this->schema)) {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

function parentRule(RuleCriteriaKind $kind, int $id): RuleSummary
{
    return test()->store->rule($kind, $id) ?? new RuleSummary($id, 'Missing');
}

test('the rule cannot change its field source during an edit', function (): void {
    $kind = RuleCriteriaKind::ObjectMatch;
    $rule = parentRule($kind, 2);
    $before = $this->store->criteria($kind, 2);
    $change = RuleCriterionChange::selection($kind, RuleOperation::None, 'gt.name', RuleOperator::Matches, 'Traffic');
    $this->database->update('automation_tree_rules', ['leaf_type' => 3], ['id' => 2]);
    expect(fn() => $this->store->save(7, $kind, $rule, null, $change, null))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('changed since');
    }, message: 'A field from the old leaf type was accepted.');
    expect($this->store->criteria($kind, 2))->toEqual($before);
});

test('a saved graph creation item is appended like the legacy save', function (): void {
    $id = $this->store->save(7, RuleCriteriaKind::GraphCreation, parentRule(RuleCriteriaKind::GraphCreation, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::And, 'ifName', RuleOperator::Matches, 'eth'), null);

    // The legacy test pins the same row: id 5, rule 1, sequence 4, operation 1, field, operator, pattern.
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_graph_rule_items WHERE id = ?', [$id]))))->toBe(['5', '1', '4', '1', 'ifName', '7', 'eth'])
        ->and($this->audit[0]->action)->toBe('automation.rule_criteria.create');
});

test('a saved match item is stored with the rule type of its kind', function (): void {
    $device = $this->store->save(7, RuleCriteriaKind::DeviceMatch, parentRule(RuleCriteriaKind::DeviceMatch, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::And, 'h.hostname', RuleOperator::Contains, 'edge'), null);
    $object = $this->store->save(7, RuleCriteriaKind::ObjectMatch, parentRule(RuleCriteriaKind::ObjectMatch, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::ObjectMatch, RuleOperation::Or, 'ht.name', RuleOperator::Contains, 'Switch'), null);

    expect(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_match_rule_items WHERE id = ?', [$device]))))->toBe(['6', '1', '1', '3', '1', 'h.hostname', '1', 'edge']);
    // Tree rule 1 already has two type 3 items, so the new one is the third.
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_match_rule_items WHERE id = ?', [$object]))))->toBe(['7', '1', '3', '3', '2', 'ht.name', '1', 'Switch']);
});

test('a tree creation item keeps its propagate flag and a fixed string has no replacement', function (): void {
    $id = $this->store->save(7, RuleCriteriaKind::TreeCreation, parentRule(RuleCriteriaKind::TreeCreation, 1), null, RuleCriterionChange::treeCreation('h.hostname', 2, true, '^(.*)$', '${1}'), null);
    $fixed = $this->store->save(7, RuleCriteriaKind::TreeCreation, parentRule(RuleCriteriaKind::TreeCreation, 1), null, RuleCriterionChange::treeCreation('0', 1, false, 'Header', 'ignored'), null);

    expect(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_tree_rule_items WHERE id = ?', [$id]))))->toBe(['5', '1', '4', 'h.hostname', '2', 'on', '^(.*)$', '${1}'])
        ->and(array_map('strval', [$this->database->fetchOne('SELECT field FROM automation_tree_rule_items WHERE id = ?', [$fixed]), $this->database->fetchOne('SELECT replace_pattern FROM automation_tree_rule_items WHERE id = ?', [$fixed])]))->toBe(['0', '']);
});

test('moves swap neighbours inside their rule and kind as the legacy moves do', function (): void {
    $order = $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order;
    $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 1, 1, $order);
    expect(sequences('automation_graph_rule_items'))->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 1]);

    $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order);
    expect(sequences('automation_graph_rule_items'))->toBe([1 => 3, 2 => 1, 3 => 2, 4 => 1]);

    // Item 3 of the match table is a tree criterion and item 5 belongs to rule 2: neither moves.
    $this->store->move(7, RuleCriteriaKind::DeviceMatch, 1, 1, 1, $this->store->criteria(RuleCriteriaKind::DeviceMatch, 1)->order);
    expect(sequences('automation_match_rule_items'))->toBe([1 => 2, 2 => 1, 3 => 1, 4 => 2, 5 => 1]);
});

test('a removal deletes only the named criterion and refuses another rules item', function (): void {
    $shown = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2);
    $this->store->delete(7, RuleCriteriaKind::GraphCreation, 1, 2, $shown?->revision ?? '');
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_graph_rule_items ORDER BY id')))->toBe([1, 3, 4]);

    // Legacy deleted by item ID alone; the store refuses an item of another rule or kind.
    foreach ([[RuleCriteriaKind::GraphCreation, 1, 4], [RuleCriteriaKind::DeviceMatch, 1, 3]] as [$kind, $rule, $item]) {
        expect(fn() => $this->store->delete(7, $kind, $rule, $item, 'any'))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Criterion not found.');
        }, message: 'A criterion outside the rule and kind was deleted.');
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_match_rule_items'))->toBe(5);
});

test('a revoked administrator writes nothing and the transaction ends', function (): void {
    $this->revoked = true;
    expect(fn() => $this->store->save(7, RuleCriteriaKind::GraphCreation, parentRule(RuleCriteriaKind::GraphCreation, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'x'), null))->toThrow(\RuntimeException::class, message: 'A revoked administrator wrote.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_graph_rule_items'))->toBe(4)
        ->and($this->database->isTransactionActive())->toBeFalse()
        ->and($this->audit[0]->outcome)->toBe('denied');
});

test('a stale edit after another save is refused under the row lock', function (): void {
    $shown = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 1);
    $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifAlias', RuleOperator::Contains, 'a');
    $this->store->save(7, RuleCriteriaKind::GraphCreation, parentRule(RuleCriteriaKind::GraphCreation, 1), 1, $change, $shown?->revision);
    expect(fn() => $this->store->save(8, RuleCriteriaKind::GraphCreation, parentRule(RuleCriteriaKind::GraphCreation, 1), 1, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'b'), $shown?->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('changed since');
    }, message: 'A second editor overwrote the first.');
    expect($this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 1'))->toBe('ifAlias');
});

/** @return array<int, int> */
function sequences(string $table): array
{
    $sequences = [];
    foreach (test()->database->fetchAllAssociative('SELECT id, sequence FROM ' . $table . ' ORDER BY id') as $row) {
        $sequences[(int) $row['id']] = (int) $row['sequence'];
    }
    return $sequences;
}
