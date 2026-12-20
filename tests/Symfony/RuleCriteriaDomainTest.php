<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Automation\Application\Port\RuleQueryFields;
use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Domain\RuleCriteria;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleCriterionRejected;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\Automation\Infrastructure\Persistence\DbalRuleFieldChoices;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;

final class RuleCriteriaDomainTest extends TestCase
{
    public function testEveryKindNamesItsTablesAndScope(): void
    {
        self::assertSame(
            [
                'device' => ['automation_graph_rules', 'automation_match_rule_items', 1, true, true],
                'graph' => ['automation_graph_rules', 'automation_graph_rule_items', null, true, true],
                'object' => ['automation_tree_rules', 'automation_match_rule_items', 3, false, true],
                'tree' => ['automation_tree_rules', 'automation_tree_rule_items', null, false, false],
            ],
            array_combine(
                array_map(static fn(RuleCriteriaKind $kind): string => $kind->value, RuleCriteriaKind::cases()),
                array_map(static fn(RuleCriteriaKind $kind): array => [$kind->ruleTable(), $kind->itemTable(), $kind->matchType(), $kind->isGraphRule(), $kind->isSelection()], RuleCriteriaKind::cases()),
            ),
        );
        self::assertSame(['operation', 'field', 'operator', 'pattern'], RuleCriteriaKind::DeviceMatch->valueColumns());
        self::assertSame(['field', 'sort_type', 'propagate_changes', 'search_pattern', 'replace_pattern'], RuleCriteriaKind::TreeCreation->valueColumns());
    }

    public function testOperationsAndOperatorsKeepTheStoredNumbersAndShippedTexts(): void
    {
        self::assertSame(['', 'AND', 'OR', '(', ')'], array_map(static fn(RuleOperation $case): string => $case->label(), RuleOperation::cases()));
        self::assertSame(range(0, 4), array_map(static fn(RuleOperation $case): int => $case->value, RuleOperation::cases()));
        self::assertSame(range(0, 18), array_map(static fn(RuleOperator $case): int => $case->value, RuleOperator::cases()));
        // The texts are the msgids of $automation_op_array['display'], which the catalogs translate.
        $labels = array_map(static fn(RuleOperator $case): string => $case->label(), RuleOperator::cases());
        self::assertSame(['None', 'contains', 'does not contain'], array_slice($labels, 0, 3));
        self::assertSame(['matches regular expression', 'does not match regular expression'], array_slice($labels, 17));
        self::assertCount(19, array_unique($labels));
    }

    public function testASelectionCriterionKeepsItsValuesAndClearsThemForARightBracket(): void
    {
        $change = RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::Or, 'h.hostname', RuleOperator::Regexp, '^core');
        self::assertSame(['operation' => 2, 'field' => 'h.hostname', 'operator' => 17, 'pattern' => '^core'], $change->columns());
        self::assertSame('h.hostname', $change->field());
        self::assertSame(RuleCriteriaKind::DeviceMatch, $change->kind);

