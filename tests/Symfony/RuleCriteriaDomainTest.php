<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RuleCriteriaDomain;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\RuleQueryFields;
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
use Symfony\Component\Form\FormInterface;

test('every kind names its tables and scope', function (): void {
    expect(array_combine(
        array_map(static fn(RuleCriteriaKind $kind): string => $kind->value, RuleCriteriaKind::cases()),
        array_map(static fn(RuleCriteriaKind $kind): array => [$kind->ruleTable(), $kind->itemTable(), $kind->matchType(), $kind->isGraphRule(), $kind->isSelection()], RuleCriteriaKind::cases()),
    ))->toBe([
        'device' => ['automation_graph_rules', 'automation_match_rule_items', 1, true, true],
        'graph' => ['automation_graph_rules', 'automation_graph_rule_items', null, true, true],
        'object' => ['automation_tree_rules', 'automation_match_rule_items', 3, false, true],
        'tree' => ['automation_tree_rules', 'automation_tree_rule_items', null, false, false],
    ])
        ->and(RuleCriteriaKind::DeviceMatch->valueColumns())->toBe(['operation', 'field', 'operator', 'pattern'])
        ->and(RuleCriteriaKind::TreeCreation->valueColumns())->toBe(['field', 'sort_type', 'propagate_changes', 'search_pattern', 'replace_pattern']);
});

test('operations and operators keep the stored numbers and shipped texts', function (): void {
    expect(array_map(static fn(RuleOperation $case): string => $case->label(), RuleOperation::cases()))->toBe(['', 'AND', 'OR', '(', ')'])
        ->and(array_map(static fn(RuleOperation $case): int => $case->value, RuleOperation::cases()))->toBe(range(0, 4))
        ->and(array_map(static fn(RuleOperator $case): int => $case->value, RuleOperator::cases()))->toBe(range(0, 18));
    // The texts are the msgids of $automation_op_array['display'], which the catalogs translate.
    $labels = array_map(static fn(RuleOperator $case): string => $case->label(), RuleOperator::cases());
    expect(array_slice($labels, 0, 3))->toBe(['None', 'contains', 'does not contain'])
        ->and(array_slice($labels, 17))->toBe(['matches regular expression', 'does not match regular expression'])
        ->and(array_unique($labels))->toHaveCount(19);
});

test('a selection criterion keeps its values and clears them for a right bracket', function (): void {
    $change = RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::Or, 'h.hostname', RuleOperator::Regexp, '^core');
    expect($change->columns())->toBe(['operation' => 2, 'field' => 'h.hostname', 'operator' => 17, 'pattern' => '^core'])
        ->and($change->field())->toBe('h.hostname')
        ->and($change->kind)->toBe(RuleCriteriaKind::DeviceMatch);

    $bracket = RuleCriterionChange::selection(RuleCriteriaKind::ObjectMatch, RuleOperation::RightBracket, 'h.hostname', RuleOperator::Contains, 'x');
    expect($bracket->columns())->toBe(['operation' => 4, 'field' => '', 'operator' => 0, 'pattern' => ''])
        ->and(RuleCriterionChange::selection(RuleCriteriaKind::GraphCreation, RuleOperation::None, '', RuleOperator::None, '')->columns())->toBe(['operation' => 0, 'field' => '', 'operator' => 0, 'pattern' => ''])
        ->and(mb_strlen((string) RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::None, '', RuleOperator::Contains, str_repeat('é', 255))->columns()['pattern']))->toBe(255);
});

