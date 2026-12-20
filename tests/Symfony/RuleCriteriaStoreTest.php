<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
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
use Psr\Log\AbstractLogger;

/**
 * The criteria writes, run against the cacti.sql columns. AutomationRuleWriterDatabaseTest
 * pins what the legacy pages write; these are the same scenarios through the store,
 * plus what the legacy pages did not check: the rule and kind of every row touched.
 */
final class RuleCriteriaStoreTest extends TestCase
{
    private RuleCriteriaIdentityLessConnection $database;
    /** @var object{sql: list<string>} */
    private object $statements;
    private DbalRuleCriteriaStore $store;
    private bool $revoked = false;
    /** @var list<bool> */
    private array $checkedInTransaction = [];
    /** @var list<AuditEvent> */
    private array $audit = [];

    protected function setUp(): void
    {
        $statements = new class extends AbstractLogger {
            /** @var list<string> */
            public array $sql = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (is_string($context['sql'] ?? null)) {
                    $this->sql[] = $context['sql'];
                }
            }
        };
        $this->statements = $statements;
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => RuleCriteriaIdentityLessConnection::class], (new Configuration())->setMiddlewares([new Middleware($statements)]));
        self::assertInstanceOf(RuleCriteriaIdentityLessConnection::class, $connection);
        $this->database = $connection;
        foreach ([
            "CREATE TABLE automation_graph_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', snmp_query_id INT NOT NULL DEFAULT 0)",
            "CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', leaf_type INT NOT NULL DEFAULT 0)",
            "CREATE TABLE automation_graph_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0,
                operation INT NOT NULL DEFAULT 0, field TEXT NOT NULL DEFAULT '', operator INT NOT NULL DEFAULT 0, pattern TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, rule_type INT NOT NULL DEFAULT 0,
                sequence INT NOT NULL DEFAULT 0, operation INT NOT NULL DEFAULT 0, field TEXT NOT NULL DEFAULT '', operator INT NOT NULL DEFAULT 0, pattern TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE automation_tree_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0,
                field TEXT NOT NULL DEFAULT '', sort_type INT NOT NULL DEFAULT 0, propagate_changes TEXT DEFAULT '', search_pattern TEXT NOT NULL DEFAULT '', replace_pattern TEXT NOT NULL DEFAULT '')",
            "INSERT INTO automation_graph_rules (id, name) VALUES (1, 'Traffic'), (2, 'Disks')",
            "INSERT INTO automation_tree_rules VALUES (1, 'Devices', 3), (2, 'Graphs', 2)",
            // The seed of AutomationRuleWriterDatabaseTest: ids 1 to 3 belong to rule 1, id 4 to rule 2.
            "INSERT INTO automation_graph_rule_items (id, rule_id, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 0, 'ifOperStatus', 7, 'Up'), (2, 1, 2, 1, 'ifIP', 16, ''), (3, 1, 3, 1, 'ifHwAddr', 16, ''), (4, 2, 1, 0, 'ifOperStatus', 7, 'Up')",
            "INSERT INTO automation_match_rule_items (id, rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (1, 1, 1, 1, 0, 'h.snmp_sysDescr', 8, ''), (2, 1, 1, 2, 1, 'h.snmp_version', 12, '2'), (3, 1, 3, 1, 0, 'ht.name', 1, 'Linux'), (4, 1, 3, 2, 1, 'h.hostname', 1, 'core'), (5, 2, 1, 1, 0, 'ht.name', 1, 'Linux')",
            "INSERT INTO automation_tree_rule_items (id, rule_id, sequence, field, sort_type, propagate_changes, search_pattern, replace_pattern) VALUES (1, 1, 1, 'ht.name', 1, '', '^(.*)\$', '\${1}'), (2, 1, 2, 'h.hostname', 1, 'on', 'x', ''), (3, 1, 3, '0', 2, '', 'Header', ''), (4, 2, 1, 'gtg.title_cache', 1, '', 'y', '')",
        ] as $statement) {
            $this->database->executeStatement($statement);
        }
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->method('assertCurrent')->willReturnCallback(function (): void {
            $this->checkedInTransaction[] = $this->database->isTransactionActive();
            if ($this->revoked) {
                throw new AutomationTemplateAccessDenied(false);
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

    public function testRulesAndCriteriaAreReadPerKindInListOrder(): void
    {
        self::assertSame(['Traffic', null], [$this->store->rule(RuleCriteriaKind::DeviceMatch, 1)?->name, $this->store->rule(RuleCriteriaKind::GraphCreation, 1)?->leafType]);
        self::assertSame([3, 'Devices'], [$this->store->rule(RuleCriteriaKind::ObjectMatch, 1)?->leafType, $this->store->rule(RuleCriteriaKind::TreeCreation, 1)?->name]);
        self::assertSame(2, $this->store->rule(RuleCriteriaKind::TreeCreation, 2)?->leafType);
        self::assertNull($this->store->rule(RuleCriteriaKind::DeviceMatch, 9));

        // One query per list; the shared match table is told apart by rule type.
        $before = count($this->statements->sql);
        $device = $this->store->criteria(RuleCriteriaKind::DeviceMatch, 1);
        self::assertCount(1, array_slice($this->statements->sql, $before));
        self::assertSame([1, 2], array_map(static fn($item): int => $item->id, $device->items));
        self::assertSame([3, 4], array_map(static fn($item): int => $item->id, $this->store->criteria(RuleCriteriaKind::ObjectMatch, 1)->items));
        self::assertSame([1, 2, 3], array_map(static fn($item): int => $item->id, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->items));
        $tree = $this->store->criteria(RuleCriteriaKind::TreeCreation, 1);
        self::assertSame([1, 2, 3], array_map(static fn($item): int => $item->id, $tree->items));
        self::assertSame([1, 3], [$tree->first(), $tree->last()]);
        self::assertSame(['h.snmp_sysDescr', '8', 'None'], [$device->items[0]->value('field'), $device->items[0]->value('operator'), $device->items[0]->value('missing') ?: 'None']);
        self::assertSame(['0', 'on', 'Header'], [$tree->items[2]->value('field'), $tree->items[1]->value('propagate_changes'), $tree->items[2]->value('search_pattern')]);
        self::assertNull($this->store->criteria(RuleCriteriaKind::DeviceMatch, 9)->first());
        self::assertSame([], $this->store->criteria(RuleCriteriaKind::DeviceMatch, 9)->items);
    }

    public function testARowThatIsNotWhatTheSchemaPromisesIsAnErrorNotAGuess(): void
    {
        $this->database->executeStatement("INSERT INTO automation_graph_rule_items (id, rule_id, sequence, field) VALUES (9, 5, 'first', 'ifName')");
        $this->expectException(\UnexpectedValueException::class);
        $this->store->criteria(RuleCriteriaKind::GraphCreation, 5);
    }

    public function testACriterionIsOnlyFoundThroughItsOwnRuleAndKind(): void
    {
        self::assertSame('ifIP', $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2)?->value('field'));
        // Item 4 belongs to rule 2, item 3 of the match table to the tree kind, item 1 of the other table to another kind.
        self::assertNull($this->store->find(RuleCriteriaKind::GraphCreation, 1, 4));
        self::assertNull($this->store->find(RuleCriteriaKind::DeviceMatch, 1, 3));
        self::assertNull($this->store->find(RuleCriteriaKind::ObjectMatch, 1, 1));
        self::assertNull($this->store->find(RuleCriteriaKind::TreeCreation, 2, 1));
        self::assertNull($this->store->find(RuleCriteriaKind::DeviceMatch, 1, 99));
    }

    public function testRevisionsIgnoreTheSequenceButNotTheValues(): void
    {
        $before = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2);
        $this->database->update('automation_graph_rule_items', ['sequence' => 9], ['id' => 2]);
        self::assertSame($before?->revision, $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2)?->revision);
        $this->database->update('automation_graph_rule_items', ['pattern' => 'x'], ['id' => 2]);
        self::assertNotSame($before?->revision, $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2)?->revision);
        // The same row under another kind never shares a revision.
        self::assertNotSame($this->store->find(RuleCriteriaKind::DeviceMatch, 1, 1)?->revision, $this->store->find(RuleCriteriaKind::ObjectMatch, 1, 3)?->revision);
    }

    public function testASelectionCriterionIsAppendedToItsOwnList(): void
    {
        $change = RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::And, 'h.hostname', RuleOperator::Contains, 'edge');
        self::assertSame(6, $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 1), null, $change, null));

        $row = (array) $this->database->fetchAssociative('SELECT * FROM automation_match_rule_items WHERE id = 6');
        self::assertSame([1, 1, 3, 1, 'h.hostname', 1, 'edge'], [(int) $row['rule_id'], (int) $row['rule_type'], (int) $row['sequence'], (int) $row['operation'], $row['field'], (int) $row['operator'], $row['pattern']]);
        self::assertSame(['automation.rule_criteria.create', 'device:1'], [$this->audit[0]->action, $this->audit[0]->targetId]);
        self::assertSame('automation_rule_criterion', $this->audit[0]->targetType);
        self::assertSame(['allowed', 'succeeded'], [$this->audit[0]->decision, $this->audit[0]->outcome]);
        self::assertSame([true], $this->checkedInTransaction);

        // The tree kind shares the table and keeps its own sequence run.
        self::assertSame(7, $this->store->save(7, RuleCriteriaKind::ObjectMatch, $this->parentRule(RuleCriteriaKind::ObjectMatch, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::ObjectMatch, RuleOperation::None, 'ht.name', RuleOperator::Matches, 'Switch'), null));
        self::assertSame([3, 3], [(int) $this->database->fetchOne('SELECT rule_type FROM automation_match_rule_items WHERE id = 7'), (int) $this->database->fetchOne('SELECT sequence FROM automation_match_rule_items WHERE id = 7')]);

        // A list with no criteria starts at 1, and a right bracket stores no field.
        self::assertSame(8, $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 2), null, RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::RightBracket, 'h.hostname', RuleOperator::Contains, 'x'), null));
        self::assertSame(['2', '', '0'], array_map('strval', [$this->database->fetchOne('SELECT sequence FROM automation_match_rule_items WHERE id = 8'), $this->database->fetchOne('SELECT field FROM automation_match_rule_items WHERE id = 8'), $this->database->fetchOne('SELECT operator FROM automation_match_rule_items WHERE id = 8')]));
    }

    public function testGraphAndTreeCreationCriteriaAreAppendedWithTheirOwnColumns(): void
    {
        self::assertSame(5, $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), null, RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::And, 'ifName', RuleOperator::Contains, 'eth'), null));
        self::assertSame([4, 'ifName', 'eth'], [(int) $this->database->fetchOne('SELECT sequence FROM automation_graph_rule_items WHERE id = 5'), $this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 5'), $this->database->fetchOne('SELECT pattern FROM automation_graph_rule_items WHERE id = 5')]);

        self::assertSame(5, $this->store->save(7, RuleCriteriaKind::TreeCreation, $this->parentRule(RuleCriteriaKind::TreeCreation, 1), null, RuleCriterionChange::treeCreation('h.hostname', 2, true, '^(.*)$', '${1}'), null));
        $row = (array) $this->database->fetchAssociative('SELECT * FROM automation_tree_rule_items WHERE id = 5');
        self::assertSame([1, 4, 'h.hostname', 2, 'on', '^(.*)$', '${1}'], [(int) $row['rule_id'], (int) $row['sequence'], $row['field'], (int) $row['sort_type'], $row['propagate_changes'], $row['search_pattern'], $row['replace_pattern']]);
        self::assertSame(['automation.rule_criteria.create', 'tree:1'], [$this->audit[1]->action, $this->audit[1]->targetId]);
    }

    public function testAnEditReplacesTheValuesKeepsTheSequenceAndNeedsTheShownRevision(): void
    {
        $shown = $this->store->find(RuleCriteriaKind::GraphCreation, 1, 2);
        self::assertNotNull($shown);
        $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::Or, 'ifAlias', RuleOperator::Begins, 'uplink');
        self::assertSame(2, $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), 2, $change, $shown->revision));

        self::assertSame([2, 2, 'ifAlias', 3, 'uplink'], [(int) $this->database->fetchOne('SELECT sequence FROM automation_graph_rule_items WHERE id = 2'), (int) $this->database->fetchOne('SELECT operation FROM automation_graph_rule_items WHERE id = 2'),
            $this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 2'), (int) $this->database->fetchOne('SELECT operator FROM automation_graph_rule_items WHERE id = 2'), $this->database->fetchOne('SELECT pattern FROM automation_graph_rule_items WHERE id = 2')]);
        self::assertSame(['automation.rule_criteria.edit', 'graph:1:2'], [$this->audit[0]->action, $this->audit[0]->targetId]);
        // The other rule's identical-looking item is untouched.
        self::assertSame('ifOperStatus', $this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 4'));

        // The same form posted again is stale, whatever the values.
        foreach ([$shown->revision, null, ''] as $stale) {
            try {
                $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), 2, $change, $stale);
                self::fail('A stale criterion edit was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('changed since', $error->getMessage());
            }
        }
    }

    public function testASaveNamingAnotherRulesOrKindsCriterionOrAMissingOneChangesNothing(): void
    {
        $before = $this->snapshot();
        $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'x');
        $revision = $this->store->find(RuleCriteriaKind::GraphCreation, 2, 4)?->revision;
        foreach ([[1, 4, 'Criterion not found.'], [1, 99, 'Criterion not found.'], [9, 1, 'Rule not found.']] as [$rule, $item, $message]) {
            try {
                $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, $rule), $item, $change, $revision);
                self::fail('A criterion outside the rule was saved.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        try {
            $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 1), null, $change, null);
            self::fail('A criterion validated for another kind was saved.');
        } catch (\LogicException) {
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testARevokedAdministratorWritesNothingAndEveryRefusalIsAudited(): void
    {
        $before = $this->snapshot();
        $change = RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::None, 'h.hostname', RuleOperator::Contains, 'x');
        $revision = $this->store->find(RuleCriteriaKind::DeviceMatch, 1, 1)?->revision ?? '';
        $this->revoked = true;
        foreach ([
            fn() => $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 1), null, $change, null),
            fn() => $this->store->save(7, RuleCriteriaKind::DeviceMatch, $this->parentRule(RuleCriteriaKind::DeviceMatch, 1), 1, $change, $revision),
            fn() => $this->store->move(7, RuleCriteriaKind::DeviceMatch, 1, 1, 1, 'order'),
            fn() => $this->store->delete(7, RuleCriteriaKind::DeviceMatch, 1, 1, $revision),
        ] as $write) {
            try {
                $write();
                self::fail('A revoked administrator wrote.');
            } catch (AutomationTemplateAccessDenied) {
            }
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame(['denied'], array_values(array_unique(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->audit))));
        self::assertCount(4, $this->audit);
    }

    public function testAFullListRefusesAnotherCriterion(): void
    {
        $this->database->update('automation_graph_rule_items', ['sequence' => 65535], ['id' => 3]);
        $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'x');
        try {
            $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), null, $change, null);
            self::fail('A criterion was appended past the sequence range.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('The list has no room for another criterion.', $error->getMessage());
        }
        self::assertSame(4, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_graph_rule_items'));
        self::assertSame('failed', $this->audit[0]->outcome);
    }

    public function testAnInsertTheDatabaseDoesNotConfirmIsAnError(): void
    {
        $this->database->identityLess = true;
        $change = RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, 'ifName', RuleOperator::Contains, 'x');
        $this->expectExceptionMessage('Criterion creation was not confirmed.');
        $this->store->save(7, RuleCriteriaKind::GraphCreation, $this->parentRule(RuleCriteriaKind::GraphCreation, 1), null, $change, null);
    }

    public function testMovingSwapsNeighboursNumbersTheListAndStaysInsideItsRuleAndKind(): void
    {
        $order = $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order;
        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 1, 1, $order);
        self::assertSame([1 => 2, 2 => 1, 3 => 3, 4 => 1], $this->sequences('automation_graph_rule_items'));
        self::assertSame(['automation.rule_criteria.move', 'graph:1:1'], [$this->audit[0]->action, $this->audit[0]->targetId]);

        // The digest of the first order is stale now.
        try {
            $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $order);
            self::fail('A move from a stale order was applied.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order);
        self::assertSame([1 => 3, 2 => 1, 3 => 2, 4 => 1], $this->sequences('automation_graph_rule_items'));

        // Device and Object Selection share a table: moving one never renumbers the other, nor another rule.
        $this->store->move(7, RuleCriteriaKind::DeviceMatch, 1, 1, 1, $this->store->criteria(RuleCriteriaKind::DeviceMatch, 1)->order);
        self::assertSame([1 => 2, 2 => 1, 3 => 1, 4 => 2, 5 => 1], $this->sequences('automation_match_rule_items'));
        $this->store->move(7, RuleCriteriaKind::ObjectMatch, 1, 4, -1, $this->store->criteria(RuleCriteriaKind::ObjectMatch, 1)->order);
        self::assertSame([1 => 2, 2 => 1, 3 => 2, 4 => 1, 5 => 1], $this->sequences('automation_match_rule_items'));
        $this->store->move(7, RuleCriteriaKind::TreeCreation, 1, 1, 1, $this->store->criteria(RuleCriteriaKind::TreeCreation, 1)->order);
        self::assertSame([1 => 2, 2 => 1, 3 => 3, 4 => 1], $this->sequences('automation_tree_rule_items'));
    }

    public function testMovingNumbersTheListEvenWhenCriteriaShareASequence(): void
    {
        // Legacy swapped two sequence numbers, which moved nothing when a neighbour shared one.
        $this->database->update('automation_graph_rule_items', ['sequence' => 2], ['id' => 3]);
        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order);

        self::assertSame([1 => 1, 2 => 3, 3 => 2, 4 => 1], $this->sequences('automation_graph_rule_items'));
        self::assertSame([1, 3, 2], array_map(static fn($item): int => $item->id, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->items));
    }

    public function testACompleteTieIsSettledByIdSoTheListMatchesWhatTheEvaluationReads(): void
    {
        $this->database->executeStatement('UPDATE automation_graph_rule_items SET sequence = 1 WHERE rule_id = 1');
        $listed = array_map(static fn($item): int => $item->id, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->items);
        self::assertSame([1, 2, 3], $listed);

        $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 3, -1, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order);

        self::assertSame([1, 3, 2], array_map(static fn($item): int => $item->id, $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->items));
        self::assertSame([1 => 1, 2 => 3, 3 => 2, 4 => 1], $this->sequences('automation_graph_rule_items'));
    }

    public function testMovesPastTheEndsOrOfForeignAndMissingCriteriaAreRefused(): void
    {
        $before = $this->snapshot();
        $order = $this->store->criteria(RuleCriteriaKind::GraphCreation, 1)->order;
        foreach ([[1, -1, 'Invalid criteria order.'], [3, 1, 'Invalid criteria order.'], [4, 1, 'Criterion not found.'], [99, 1, 'Criterion not found.']] as [$item, $offset, $message]) {
            try {
                $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, $item, $offset, $order);
                self::fail('An impossible move was applied.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        foreach ([0, 2, -2] as $offset) {
            try {
                $this->store->move(7, RuleCriteriaKind::GraphCreation, 1, 2, $offset, $order);
                self::fail('A move by more than one place was applied.');
            } catch (\InvalidArgumentException) {
            }
        }
        try {
            $this->store->move(7, RuleCriteriaKind::GraphCreation, 9, 1, 1, $order);
            self::fail('A move in a missing rule was applied.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Rule not found.', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testADeletionNeedsTheShownRevisionAndTheCriterionsOwnRuleAndKind(): void
    {
        $shown = $this->store->find(RuleCriteriaKind::ObjectMatch, 1, 3);
        self::assertNotNull($shown);
        $before = $this->snapshot();
        foreach ([[RuleCriteriaKind::DeviceMatch, 1, 3, 'Criterion not found.'], [RuleCriteriaKind::ObjectMatch, 2, 3, 'Criterion not found.'], [RuleCriteriaKind::ObjectMatch, 1, 99, 'Criterion not found.'], [RuleCriteriaKind::ObjectMatch, 9, 3, 'Rule not found.']] as [$kind, $rule, $item, $message]) {
            try {
                $this->store->delete(7, $kind, $rule, $item, $shown->revision);
                self::fail('A criterion outside the rule and kind was deleted.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        try {
            $this->store->delete(7, RuleCriteriaKind::ObjectMatch, 1, 3, 'stale');
            self::fail('A stale deletion was applied.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('changed since', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());

        $this->store->delete(7, RuleCriteriaKind::ObjectMatch, 1, 3, $shown->revision);
        self::assertSame([1, 2, 4, 5], array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_match_rule_items ORDER BY id')));
        self::assertSame(['automation.rule_criteria.delete', 'object:1:3'], [$this->audit[array_key_last($this->audit)]->action, $this->audit[array_key_last($this->audit)]->targetId]);
    }

    public function testADeletionTheDatabaseDoesNotConfirmIsAnErrorAndRollsBack(): void
    {
        $shown = $this->store->find(RuleCriteriaKind::TreeCreation, 1, 2);
        $this->database->deleteReports = 0;
        try {
            $this->store->delete(7, RuleCriteriaKind::TreeCreation, 1, 2, $shown?->revision ?? '');
            self::fail('An unconfirmed deletion was accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('Criterion deletion was not confirmed.', $error->getMessage());
        }
        self::assertSame(4, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_tree_rule_items'));
        self::assertFalse($this->database->isTransactionActive());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $tables = [];
        foreach (['automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rule_items'] as $table) {
            $tables[$table] = $this->database->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
        }
        return $tables;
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

/** A connection whose last insert ID and delete count can be made to report what MySQL reports for an unconfirmed write. */
final class RuleCriteriaIdentityLessConnection extends Connection
{
    public bool $identityLess = false;
    public ?int $deleteReports = null;

    public function lastInsertId(): int|string
    {
        return $this->identityLess ? 0 : parent::lastInsertId();
    }

    public function delete(string $table, array $criteria = [], array $types = []): int|string
    {
        $deleted = parent::delete($table, $criteria, $types);
        return $this->deleteReports ?? $deleted;
    }
}