        $bracket = RuleCriterionChange::selection(RuleCriteriaKind::ObjectMatch, RuleOperation::RightBracket, 'h.hostname', RuleOperator::Contains, 'x');
        self::assertSame(['operation' => 4, 'field' => '', 'operator' => 0, 'pattern' => ''], $bracket->columns());
        self::assertSame(['operation' => 0, 'field' => '', 'operator' => 0, 'pattern' => ''], RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, '', RuleOperator::None, '')->columns());
        self::assertSame(255, mb_strlen((string) RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::None, '', RuleOperator::Contains, str_repeat('é', 255))->columns()['pattern']));
    }

    public function testAnInvalidSelectionCriterionNamesTheFieldToFix(): void
    {
        foreach ([
            ['field', "bad\nfield", 'Enter single-line text.'], ['field', "bad\x00", 'Enter single-line text.'], ['field', "bad\xff", 'Enter single-line text.'], ['field', str_repeat('x', 256), 'Enter at most %count% characters.'],
            ['pattern', "two\nlines", 'Enter single-line text.'], ['pattern', "\x7f", 'Enter single-line text.'], ['pattern', str_repeat('é', 256), 'Enter at most %count% characters.'],
        ] as [$field, $value, $message]) {
            try {
                RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::None, $field === 'field' ? $value : 'h.hostname', RuleOperator::Contains, $field === 'pattern' ? $value : '');
                self::fail('An invalid criterion was accepted.');
            } catch (RuleCriterionRejected $error) {
                self::assertSame([$field, $message], [$error->field, $error->getMessage()]);
            }
        }
        $this->expectException(\LogicException::class);
        RuleCriterionChange::selection(RuleCriteriaKind::TreeCreation, RuleOperation::None, '', RuleOperator::None, '');
    }

    public function testATreeCreationCriterionDropsTheReplacementOfAFixedString(): void
    {
        self::assertSame(
            ['field' => 'h.hostname', 'sort_type' => 2, 'propagate_changes' => 'on', 'search_pattern' => '^(.*)$', 'replace_pattern' => '${1}'],
            RuleCriterionChange::treeCreation('h.hostname', 2, true, '^(.*)$', '${1}')->columns()
        );
        self::assertSame(
            ['field' => '0', 'sort_type' => 0, 'propagate_changes' => '', 'search_pattern' => 'Header', 'replace_pattern' => ''],
            RuleCriterionChange::treeCreation('0', 0, false, 'Header', 'ignored')->columns()
        );
        self::assertSame(RuleCriteriaKind::TreeCreation, RuleCriterionChange::treeCreation('', 1, false, 'x', '')->kind);

        foreach ([['h.hostname', 5, 'x', 'sort_type'], ['h.hostname', -1, 'x', 'sort_type'], ['h.hostname', 1, '', 'search_pattern'], ['h.hostname', 1, str_repeat('x', 256), 'search_pattern']] as [$field, $sort, $search, $invalid]) {
            try {
                RuleCriterionChange::treeCreation($field, $sort, false, $search, '');
                self::fail('An invalid tree criterion was accepted.');
            } catch (RuleCriterionRejected $error) {
                self::assertSame($invalid, $error->field);
            }
        }
    }

    public function testRevisionsAndOrderDigestsFollowTheShownValues(): void
    {
        $row = ['id' => 5, 'rule_id' => 1, 'sequence' => 2, 'operation' => 0, 'field' => 'h.hostname', 'operator' => 1, 'pattern' => null];
        $revision = RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, $row);
        self::assertSame($revision, RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['sequence' => 9] + $row));
        self::assertNotSame($revision, RuleCriterion::revisionOf(RuleCriteriaKind::ObjectMatch, $row));
        self::assertNotSame($revision, RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ''] + $row));
        // A value that is not a scalar reads as empty rather than failing.
        self::assertSame(RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ''] + $row), RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ['x']] + $row));

        $order = RuleCriterion::orderOf([['id' => 1, 'sequence' => 1], ['id' => 2, 'sequence' => 2]]);
        self::assertNotSame($order, RuleCriterion::orderOf([['id' => 2, 'sequence' => 1], ['id' => 1, 'sequence' => 2]]));
        self::assertNotSame($order, RuleCriterion::orderOf([['id' => 1, 'sequence' => 1], ['id' => 2, 'sequence' => 3]]));
        self::assertSame(RuleCriterion::orderOf([['id' => 'x']]), RuleCriterion::orderOf([['sequence' => 'y']]));

        $criteria = new RuleCriteria([new RuleCriterion(4, 1, 1, ['field' => 'a'], 'r'), new RuleCriterion(9, 1, 2, [], 'r')], $order);
        self::assertSame([4, 9, 'a', ''], [$criteria->first(), $criteria->last(), $criteria->items[0]->value('field'), $criteria->items[1]->value('field')]);
    }

    public function testFieldChoicesKeepTheLegacyPrefixesAndTheTableOrder(): void
    {
        $choices = new DbalRuleFieldChoices($this->tables(), $this->createStub(RuleQueryFields::class));
        $graph = new RuleSummary(1, 'Rule');
        self::assertSame(['ht.name' => 'HT: name - string(64)', 'ht.class' => 'HT: class - string(40)', 'h.hostname' => 'H: hostname - string(100)', 'h.disabled' => 'H: disabled - string(2)'], $choices->choices(RuleCriteriaKind::DeviceMatch, $graph));

        // A tree rule offers graph columns only when its leaves are graphs (TREE_ITEM_TYPE_GRAPH is 2).
        $device = new RuleSummary(1, 'Devices', 3);
        $graphLeaf = new RuleSummary(2, 'Graphs', 2);
        self::assertSame(array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graph)), array_keys($choices->choices(RuleCriteriaKind::ObjectMatch, $device)));
        self::assertSame([0, ...array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graph))], array_keys($choices->choices(RuleCriteriaKind::TreeCreation, $device)));
        $objects = $choices->choices(RuleCriteriaKind::ObjectMatch, $graphLeaf);
        self::assertSame(['ht.name', 'ht.class', 'h.hostname', 'h.disabled', 'gt.name', 'gtg.title', 'gtg.title_cache'], array_keys($objects));
        self::assertSame('GTG: title_cache - varchar(255)', $objects['gtg.title_cache']);
        self::assertSame('GT: name - string(80)', $objects['gt.name']);
        self::assertSame([0, ...array_keys($objects)], array_keys($choices->choices(RuleCriteriaKind::TreeCreation, $graphLeaf)));
        // A graph rule's own kinds never offer the graph template columns, whatever the summary says.
        self::assertSame(['ht.name', 'ht.class', 'h.hostname', 'h.disabled'], array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graphLeaf)));
    }

    public function testTheGateReadsSubmittedFormDataDefensively(): void
    {
        $form = $this->createMock(FormInterface::class);
        $form->method('getData')->willReturn(['field' => 'h.hostname', 0 => 'ignored', 'operation' => RuleOperation::And, 'pattern' => 5]);
        $data = RuleCriteriaGate::data($form);
        self::assertSame(['field', 'operation', 'pattern'], array_keys($data));
        self::assertSame(['h.hostname', '', ''], [RuleCriteriaGate::field($data, 'field'), RuleCriteriaGate::field($data, 'operation'), RuleCriteriaGate::field($data, 'missing')]);
        self::assertSame('', RuleCriteriaGate::field($data, 'pattern'));

        $empty = $this->createMock(FormInterface::class);
        $empty->method('getData')->willReturn(null);
        $this->expectException(\UnexpectedValueException::class);
        RuleCriteriaGate::data($empty);
    }

    public function testGraphCreationFieldsAreNotTableColumns(): void
    {
        $xml = $this->createMock(RuleQueryFields::class);
        $xml->expects(self::once())->method('inputs')->with(8)->willReturn(['ifName' => 'ifName - Interface']);
        $choices = new DbalRuleFieldChoices($this->tables(), $xml);
        self::assertSame([], $choices->choices(RuleCriteriaKind::GraphCreation, new RuleSummary(1, 'No query')));
        self::assertSame(['ifName' => 'ifName - Interface'], $choices->choices(RuleCriteriaKind::GraphCreation, new RuleSummary(1, 'Rule', 0, 8)));
    }

    public function testGraphRuleWorkerReturnsOnlyInputAndBidirectionalFieldsOfTheSelectedQuery(): void
    {
        $dir = sys_get_temp_dir() . '/rule-query-fields-' . bin2hex(random_bytes(8));
        $root = dirname(__DIR__, 2);
        mkdir($dir . '/bin', 0700, true);
        mkdir($dir . '/include');
        mkdir($dir . '/lib');
        try {
            copy($root . '/bin/legacy-automation-rule-fields.php', $dir . '/bin/legacy-automation-rule-fields.php');
            copy($root . '/bin/worker-io.php', $dir . '/bin/worker-io.php');
            file_put_contents($dir . '/include/cli_check.php', '<?php function cacti_log(...$args) {}');
            file_put_contents($dir . '/lib/data_query.php', <<<'PHP'
                <?php
                function get_data_query_array($id) {
                    return $id === 9 ? ['fields' => [
                        'index' => ['direction' => 'input', 'name' => 'Index'],
                        'port' => ['direction' => 'input-output', 'name' => 'Port'],
                        'bytes' => ['direction' => 'output', 'name' => 'Bytes'],
                    ]] : [];
                }
                PHP);
            $run = static function (mixed $id) use ($dir): array {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY, $dir . '/bin/legacy-automation-rule-fields.php'], $dir, null, json_encode(['snmp_query_id' => $id], JSON_THROW_ON_ERROR));
                $process->run();
                return [$process->getExitCode(), json_decode(substr(trim($process->getOutput()), strlen('KADUPUL_AUTOMATION_RULE_FIELDS_RESULT=')), true, 8, JSON_THROW_ON_ERROR)];
            };
            self::assertSame([0, ['status' => 'ok', 'result' => ['query_id' => 9, 'fields' => ['index' => 'index - Index', 'port' => 'port - Port']]]], $run(9));
            self::assertSame([0, ['status' => 'ok', 'result' => ['query_id' => 10, 'fields' => []]]], $run(10));
            self::assertSame([1, ['status' => 'failed', 'result' => []]], $run('9'));
        } finally {
            foreach (['bin/legacy-automation-rule-fields.php', 'bin/worker-io.php', 'include/cli_check.php', 'lib/data_query.php'] as $file) {
                unlink($dir . '/' . $file);
            }
            foreach (['bin', 'include', 'lib'] as $subdir) {
                rmdir($dir . '/' . $subdir);
            }
            rmdir($dir);
        }
    }

    private function tables(): Connection
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash VARCHAR(32) NOT NULL, name VARCHAR(64) NOT NULL, class VARCHAR(40) NOT NULL)',
            'CREATE TABLE host (id INTEGER PRIMARY KEY, host_template_id INT NOT NULL, snmp_password VARCHAR(50), snmp_community VARCHAR(100), hostname VARCHAR(100) NOT NULL, disabled VARCHAR(2) NOT NULL)',
            'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash VARCHAR(32) NOT NULL, name VARCHAR(80) NOT NULL)',
        ] as $statement) {
            $database->executeStatement($statement);
        }
        return $database;
    }
}
