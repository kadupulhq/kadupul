<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// Keep the database matrix's PHPUnit ahead of application dev dependencies.
$applicationLoader->unregister();
$applicationLoader->register(false);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Kadupul\Automation\Infrastructure\Persistence\DbalRuleCriteriaStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * The criteria store on the supported database engines, over tables made from
 * cacti.sql: the locking reads, the primary collector and InnoDB checks and
 * the isolation level that the SQLite unit tests cannot exercise. The scenarios
 * are those of AutomationRuleWriterDatabaseTest, which pins what the legacy
 * pages write, so the same rows are expected from both paths.
 */
final class RuleCriteriaStoreDatabaseTest extends TestCase
{
    private const TABLES = ['automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rules', 'automation_tree_rule_items',
        'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private string $schema;
    private PDO $admin;
    private Connection $database;
    private DbalRuleCriteriaStore $store;
    private bool $revoked = false;
    /** @var list<AuditEvent> */
    private array $audit = [];

    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
        $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'rulecrit_' . bin2hex(random_bytes(6));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->admin->exec('USE `' . $this->schema . '`');
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match), $table);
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
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        if (isset($this->schema)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
    }

    private function parentRule(RuleCriteriaKind $kind, int $id): RuleSummary
    {
        return $this->store->rule($kind, $id) ?? new RuleSummary($id, 'Missing');
    }

    public function testTheRuleCannotChangeItsFieldSourceDuringAnEdit(): void
    {
        $kind = RuleCriteriaKind::ObjectMatch;
        $rule = $this->parentRule($kind, 2);
        $before = $this->store->criteria($kind, 2);
        $change = RuleCriterionChange::selection($kind, RuleOperation::None, 'gt.name', RuleOperator::Matches, 'Traffic');
        $this->database->update('automation_tree_rules', ['leaf_type' => 3], ['id' => 2]);
        try {
            $this->store->save(7, $kind, $rule, null, $change, null);
            self::fail('A field from the old leaf type was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        self::assertEquals($before, $this->store->criteria($kind, 2));
    }

    public function testASavedGraphCreationItemIsAppendedLikeTheLegacySave(): void
    {
        $id = $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::And, 'ifName', RuleOperator::Matches, 'eth'), null);

        // The legacy test pins the same row: id 5, rule 1, sequence 4, operation 1, field, operator, pattern.
        self::assertSame(['5', '1', '4', '1', 'ifName', '7', 'eth'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_graph_rule_items WHERE id = ?', [$id]))));
        self::assertSame('automation.rule_criteria.create', $this->audit[0]->action);
    }

    public function testASavedMatchItemIsStoredWithTheRuleTypeOfItsKind(): void
    {
        $device = $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::And, 'h.hostname', RuleOperator::Contains, 'edge'), null);
        $object = $this->store->save(7, RuleCriteriaKind::ObjectMatch, $this->parentRule(RuleCriteriaKind::ObjectMatch, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::ObjectMatch, RuleOperation::Or, 'ht.name', RuleOperator::Contains, 'Switch'), null);

        self::assertSame(['6', '1', '1', '3', '1', 'h.hostname', '1', 'edge'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_match_rule_items WHERE id = ?', [$device]))));
        // Tree rule 1 already has two type 3 items, so the new one is the third.
        self::assertSame(['7', '1', '3', '3', '2', 'ht.name', '1', 'Switch'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_match_rule_items WHERE id = ?', [$object]))));
    }

    public function testATreeCreationItemKeepsItsPropagateFlagAndAFixedStringHasNoReplacement(): void
    {
        $id = $this->store->save(7, RuleCriteriaKind::TreeCreation, $this->parentRule(RuleCriteriaKind::TreeCreation, 1), null, RuleCriterionChange::treeCreation('h.hostname', 2, true, '^(.*)$', '${1}'), null);
        $fixed = $this->store->save(7, RuleCriteriaKind::TreeCreation, $this->parentRule(RuleCriteriaKind::TreeCreation, 1), null, RuleCriterionChange::treeCreation('0', 1, false, 'Header', 'ignored'), null);

        self::assertSame(['5', '1', '4', 'h.hostname', '2', 'on', '^(.*)$', '${1}'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT * FROM automation_tree_rule_items WHERE id = ?', [$id]))));
        self::assertSame(['0', ''], array_map('strval', [$this->database->fetchOne('SELECT field FROM automation_tree_rule_items WHERE id = ?', [$fixed]), $this->database->fetchOne('SELECT replace_pattern FROM automation_tree_rule_items WHERE id = ?', [$fixed])]));
    }

    public function testMovesSwapNeighboursInsideTheirRuleAndKindAsTheLegacyMovesDo(): void
    {
        $order = $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order;
        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 1, 1, $order);
        self::assertSame([1 => 2, 2 => 1, 3 => 3, 4 => 1], $this->sequences('automation_graph_rule_items'));

        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order);
        self::assertSame([1 => 3, 2 => 1, 3 => 2, 4 => 1], $this->sequences('automation_graph_rule_items'));

        // Item 3 of the match table is a tree criterion and item 5 belongs to rule 2: neither moves.
        $this->store->move(7, RuleCriteriaKind::DeviceMatch, 1, 1, 1, $this->store->criteria(RuleCriteriaKind::DeviceMatch, 1)->order);
        self::assertSame([1 => 2, 2 => 1, 3 => 1, 4 => 2, 5 => 1], $this->sequences('automation_match_rule_items'));
    }

    public function testARemovalDeletesOnlyTheNamedCriterionAndRefusesAnotherRulesItem(): void
    {
        $shown = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2);
        $this->store->delete(7, RuleCriteriaKind::GraphCreation, 1, 2, $shown?->revision ?? '');
        self::assertSame([1, 3, 4], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_graph_rule_items ORDER BY id')));

        // Legacy deleted by item ID alone; the store refuses an item of another rule or kind.
        foreach ([[RuleCriteriaKind::GraphCreation, 1, 4], [RuleCriteriaKind::DeviceMatch, 1, 3]] as [$kind, $rule, $item]) {
            try {
                $this->store->delete(7, $kind, $rule, $item, 'any');
                self::fail('A criterion outside the rule and kind was deleted.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Criterion not found.', $error->getMessage());
            }
        }
        self::assertSame(5, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_match_rule_items'));
    }

    public function testARevokedAdministratorWritesNothingAndTheTransactionEnds(): void
    {
        $this->revoked = true;
        try {
            $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'x'), null);
            self::fail('A revoked administrator wrote.');
        } catch (\RuntimeException) {
        }
        self::assertSame(4, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_graph_rule_items'));
        self::assertFalse($this->database->isTransactionActive());
        self::assertSame('denied', $this->audit[0]->outcome);
    }

    public function testAStaleEditAfterAnotherSaveIsRefusedUnderTheRowLock(): void
    {
        $shown = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 1);
        $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifAlias', RuleOperator::Contains, 'a');
        $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), 1, $change, $shown?->revision);
        try {
            $this->store->save(8, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), 1, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'b'), $shown?->revision);
            self::fail('A second editor overwrote the first.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        self::assertSame('ifAlias', $this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 1'));
    }

    /** @return array<int, int> */
    private function sequences(string $table): array
    {
        $sequences = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, sequence FROM ' . $table . ' ORDER BY id') as $row) {
            $sequences[(int) $row['id']] = (int) $row['sequence'];
        }
        return $sequences;
    }
}