test('an invalid selection criterion names the field to fix', function (): void {
    foreach ([
        ['field', "bad\nfield", 'Enter single-line text.'], ['field', "bad\x00", 'Enter single-line text.'], ['field', "bad\xff", 'Enter single-line text.'], ['field', str_repeat('x', 256), 'Enter at most %count% characters.'],
        ['pattern', "two\nlines", 'Enter single-line text.'], ['pattern', "\x7f", 'Enter single-line text.'], ['pattern', str_repeat('é', 256), 'Enter at most %count% characters.'],
    ] as [$field, $value, $message]) {
        expect(fn() => RuleCriterionChange::selection(RuleCriteriaKind::DeviceMatch, RuleOperation::None, $field === 'field' ? $value : 'h.hostname', RuleOperator::Contains, $field === 'pattern' ? $value : ''))->toThrow(function (RuleCriterionRejected $error) use (&$field, &$message): void {
            expect([$error->field, $error->getMessage()])->toBe([$field, $message]);
        }, message: 'An invalid criterion was accepted.');
    }
    $this->expectException(\LogicException::class);
    RuleCriterionChange::selection(RuleCriteriaKind::TreeCreation, RuleOperation::None, '', RuleOperator::None, '');
});

test('a tree creation criterion drops the replacement of a fixed string', function (): void {
    expect(RuleCriterionChange::treeCreation('h.hostname', 2, true, '^(.*)$', '${1}')->columns())->toBe(['field' => 'h.hostname', 'sort_type' => 2, 'propagate_changes' => 'on', 'search_pattern' => '^(.*)$', 'replace_pattern' => '${1}'])
        ->and(RuleCriterionChange::treeCreation('0', 0, false, 'Header', 'ignored')->columns())->toBe(['field' => '0', 'sort_type' => 0, 'propagate_changes' => '', 'search_pattern' => 'Header', 'replace_pattern' => ''])
        ->and(RuleCriterionChange::treeCreation('', 1, false, 'x', '')->kind)->toBe(RuleCriteriaKind::TreeCreation);

    foreach ([['h.hostname', 5, 'x', 'sort_type'], ['h.hostname', -1, 'x', 'sort_type'], ['h.hostname', 1, '', 'search_pattern'], ['h.hostname', 1, str_repeat('x', 256), 'search_pattern']] as [$field, $sort, $search, $invalid]) {
        expect(fn() => RuleCriterionChange::treeCreation($field, $sort, false, $search, ''))->toThrow(function (RuleCriterionRejected $error) use (&$invalid): void {
            expect($error->field)->toBe($invalid);
        }, message: 'An invalid tree criterion was accepted.');
    }
});

test('revisions and order digests follow the shown values', function (): void {
    $row = ['id' => 5, 'rule_id' => 1, 'sequence' => 2, 'operation' => 0, 'field' => 'h.hostname', 'operator' => 1, 'pattern' => null];
    $revision = RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, $row);
    expect(RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['sequence' => 9] + $row))->toBe($revision)
        ->and(RuleCriterion::revisionOf(RuleCriteriaKind::ObjectMatch, $row))->not->toBe($revision)
        ->and(RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ''] + $row))->not->toBe($revision);
    // A value that is not a scalar reads as empty rather than failing.
    expect(RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ['x']] + $row))->toBe(RuleCriterion::revisionOf(RuleCriteriaKind::DeviceMatch, ['pattern' => ''] + $row));

    $order = RuleCriterion::orderOf([['id' => 1, 'sequence' => 1], ['id' => 2, 'sequence' => 2]]);
    expect(RuleCriterion::orderOf([['id' => 2, 'sequence' => 1], ['id' => 1, 'sequence' => 2]]))->not->toBe($order)
        ->and(RuleCriterion::orderOf([['id' => 1, 'sequence' => 1], ['id' => 2, 'sequence' => 3]]))->not->toBe($order)
        ->and(RuleCriterion::orderOf([['sequence' => 'y']]))->toBe(RuleCriterion::orderOf([['id' => 'x']]));

    $criteria = new RuleCriteria([new RuleCriterion(4, 1, 1, ['field' => 'a'], 'r'), new RuleCriterion(9, 1, 2, [], 'r')], $order);
    expect([$criteria->first(), $criteria->last(), $criteria->items[0]->value('field'), $criteria->items[1]->value('field')])->toBe([4, 9, 'a', '']);
});

test('field choices keep the legacy prefixes and the table order', function (): void {
    $choices = new DbalRuleFieldChoices(tables(), $this->createStub(RuleQueryFields::class));
    $graph = new RuleSummary(1, 'Rule');
    expect($choices->choices(RuleCriteriaKind::DeviceMatch, $graph))->toBe(['ht.name' => 'HT: name - string(64)', 'ht.class' => 'HT: class - string(40)', 'h.hostname' => 'H: hostname - string(100)', 'h.disabled' => 'H: disabled - string(2)']);

    // A tree rule offers graph columns only when its leaves are graphs (TREE_ITEM_TYPE_GRAPH is 2).
    $device = new RuleSummary(1, 'Devices', 3);
    $graphLeaf = new RuleSummary(2, 'Graphs', 2);
    expect(array_keys($choices->choices(RuleCriteriaKind::ObjectMatch, $device)))->toBe(array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graph)))
        ->and(array_keys($choices->choices(RuleCriteriaKind::TreeCreation, $device)))->toBe([0, ...array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graph))]);
    $objects = $choices->choices(RuleCriteriaKind::ObjectMatch, $graphLeaf);
    expect(array_keys($objects))->toBe(['ht.name', 'ht.class', 'h.hostname', 'h.disabled', 'gt.name', 'gtg.title', 'gtg.title_cache'])
        ->and($objects['gtg.title_cache'])->toBe('GTG: title_cache - varchar(255)')
        ->and($objects['gt.name'])->toBe('GT: name - string(80)')
        ->and(array_keys($choices->choices(RuleCriteriaKind::TreeCreation, $graphLeaf)))->toBe([0, ...array_keys($objects)]);
    // A graph rule's own kinds never offer the graph template columns, whatever the summary says.
    expect(array_keys($choices->choices(RuleCriteriaKind::DeviceMatch, $graphLeaf)))->toBe(['ht.name', 'ht.class', 'h.hostname', 'h.disabled']);
});

test('the gate reads submitted form data defensively', function (): void {
    $form = $this->createMock(FormInterface::class);
    $form->method('getData')->willReturn(['field' => 'h.hostname', 0 => 'ignored', 'operation' => RuleOperation::And, 'pattern' => 5]);
    $data = RuleCriteriaGate::data($form);
    expect(array_keys($data))->toBe(['field', 'operation', 'pattern'])
        ->and([RuleCriteriaGate::field($data, 'field'), RuleCriteriaGate::field($data, 'operation'), RuleCriteriaGate::field($data, 'missing')])->toBe(['h.hostname', '', ''])
        ->and(RuleCriteriaGate::field($data, 'pattern'))->toBe('');

    $empty = $this->createMock(FormInterface::class);
    $empty->method('getData')->willReturn(null);
    $this->expectException(\UnexpectedValueException::class);
    RuleCriteriaGate::data($empty);
});

test('graph creation fields are not table columns', function (): void {
    $xml = $this->createMock(RuleQueryFields::class);
    $xml->expects($this->once())->method('inputs')->with(8)->willReturn(['ifName' => 'ifName - Interface']);
    $choices = new DbalRuleFieldChoices(tables(), $xml);
    expect($choices->choices(RuleCriteriaKind::GraphCreation, new RuleSummary(1, 'No query')))->toBe([])
        ->and($choices->choices(RuleCriteriaKind::GraphCreation, new RuleSummary(1, 'Rule', 0, 8)))->toBe(['ifName' => 'ifName - Interface']);
});

test('graph rule worker returns only input and bidirectional fields of the selected query', function (): void {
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
        expect($run(9))->toBe([0, ['status' => 'ok', 'result' => ['query_id' => 9, 'fields' => ['index' => 'index - Index', 'port' => 'port - Port']]]])
            ->and($run(10))->toBe([0, ['status' => 'ok', 'result' => ['query_id' => 10, 'fields' => []]]])
            ->and($run('9'))->toBe([1, ['status' => 'failed', 'result' => []]]);
    } finally {
        foreach (['bin/legacy-automation-rule-fields.php', 'bin/worker-io.php', 'include/cli_check.php', 'lib/data_query.php'] as $file) {
            unlink($dir . '/' . $file);
        }
        foreach (['bin', 'include', 'lib'] as $subdir) {
            rmdir($dir . '/' . $subdir);
        }
        rmdir($dir);
    }
});

function tables(): Connection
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
