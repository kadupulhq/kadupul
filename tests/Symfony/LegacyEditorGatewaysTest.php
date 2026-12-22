<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\GraphValuesRejected;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateGraphEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataTemplateEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphCreationGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphTemplateEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphTemplateItemEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyTreeNodeEditor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * The handoff from the editor gateways to their workers, with a stub worker in a temporary
 * project directory: what is asked, what each answer becomes and what is audited.
 */
final class LegacyEditorGatewaysTest extends TestCase
{
    private const array SCRIPTS = [
        'legacy-data-source-editor.php' => 'KADUPUL_DATA_SOURCE_RESULT',
        'legacy-graph-editor.php' => 'KADUPUL_GRAPH_EDITOR_RESULT',
        'legacy-graph-create.php' => 'KADUPUL_GRAPH_CREATE_RESULT',
        'legacy-aggregate-graph-editor.php' => 'KADUPUL_AGGREGATE_GRAPH_RESULT',
        'legacy-tree-nodes.php' => 'KADUPUL_TREE_NODE_RESULT',
        'legacy-data-template-editor.php' => LegacyDataTemplateEditorGateway::MARKER,
        'legacy-graph-template-editor.php' => LegacyGraphTemplateEditorGateway::MARKER,
    ];

    /**
     * Answers with answer.json: the status and result, and, for a worker that misbehaves, what replaces
     * parts of its frame or the whole line, its exit status and the seconds it takes.
     */
    private const string WORKER = <<<'PHP'
        <?php
        $c = json_decode(stream_get_contents(STDIN), true);
        $dir = dirname(__DIR__);
        file_put_contents($dir . '/asked.json', json_encode($c));
        $a = json_decode(file_get_contents($dir . '/answer.json'), true);
        sleep($a['seconds'] ?? 0);
        echo $a['line'] ?? '%s=' . json_encode(($a['frame'] ?? []) + ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'],
            'status' => $a['status'], 'result' => (object) $a['result']]), PHP_EOL;
        exit($a['exit'] ?? 0);
        PHP;

    private string $directory = '';

    /** @var list<array{string, string, string, string, string}> action, target type, target, decision, outcome */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-editor-gateways-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/bin', 0o700, true);
        foreach (self::SCRIPTS as $script => $marker) {
            file_put_contents($this->directory . '/bin/' . $script, sprintf(self::WORKER, $marker));
        }
        $this->audited = [];
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->directory . '/bin/*') ?: []), ...(glob($this->directory . '/*.json') ?: [])] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/bin');
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string, list<mixed>, array<string, mixed>, string, int, string, string, string}> */
    public static function changes(): iterable
    {
        $revision = str_repeat('a', 64);
        yield 'data source RRD add' => [LegacyDataSourceEditorGateway::class, 'addRrdItem', [1, 7, $revision], ['rrd_id' => 3], 'rrd_add', 7, 'data_source.rrd_add', 'graphing.data_source', '7'];
        yield 'data source RRD remove' => [LegacyDataSourceEditorGateway::class, 'removeRrdItem', [1, 7, 3, $revision], [], 'rrd_remove', 7, 'data_source.rrd_remove', 'graphing.data_source', '7:3'];
        yield 'data source enable' => [LegacyDataSourceEditorGateway::class, 'toggleActive', [1, 7, true, $revision], [], 'toggle', 7, 'data_source.enable', 'graphing.data_source', '7'];
        yield 'data source disable' => [LegacyDataSourceEditorGateway::class, 'toggleActive', [1, 7, false, $revision], [], 'toggle', 7, 'data_source.disable', 'graphing.data_source', '7'];
        yield 'data source action' => [LegacyDataSourceEditorGateway::class, 'apply', [1, 'delete', [7 => $revision]], [], 'apply', 0, 'data_source.delete', 'graphing.data_source', '7'];
        yield 'graph item save' => [LegacyGraphEditorGateway::class, 'saveItem', [1, 7, 3, [], $revision], ['item_ids' => [3]], 'save_item', 7, 'graph.item_save', 'graphing.graph', '7:3'];
        yield 'graph item move' => [LegacyGraphEditorGateway::class, 'moveItem', [1, 7, 3, 'up', $revision], [], 'move_item', 7, 'graph.item_move', 'graphing.graph', '7:3'];
        yield 'graph item remove' => [LegacyGraphEditorGateway::class, 'removeItem', [1, 7, 3, $revision], [], 'remove_item', 7, 'graph.item_remove', 'graphing.graph', '7:3'];
        yield 'graph action' => [LegacyGraphEditorGateway::class, 'apply', [1, 'duplicate', [7 => $revision]], [], 'apply', 0, 'graph.duplicate', 'graphing.graph', '7'];
        yield 'data query reload' => [LegacyGraphCreationGateway::class, 'reloadQuery', [1, 7, 3], ['reloaded' => true], 'reload_query', 7, 'graph_creation.reload_query', 'graphing.graph_creation', '7:3'];
        yield 'creation preference' => [LegacyGraphCreationGateway::class, 'savePreference', [1, GraphCreationPreference::query(2, 4)], [], 'preference', 0, 'graph_creation.preference', 'graphing.graph_creation', '1'];
        yield 'aggregate action' => [LegacyAggregateGraphEditorGateway::class, 'apply', [1, 'associate', [7 => $revision], ['aggregate_id' => 9]], [], 'apply', 9, 'aggregate_graph.associate', 'graphing.aggregate_graph', '7'];
        yield 'aggregate save' => [LegacyAggregateGraphEditorGateway::class, 'save', [1, 7, self::aggregateEdit(), $revision], ['id' => 7, 'changed' => true], 'save', 7, 'aggregate_graph.save', 'graphing.aggregate_graph', '7'];
        $template = LegacyDataTemplateEditorGateway::class;
        $selection = new DataTemplateSelection([7 => $revision]);
        yield 'data template save' => [$template, 'save', [1, 7, self::templateEdit(), $revision], ['id' => 7, 'rrd_id' => 70], 'save', 7, 'data-template.save', 'data-template', '7'];
        yield 'data template RRD add' => [$template, 'addRrdItem', [1, 7, $revision], ['rrd_id' => 71], 'rrd_add', 7, 'data-template.rrd-add', 'data-template', '7'];
        yield 'data template RRD remove' => [$template, 'removeRrdItem', [1, 7, 71, $revision], ['item' => 71], 'rrd_remove', 7, 'data-template.rrd-remove', 'data-template', '7:71'];
        yield 'data template delete' => [$template, 'delete', [1, $selection], [], 'delete', 0, 'data-template.delete', 'data-template', '7'];
        yield 'data template duplicate' => [$template, 'duplicate', [1, $selection, '<template_title> (1)'], ['ids' => [8]], 'duplicate', 0, 'data-template.duplicate', 'data-template', '7'];
        yield 'data template profile' => [$template, 'changeProfile', [1, $selection, 2], [], 'change_profile', 0, 'data-template.change-profile', 'data-template', '7'];
        yield 'graph template item save' => [LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 3, self::itemEdit(), $revision], ['item' => 3], 'item_save', 7, 'graph-template.item-save', 'graph-template', '7:3'];
    }

    /**
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('changes')]
    public function testAChangeIsAskedOnceAndAuditedByItsOutcome(string $gateway, string $method, array $arguments, array $result, string $action, int $id, string $event, string $type, string $target): void
    {
        $this->answer('ok', $result);
        $this->gateway($gateway)->{$method}(...$arguments);
        $asked = $this->asked();
        self::assertSame([1, $action, $id], [$asked['actor'], $asked['action'], $asked['id']]);
        self::assertSame([[$event, $type, $target, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]], $this->audited);

        foreach (['denied' => [AuditEvent::DENIED, AuditEvent::DENIED], 'broken' => [AuditEvent::ALLOWED, AuditEvent::FAILED]] as $status => $expected) {
            $this->audited = [];
            $this->answer($status, []);
            try {
                $this->gateway($gateway)->{$method}(...$arguments);
                self::fail($status . ' was accepted');
            } catch (\RuntimeException) {
                self::assertSame([[$event, $type, $target, ...$expected]], $this->audited, $status);
            }
        }
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, array<string, mixed>, string, string, string, string}> */
    public static function creations(): iterable
    {
        $revision = str_repeat('a', 64);
        $saved = ['changed' => true, 'untemplated_step' => false, 'host_id' => 7];
        yield 'data source' => [LegacyDataSourceEditorGateway::class, 'save', [1, 0, new DataSourceEdit(4, 7, 0, false, [], [], []), $revision], ['id' => 55] + $saved, 'data_source.create', 'graphing.data_source', '55', '0'];
        yield 'graph' => [LegacyGraphEditorGateway::class, 'save', [1, 0, new GraphEdit('4', 7, false, [], []), $revision], ['id' => 102] + $saved, 'graph.create', 'graphing.graph', '102', '0'];
        yield 'graph item' => [LegacyGraphEditorGateway::class, 'saveItem', [1, 7, 0, [], $revision], ['item_ids' => [3]], 'graph.item_create', 'graphing.graph', '7:3', '7:0'];
        yield 'data template' => [LegacyDataTemplateEditorGateway::class, 'save', [1, 0, self::templateEdit(), null], ['id' => 55, 'rrd_id' => 70], 'data-template.save', 'data-template', '55', 'new'];
        yield 'graph template item' => [LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 0, self::itemEdit(), $revision], ['item' => 3], 'graph-template.item-save', 'graph-template', '7:3', '7:new'];
        // The worker counts the graphs it made and names none, so the Device stays the target.
        yield 'graphs for a device' => [LegacyGraphCreationGateway::class, 'create', [1, 7, [4], []], ['created' => 2, 'prompts' => []], 'graph_creation.create', 'graphing.graph_creation', '7', '7'];
    }

    /**
     * A create is recorded for the record it made, which only the worker's answer names; a
     * create that fails or is refused has none and keeps what was asked for.
     *
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('creations')]
    public function testACreateIsAuditedForTheRecordItMade(string $gateway, string $method, array $arguments, array $result, string $event, string $type, string $made, string $asked): void
    {
        $this->answer('ok', $result);
        $this->gateway($gateway)->{$method}(...$arguments);
        self::assertSame([[$event, $type, $made, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]], $this->audited);

        foreach (['denied' => [AuditEvent::DENIED, AuditEvent::DENIED], 'broken' => [AuditEvent::ALLOWED, AuditEvent::FAILED]] as $status => $expected) {
            $this->audited = [];
            $this->answer($status, []);
            try {
                $this->gateway($gateway)->{$method}(...$arguments);
                self::fail($status . ' was accepted');
            } catch (\RuntimeException) {
                self::assertSame([[$event, $type, $asked, ...$expected]], $this->audited, $status);
            }
        }
    }

    public function testEveryItemOfALegendIsAudited(): void
    {
        $this->answer('ok', ['item_ids' => [101, 102, 103]]);

        self::assertSame(103, $this->gateway(LegacyGraphEditorGateway::class)->saveItem(1, 7, 0, [], str_repeat('a', 64)));
        self::assertSame(
            array_map(static fn(string $item): array => ['graph.item_create', 'graphing.graph', $item, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED], ['7:101', '7:102', '7:103']),
            $this->audited,
        );
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, array<string, mixed>}> */
    public static function stepsThatWriteNothing(): iterable
    {
        $revision = str_repeat('a', 64);
        $chosen = ['id' => 0, 'changed' => false, 'untemplated_step' => true, 'host_id' => 7];
        yield 'choosing what a data source is built from' => [LegacyDataSourceEditorGateway::class, 'save', [1, 0, new DataSourceEdit(0, 7, 0, false, [], [], []), $revision], $chosen];
        yield 'choosing what a graph is built from' => [LegacyGraphEditorGateway::class, 'save', [1, 0, new GraphEdit('0', 7, false, [], []), $revision], $chosen];
        yield 'asking for the values graph creation needs' => [LegacyGraphCreationGateway::class, 'create', [1, 7, [4], []], ['created' => 0, 'prompts' => [['key' => 'g_0_4_title', 'label' => 'Graph Title', 'value' => '']]]];
    }

    /**
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('stepsThatWriteNothing')]
    public function testAStepThatWritesNothingIsNotAuditedAsACreate(string $gateway, string $method, array $arguments, array $result): void
    {
        $this->answer('ok', $result);
        $this->gateway($gateway)->{$method}(...$arguments);

        self::assertNotSame([], $this->asked());
        self::assertSame([], $this->audited);
    }

    public function testTheValuesNewGraphsAsksForKeepTheirKindAndChoices(): void
    {
        $this->answer('ok', ['created' => 0, 'prompts' => [
            ['key' => 'gi_0_4_8_color_id', 'label' => 'Color', 'kind' => 'choice', 'value' => 9, 'choices' => ['0' => 'None', '9' => 'Red', '10' => ['no label']], 'max_length' => null],
            ['key' => 'g_0_4_title', 'label' => 'Title', 'kind' => 'unknown', 'value' => 'Memory', 'choices' => 'none', 'max_length' => 255],
            ['key' => 'g_0_4_auto_scale', 'label' => 'Auto Scale', 'kind' => 'checkbox', 'value' => ['on']],
            ['key' => 'c_0_4_3_9', 'label' => 'Community', 'kind' => 'credential', 'value' => 'never shown', 'choices' => [], 'max_length' => null, 'stored' => true],
            ['label' => 'Without a key'],
        ]]);
        self::assertSame(['created' => 0, 'prompts' => [
            ['key' => 'gi_0_4_8_color_id', 'label' => 'Color', 'kind' => 'choice', 'value' => '9', 'choices' => [0 => 'None', 9 => 'Red'], 'max_length' => null, 'stored' => false],
            ['key' => 'g_0_4_title', 'label' => 'Title', 'kind' => 'text', 'value' => 'Memory', 'choices' => [], 'max_length' => 255, 'stored' => false],
            ['key' => 'g_0_4_auto_scale', 'label' => 'Auto Scale', 'kind' => 'checkbox', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => false],
            ['key' => 'c_0_4_3_9', 'label' => 'Community', 'kind' => 'credential', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => true],
        ]], $this->gateway(LegacyGraphCreationGateway::class)->create(1, 7, [4], []));
    }

    public function testRefusedValuesComeWithWhatToAskAgainAndAreAuditedAsAFailure(): void
    {
        $prompt = ['key' => 'c_0_4_3_9', 'label' => 'Community', 'kind' => 'credential', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => true];
        $this->answer('rejected', ['message' => 'Unable to create Graphs with the submitted values.', 'prompts' => [['value' => 'never shown'] + $prompt, 'no prompt'], 'refused' => ['g_0_4_title', 7], 'retype' => ['c_0_4_3_9', null]]);
        try {
            $this->gateway(LegacyGraphCreationGateway::class)->create(1, 7, [4], [], ['c_0_4_3_9' => '?'], true);
            self::fail('The refusal was accepted');
        } catch (GraphValuesRejected $error) {
            self::assertSame(['Unable to create Graphs with the submitted values.', [$prompt], ['g_0_4_title'], ['c_0_4_3_9']], [$error->getMessage(), $error->prompts, $error->refused, $error->retype]);
        }
        self::assertSame([['graph_creation.create', 'graphing.graph_creation', '7', AuditEvent::ALLOWED, AuditEvent::FAILED]], $this->audited);
    }

    public function testADataQueryThatWasNotRunIsNoChange(): void
    {
        $gateway = $this->gateway(LegacyGraphCreationGateway::class);
        $this->answer('ok', ['reloaded' => false]);
        self::assertSame([false, []], [$gateway->reloadQuery(1, 7, 3), $this->audited]);
        $this->answer('ok', ['reloaded' => true]);
        self::assertTrue($gateway->reloadQuery(1, 7, 3));
        $this->answer('ok', ['reloaded' => 3]);
        $this->expectExceptionMessage('Data Query run could not be verified.');
        $gateway->reloadQuery(1, 7, 3);
    }

    public function testACreationWithoutACountIsNotConfirmed(): void
    {
        $this->answer('ok', ['prompts' => []]);
        $this->expectExceptionMessage('Graph creation outcome could not be verified.');
        $this->gateway(LegacyGraphCreationGateway::class)->create(1, 7, [4], []);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function bulkActions(): iterable
    {
        yield 'data source' => [LegacyDataSourceEditorGateway::class, 'data_source.delete'];
        yield 'graph' => [LegacyGraphEditorGateway::class, 'graph.delete'];
        yield 'aggregate graph' => [LegacyAggregateGraphEditorGateway::class, 'aggregate_graph.delete'];
    }

    /** @param class-string $gateway */
    #[DataProvider('bulkActions')]
    public function testABulkActionIsAuditedForEveryRecord(string $gateway, string $event): void
    {
        $this->answer('ok', []);
        $this->gateway($gateway)->apply(1, 'delete', [7 => str_repeat('a', 64), 8 => str_repeat('b', 64)]);

        self::assertSame([[$event, '7', AuditEvent::SUCCEEDED], [$event, '8', AuditEvent::SUCCEEDED]], array_map(
            static fn(array $record): array => [$record[0], $record[2], $record[4]],
            $this->audited,
        ));
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, array<string, mixed>, string, string, string}> */
    public static function unprovenChanges(): iterable
    {
        $revision = str_repeat('a', 64);
        $selection = new DataTemplateSelection([7 => $revision]);
        foreach ([
            'data source RRD add' => [LegacyDataSourceEditorGateway::class, 'addRrdItem', [1, 7, $revision], 'data_source.rrd_add', 'graphing.data_source', '7', [
                'no item' => [], 'an item that is no id' => ['rrd_id' => 0]]],
            'data source save' => [LegacyDataSourceEditorGateway::class, 'save', [1, 7, new DataSourceEdit(4, 7, 0, false, [], [], []), $revision], 'data_source.save', 'graphing.data_source', '7', [
                'no record' => ['changed' => true], 'not whether it changed' => ['id' => 7, 'changed' => 1]]],
            'graph item save' => [LegacyGraphEditorGateway::class, 'saveItem', [1, 7, 0, [], $revision], 'graph.item_create', 'graphing.graph', '7:0', [
                'no items' => [], 'an empty list' => ['item_ids' => []], 'one that is no id' => ['item_ids' => [101, 0]], 'an id as text' => ['item_ids' => ['101']]]],
            'graph creation' => [LegacyGraphCreationGateway::class, 'create', [1, 7, [4], []], 'graph_creation.create', 'graphing.graph_creation', '7', [
                'no count' => ['prompts' => []], 'no prompts' => ['created' => 1]]],
            'aggregate save' => [LegacyAggregateGraphEditorGateway::class, 'save', [1, 7, self::aggregateEdit(), $revision], 'aggregate_graph.save', 'graphing.aggregate_graph', '7', [
                'another graph' => ['id' => 8, 'changed' => true], 'not whether it changed' => ['id' => 7]]],
            'data template save' => [LegacyDataTemplateEditorGateway::class, 'save', [1, 7, self::templateEdit(), $revision], 'data-template.save', 'data-template', '7', [
                'no template' => ['rrd_id' => 70], 'another template' => ['id' => 8, 'rrd_id' => 70], 'no item' => ['id' => 7], 'an item that is no id' => ['id' => 7, 'rrd_id' => 0]]],
            'data template create' => [LegacyDataTemplateEditorGateway::class, 'save', [1, 0, self::templateEdit(), null], 'data-template.save', 'data-template', 'new', [
                'an id that is none' => ['id' => 0, 'rrd_id' => 70]]],
            'data template RRD add' => [LegacyDataTemplateEditorGateway::class, 'addRrdItem', [1, 7, $revision], 'data-template.rrd-add', 'data-template', '7', [
                'no item' => [], 'an item that is no id' => ['rrd_id' => 0]]],
            'data template RRD remove' => [LegacyDataTemplateEditorGateway::class, 'removeRrdItem', [1, 7, 71, $revision], 'data-template.rrd-remove', 'data-template', '7:71', [
                'no item' => [], 'another item' => ['item' => 70]]],
            'data template duplicate' => [LegacyDataTemplateEditorGateway::class, 'duplicate', [1, $selection, '<template_title> (1)'], 'data-template.duplicate', 'data-template', '7', [
                'no copies' => [], 'not a list' => ['ids' => ['a' => 8]], 'more copies than templates' => ['ids' => [8, 9]], 'a copy that is no id' => ['ids' => [0]]]],
            'graph template item save' => [LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 3, self::itemEdit(), $revision], 'graph-template.item-save', 'graph-template', '7:3', [
                'no item' => [], 'another item' => ['item' => 4]]],
            'graph template item create' => [LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 0, self::itemEdit(), $revision], 'graph-template.item-save', 'graph-template', '7:new', [
                'an id that is none' => ['item' => 0]]],
        ] as $name => [$gateway, $method, $arguments, $event, $type, $target, $answers]) {
            foreach ($answers as $answer => $result) {
                yield "$name names $answer" => [$gateway, $method, $arguments, $result, $event, $type, $target];
            }
        }
    }

    /**
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('unprovenChanges')]
    public function testAnAnswerThatDoesNotProveTheChangeIsNotASuccess(string $gateway, string $method, array $arguments, array $result, string $event, string $type, string $target): void
    {
        $this->answer('ok', $result);
        try {
            $this->gateway($gateway)->{$method}(...$arguments);
            self::fail('The answer was accepted.');
        } catch (\RuntimeException $error) {
            self::assertMatchesRegularExpression('/outcome (is unknown|could not be verified)/', $error->getMessage());
        }
        self::assertSame([[$event, $type, $target, AuditEvent::ALLOWED, AuditEvent::FAILED]], $this->audited);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function untrustedWorkers(): iterable
    {
        yield 'another account' => [['frame' => ['actor' => 2]], 'Operation outcome could not be verified.'];
        yield 'another action' => [['frame' => ['action' => 'find']], 'Operation outcome could not be verified.'];
        yield 'another record' => [['frame' => ['request_id' => 8]], 'Operation outcome could not be verified.'];
        yield 'an earlier request' => [['frame' => ['nonce' => str_repeat('0', 32)]], 'Operation outcome could not be verified.'];
        yield 'a result that is no record' => [['frame' => ['result' => 'done']], 'Operation outcome could not be verified.'];
        yield 'no answer' => [['line' => 'PHP Fatal error: out of memory'], 'Operation outcome is unknown. Reload before retrying.'];
        yield 'an answer cut short' => [['line' => '%s={"actor":1,"action"}'], 'Operation outcome is unknown. Reload before retrying.'];
        yield 'success and a failed exit' => [['exit' => 1], 'Operation failed. Reload before retrying.'];
    }

    /** @param array<string, mixed> $worker */
    #[DataProvider('untrustedWorkers')]
    public function testAnAnswerThatIsNotThisRequestsOwnConfirmsNothing(array $worker, string $message): void
    {
        $revision = str_repeat('a', 64);
        foreach ([
            ['legacy-data-template-editor.php', LegacyDataTemplateEditorGateway::class, 'save', [1, 7, self::templateEdit(), $revision], ['id' => 7, 'rrd_id' => 70]],
            ['legacy-graph-template-editor.php', LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 3, self::itemEdit(), $revision], ['item' => 3]],
            ['legacy-data-source-editor.php', LegacyDataSourceEditorGateway::class, 'addRrdItem', [1, 7, $revision], ['rrd_id' => 3]],
        ] as [$script, $gateway, $method, $arguments, $result]) {
            $this->audited = [];
            $this->answer('ok', $result, isset($worker['line']) ? ['line' => sprintf($worker['line'], self::SCRIPTS[$script])] : $worker);
            try {
                $this->gateway($gateway)->{$method}(...$arguments);
                self::fail('The answer was accepted by ' . $gateway);
            } catch (\RuntimeException $error) {
                self::assertSame($message, $error->getMessage(), $gateway);
            }
            self::assertSame([AuditEvent::FAILED], array_column($this->audited, 4), $gateway);
        }
    }

    public function testAWorkerThatNeverAnswersIsStopped(): void
    {
        $this->answer('ok', [], ['seconds' => 30]);
        foreach ([[LegacyDataTemplateEditorGateway::class, 'find', [1, 7]], [LegacyGraphTemplateItemEditorGateway::class, 'findItem', [1, 7, 3]]] as [$gateway, $method, $arguments]) {
            $started = microtime(true);
            try {
                $this->gateway($gateway, 0.5)->{$method}(...$arguments);
                self::fail('A worker without an answer was accepted by ' . $gateway);
            } catch (ProcessTimedOutException) {
                self::assertLessThan(10.0, microtime(true) - $started, $gateway);
            }
        }
    }

    public function testTheTemplateWorkersAreSentTheEditAndTheRevisionsShown(): void
    {
        [$first, $second] = [str_repeat('a', 64), str_repeat('b', 64)];
        $selection = new DataTemplateSelection([8 => $second, 7 => $first]);
        $revisions = [7 => $first, 8 => $second];
        $template = LegacyDataTemplateEditorGateway::class;
        foreach ([
            [$template, 'save', [1, 7, self::templateEdit(), $first], ['id' => 7, 'rrd_id' => 70], ['id' => 7, 'rrd_id' => 70], ['settings' => self::templateEdit()->toArray(), 'revision' => $first]],
            [$template, 'addRrdItem', [1, 7, $first], ['rrd_id' => 71], 71, ['revision' => $first]],
            [$template, 'removeRrdItem', [1, 7, 71, $first], ['item' => 71], null, ['item' => 71, 'revision' => $first]],
            [$template, 'delete', [1, $selection], [], null, ['revisions' => $revisions]],
            [$template, 'duplicate', [1, $selection, 'Copy of <template_title>'], ['ids' => [18, 19]], [18, 19], ['revisions' => $revisions, 'title_format' => 'Copy of <template_title>']],
            [$template, 'changeProfile', [1, $selection, 2], [], null, ['revisions' => $revisions, 'profile_id' => 2]],
            [LegacyGraphTemplateItemEditorGateway::class, 'saveItem', [1, 7, 3, self::itemEdit(), $first], ['item' => 3], 3, ['item' => 3, 'revision' => $first, 'settings' => self::itemEdit()->toArray()]],
        ] as [$gateway, $method, $arguments, $result, $returned, $payload]) {
            $this->answer('ok', $result);
            self::assertSame($returned, $this->gateway($gateway)->{$method}(...$arguments), $method);
            self::assertSame($payload, $this->asked()['payload'], $method);
        }
    }

    /** @return iterable<string, array{0: class-string, 1: string, 2: list<mixed>, 3: string, 4: int, 5: array<string, mixed>, 6: array<string, mixed>, 7?: array<mixed>}> */
    public static function reads(): iterable
    {
        $revision = str_repeat('a', 64);
        $page = ['records' => [['id' => 7]], 'has_next' => false];
        $filters = ['filter' => 'core', 'rows' => 30];
        $source = LegacyDataSourceEditorGateway::class;
        yield 'data source list' => [$source, 'list', [1, $filters], 'list', 0, $filters, $page];
        yield 'data source' => [$source, 'find', [1, 7, 3, 70, true, true, false], 'find', 7, ['host_id' => 3, 'view_rrd' => 70, 'untemplated' => true, 'debug' => true, 'info' => false], ['id' => 7]];
        yield 'data source selection' => [$source, 'select', [1, 'delete', [7, 8]], 'select', 0, ['operation' => 'delete', 'ids' => [7, 8]], ['records' => []]];
        $aggregate = LegacyAggregateGraphEditorGateway::class;
        yield 'aggregate list' => [$aggregate, 'list', [1, $filters], 'list', 0, $filters, $page + ['templates' => []]];
        yield 'aggregate selection' => [$aggregate, 'select', [1, 'associate', [7], 9], 'select', 9, ['operation' => 'associate', 'ids' => [7]], ['records' => []]];
        $graph = LegacyGraphEditorGateway::class;
        yield 'graph list' => [$graph, 'list', [1, $filters], 'list', 0, $filters, $page];
        yield 'graph' => [$graph, 'find', [1, 7, 3, true, false, true], 'find', 7, ['host_id' => 3, 'untemplated' => true, 'locked' => false, 'debug' => true], ['id' => 7]];
        yield 'graph whose lock the user did not choose' => [$graph, 'find', [1, 7], 'find', 7, ['host_id' => 0, 'untemplated' => false, 'locked' => null, 'debug' => false], ['id' => 7]];
        yield 'graph item' => [$graph, 'findItem', [1, 7, 3, 4, 5], 'find_item', 7, ['item_id' => 3, 'host_filter' => 4, 'data_template_filter' => 5], ['item_id' => 3]];
        $question = ['host_filter' => 3, 'data_template_filter' => 8, 'current_task_item_id' => 41];
        yield 'data sources of a graph item' => [$graph, 'itemDataSources', [1, 3, 8, 41], 'item_data_sources', 0, $question,
            ['options' => [['id' => 0, 'label' => 'None'], ['id' => '40', 'label' => 'Id as text'], ['id' => 42], 'no option', ['id' => 41, 'label' => 'Traffic', 'extra' => 'dropped']]],
            [['id' => 0, 'label' => 'None'], ['id' => 41, 'label' => 'Traffic']]];
        yield 'data sources that are no list' => [$graph, 'itemDataSources', [1, 3, 8, 41], 'item_data_sources', 0, $question, ['options' => 'None'], []];
        yield 'graph selection' => [$graph, 'select', [1, 'place-on-tree', [7, 8], 81], 'select', 0, ['operation' => 'place-on-tree', 'ids' => [7, 8], 'tree_id' => 81], ['items' => []]];
        $creation = LegacyGraphCreationGateway::class;
        yield 'creation catalog of a device' => [$creation, 'catalog', [1, 7, 2, 'x', 10, [3 => 2]], 'catalog', 7, ['host_explicit' => true, 'graph_type' => 2, 'filter' => 'x', 'rows' => 10, 'query_pages' => [3 => 2]], ['host_id' => 7]];
        yield 'creation catalog without one' => [$creation, 'catalog', [1, null, null, '', 10], 'catalog', 0, ['host_explicit' => false, 'graph_type' => null, 'filter' => '', 'rows' => 10, 'query_pages' => []], ['host_id' => 0]];
        $template = LegacyDataTemplateEditorGateway::class;
        yield 'data template' => [$template, 'find', [1, 7, 70], 'find', 7, ['view_rrd' => 70], ['template' => ['id' => 7, 'name' => 'Traffic'], 'revision' => $revision]];
        yield 'new data template' => [$template, 'find', [1, 0], 'find', 0, ['view_rrd' => 0], ['template' => null, 'revision' => '']];
        $row = ['id' => 7, 'name' => 'Traffic', 'usage' => 0, 'revision' => $revision];
        yield 'data template selection' => [$template, 'select', [1, [7]], 'select', 0, ['ids' => [7]], ['templates' => [$row + ['hash' => 'dropped']], 'profiles' => [2 => '5 Minutes']],
            ['templates' => [$row], 'profiles' => [2 => '5 Minutes']]];
        $item = LegacyGraphTemplateItemEditorGateway::class;
        $owner = ['id' => 7, 'name' => 'Traffic'];
        yield 'graph template item' => [$item, 'findItem', [1, 7, 3], 'item_find', 7, ['item' => 3], ['template' => $owner, 'item' => ['id' => 3], 'items_revision' => $revision]];
        yield 'new graph template item' => [$item, 'findItem', [1, 7, 0, 4], 'item_find', 7, ['item' => 0, 'data_template_id' => 4], ['template' => $owner, 'item' => null, 'items_revision' => $revision]];
        $tree = LegacyTreeNodeEditor::class;
        yield 'tree items' => [$tree, 'items', [1, 2], 'items', 2, [], ['items' => [self::treeItem() + ['extra' => 'dropped']]], [self::treeItem()]];
        yield 'tree resources' => [$tree, 'available', [1, 'hosts', 'core', '3', '4'], 'available', 0, ['kind' => 'hosts', 'filter' => 'core', 'site_id' => '3', 'host_id' => '4'],
            ['html' => '<ul></ul>', 'items' => [['node_id' => 'thost:7', 'id' => 7, 'label' => 'Core', 'extra' => 'dropped']]], ['html' => '<ul></ul>', 'items' => [['node_id' => 'thost:7', 'id' => 7, 'label' => 'Core']]]];
    }

    /**
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $result
     * @param ?array<mixed> $returned
     */
    #[DataProvider('reads')]
    public function testAReadPassesItsQuestionReturnsTheVerifiedAnswerAndIsNotAudited(string $gateway, string $method, array $arguments, string $action, int $id, array $payload, array $result, ?array $returned = null): void
    {
        $this->answer('ok', $result);
        self::assertSame($returned ?? $result, $this->gateway($gateway)->{$method}(...$arguments));
        $asked = $this->asked();
        self::assertSame([1, $action, $id, $payload], [$asked['actor'], $asked['action'], $asked['id'], $asked['payload']]);
        self::assertSame([], $this->audited);
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, array<string, mixed>, string}> */
    public static function unverifiableReads(): iterable
    {
        $revision = str_repeat('a', 64);
        $page = ['records' => [], 'has_next' => false, 'templates' => []];
        $template = ['template' => ['id' => 7, 'name' => 'Traffic'], 'revision' => $revision];
        $rows = ['templates' => [['id' => 7, 'name' => 'Traffic', 'usage' => 0, 'revision' => $revision]], 'profiles' => []];
        $item = ['template' => ['id' => 7, 'name' => 'Traffic'], 'item' => ['id' => 3], 'items_revision' => $revision];
        $tree = ['items' => [self::treeItem()]];
        $resources = ['html' => '', 'items' => [['node_id' => 'thost:7', 'id' => 7, 'label' => 'Core']]];
        foreach ([
            [LegacyDataSourceEditorGateway::class, 'list', [1, []], 'Unable to load Data Sources.', ['no records' => ['has_next' => false], 'no next page flag' => ['records' => [], 'has_next' => 0]]],
            [LegacyGraphEditorGateway::class, 'list', [1, []], 'Unable to load Graphs.', ['no records' => ['has_next' => false]]],
            [LegacyAggregateGraphEditorGateway::class, 'list', [1, []], 'Unable to load Aggregate Graphs.', ['no records' => ['records' => 'x'] + $page, 'no templates' => ['templates' => null] + $page]],
            [LegacyDataTemplateEditorGateway::class, 'find', [1, 7], 'Data Template could not be verified.', [
                'no template' => ['template' => null] + $template, 'another template' => ['template' => ['id' => 8, 'name' => 'Traffic']] + $template, 'no name' => ['template' => ['id' => 7]] + $template,
                'no revision' => ['revision' => null] + $template, 'a longer revision' => ['revision' => $revision . "\n"] + $template]],
            [LegacyDataTemplateEditorGateway::class, 'find', [1, 0], 'Data Template could not be verified.', ['a template for a new one' => ['revision' => ''] + $template, 'a revision for a new one' => ['template' => null] + $template]],
            [LegacyDataTemplateEditorGateway::class, 'select', [1, [7]], 'Data Templates could not be verified.', [
                ...self::brokenRows($rows, 'templates', ['id' => 8, 'name' => null, 'usage' => -1, 'revision' => 'abc']), 'no profiles' => ['profiles' => null] + $rows,
                'keyed rows' => ['templates' => ['a' => $rows['templates'][0]]] + $rows, 'one row too many' => ['templates' => [$rows['templates'][0], $rows['templates'][0]]] + $rows]],
            [LegacyDataTemplateEditorGateway::class, 'select', [1, [7]], 'Data Source Profiles could not be verified.', ['a profile without a name' => ['profiles' => [2 => null]] + $rows]],
            [LegacyGraphTemplateItemEditorGateway::class, 'findItem', [1, 7, 3], 'Graph template item could not be verified.', [
                'no template' => ['template' => null] + $item, 'another template' => ['template' => ['id' => 8, 'name' => 'Traffic']] + $item, 'no name' => ['template' => ['id' => 7]] + $item,
                'no item' => ['item' => null] + $item, 'another item' => ['item' => ['id' => 4]] + $item, 'no revision' => ['items_revision' => null] + $item, 'another revision' => ['items_revision' => 'abc'] + $item]],
            [LegacyGraphTemplateItemEditorGateway::class, 'findItem', [1, 7, 0], 'Graph template item could not be verified.', ['an item for a new one' => $item]],
            [LegacyTreeNodeEditor::class, 'items', [1, 2], 'Unable to load tree items.', self::brokenRows($tree, 'items', array_map(static fn(mixed $cell): string|int => is_int($cell) ? 'x' : 1, self::treeItem()))],
            [LegacyTreeNodeEditor::class, 'available', [1, 'hosts', ''], 'Unable to load available tree resources.', [
                ...self::brokenRows($resources, 'items', ['node_id' => 7, 'id' => '7', 'label' => null]), 'no markup' => ['html' => null] + $resources]],
        ] as [$gateway, $method, $arguments, $message, $answers]) {
            foreach ($answers as $answer => $result) {
                yield basename(str_replace('\\', '/', $gateway)) . "::$method(" . json_encode($arguments) . ") with $answer: $message" => [$gateway, $method, $arguments, $result, $message];
            }
        }
    }

    /**
     * The answer with each cell of its first row replaced in turn, with a row that is none and without rows.
     *
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $cells
     * @return array<string, array<string, mixed>>
     */
    private static function brokenRows(array $answer, string $list, array $cells): array
    {
        $broken = ['a row that is no record' => [$list => ['x']] + $answer, 'no rows' => array_diff_key($answer, [$list => 1])];
        foreach ($cells as $cell => $value) {
            $broken["another $cell"] = [$list => [[$cell => $value] + $answer[$list][0]]] + $answer;
        }

        return $broken;
    }

    /**
     * @param class-string $gateway
     * @param list<mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('unverifiableReads')]
    public function testAReadThatDoesNotAnswerItsQuestionIsNotReturned(string $gateway, string $method, array $arguments, array $result, string $message): void
    {
        $this->answer('ok', $result);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->gateway($gateway)->{$method}(...$arguments);
    }

    public function testATreeChangeIsAuditedByItsOutcome(): void
    {
        $editor = $this->createStub(TreeNodeEditor::class);
        $editor->method('canView')->willReturn(true);
        $editor->method('holdsEditingLock')->willReturn(true);
        $editor->method('nodeIdInTree')->willReturn('tbranch:21');
        $operation = null;
        $editor->method('perform')->willReturnCallback(static function (int $actorId, TreeNodeOperation $asked) use (&$operation): string {
            $operation = $asked;

            return '';
        });
        TreeNodeOperation::execute(1, TreeNodeAction::Rename, ['tree_id' => '2', 'id' => 'tbranch:21', 'text' => 'Core'], $editor);
        self::assertInstanceOf(TreeNodeOperation::class, $operation);
        $gateway = $this->gateway(LegacyTreeNodeEditor::class);

        foreach ([
            ['ok', ['body' => 'done'], null, [AuditEvent::ALLOWED, AuditEvent::SUCCEEDED]],
            ['ok', [], \RuntimeException::class, [AuditEvent::ALLOWED, AuditEvent::FAILED]],
            ['denied', [], TreeAccessDenied::class, [AuditEvent::DENIED, AuditEvent::DENIED]],
            ['invalid', [], \InvalidArgumentException::class, [AuditEvent::ALLOWED, AuditEvent::FAILED]],
            ['broken', [], \RuntimeException::class, [AuditEvent::ALLOWED, AuditEvent::FAILED]],
        ] as [$status, $result, $exception, $outcome]) {
            $this->audited = [];
            $this->answer($status, $result);
            $thrown = null;
            try {
                self::assertSame('done', $gateway->perform(1, $operation));
            } catch (\Exception $error) {
                $thrown = $error::class;
            }
            self::assertSame($exception, $thrown, $status);
            self::assertSame([['tree.' . TreeNodeAction::Rename->value, 'graphing.tree_item', '2', ...$outcome]], $this->audited, $status);
        }
    }

    public function testABranchIsBelowAnotherUnlessItsParentsLeadToTheRootWithoutIt(): void
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $database->executeStatement('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INTEGER, parent INTEGER)');
        $database->executeStatement('INSERT INTO graph_tree_items (id, graph_tree_id, parent) VALUES (10, 2, 0), (11, 2, 10), (12, 2, 11), (13, 2, 0), (14, 2, NULL), (20, 2, 21), (21, 2, 20), (30, 2, 99), (40, 3, 0)');
        $editor = $this->treeEditor($database);

        foreach ([
            'the branch itself' => ['10', '10', true], 'its child' => ['10', '11', true], 'a deeper descendant' => ['10', '12', true],
            'its parent' => ['11', '10', false], 'its neighbour' => ['10', '13', false], 'a branch without a parent' => ['10', '14', false], 'the root' => ['10', '0', false], 'a new branch' => ['0', '12', false],
            'branches that hold each other' => ['10', '20', true], 'a branch whose parent is gone' => ['10', '30', true], 'a branch of another tree' => ['10', '40', true],
        ] as $case => [$branch, $candidate, $below]) {
            self::assertSame($below, $editor->isDescendantInTree(1, 2, $branch, $candidate), $case);
        }
    }

    private function treeEditor(Connection $database): LegacyTreeNodeEditor
    {
        return new LegacyTreeNodeEditor(
            $database,
            $this->createStub(TreeAccess::class),
            $this->createStub(TreeStore::class),
            $this->createStub(LegacyConfiguration::class),
            $this->auditTrail(),
            $this->database(),
            $this->directory,
        );
    }

    /** @return iterable<string, array{class-string, string, array<string, mixed>, class-string<\Throwable>, string, array<string, mixed>, list<string>}> */
    public static function refusals(): iterable
    {
        $sent = ['message' => 'Sent.', 'field' => 'ds_name', 'parameters' => ['%count%' => 3, '%name%' => 'x', 'nested' => [1]]];
        $typed = ['field' => 'ds_name', 'parameters' => ['%count%' => 3, '%name%' => 'x']];
        $strings = ['field' => 'ds_name', 'parameters' => ['%name%' => 'x']];
        $failed = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        foreach ([
            'data source' => [LegacyDataSourceEditorGateway::class, DataSourceNotFound::class, 'Data Source not found.', DataSourceConflict::class, 'Data Source changed.', DataSourceRejected::class, 'Invalid Data Source input.'],
            'graph' => [LegacyGraphEditorGateway::class, GraphNotFound::class, 'Graph not found.', GraphConflict::class, 'Graph changed.', GraphRejected::class, 'Invalid Graph input.'],
            'creation' => [LegacyGraphCreationGateway::class, GraphNotFound::class, 'Device or Data Query not found.', null, '', GraphRejected::class, 'Invalid New Graphs request.'],
        ] as $name => [$gateway, $missing, $missingDefault, $conflict, $conflictDefault, $rejected, $rejectedDefault]) {
            yield "$name not found" => [$gateway, 'not_found', [], $missing, $missingDefault, [], $failed];
            yield "$name not found, empty message" => [$gateway, 'not_found', ['message' => ''], $missing, '', [], $failed];
            if ($conflict !== null) {
                yield "$name conflict" => [$gateway, 'conflict', [], $conflict, $conflictDefault, [], $failed];
                yield "$name conflict with message" => [$gateway, 'conflict', ['message' => 'Sent.'], $conflict, 'Sent.', [], $failed];
            }
            yield "$name rejected" => [$gateway, 'rejected', $sent, $rejected, 'Sent.', $typed, $failed];
            yield "$name rejected, nothing sent" => [$gateway, 'rejected', [], $rejected, $rejectedDefault, ['field' => null, 'parameters' => []], $failed];
        }
        $aggregate = LegacyAggregateGraphEditorGateway::class;
        yield 'aggregate not found' => [$aggregate, 'not_found', ['message' => ''], AggregateTemplateNotFound::class, 'Aggregate Graph not found.', [], $failed];
        yield 'aggregate conflict' => [$aggregate, 'conflict', ['message' => 'Sent.'], AggregateTemplateConflict::class, '', [], $failed];
        yield 'aggregate invalid' => [$aggregate, 'invalid', $sent, AggregateTemplateRejected::class, 'Sent.', $strings, $failed];
        yield 'aggregate invalid, nothing sent' => [$aggregate, 'invalid', [], AggregateTemplateRejected::class, 'Enter a valid value.', ['field' => null, 'parameters' => []], $failed];
        foreach ([
            'data template' => [LegacyDataTemplateEditorGateway::class, DataTemplateNotFound::class, 'Data Template not found.', DataTemplateConflict::class, 'The Data Templates changed since you opened this page. Reload before retrying.', DataTemplateRejected::class],
            'graph template item' => [LegacyGraphTemplateItemEditorGateway::class, GraphTemplateNotFound::class, 'Graph Template item not found.', GraphTemplateConflict::class, 'The items of the Graph Template changed since you opened this page. Reload before retrying.', GraphTemplateRejected::class],
        ] as $name => [$gateway, $missing, $missingDefault, $conflict, $conflictMessage, $rejected]) {
            yield "$name not found" => [$gateway, 'not_found', ['message' => ''], $missing, $missingDefault, [], $failed];
            yield "$name not found with message" => [$gateway, 'not_found', ['message' => 'Sent.'], $missing, 'Sent.', [], $failed];
            yield "$name conflict" => [$gateway, 'conflict', ['message' => 'Sent.'], $conflict, $conflictMessage, [], $failed];
            yield "$name invalid" => [$gateway, 'invalid', $sent, $rejected, 'Sent.', $strings, $failed];
            yield "$name invalid, nothing sent" => [$gateway, 'invalid', [], $rejected, 'Invalid command.', ['field' => null, 'parameters' => []], $failed];
        }
        yield 'aggregate regeneration' => [$aggregate, 'regeneration_failed', [], AggregateTemplateRegenerationFailed::class, '', [], $failed];
    }

    /**
     * @param class-string $gateway
     * @param array<string, mixed> $result
     * @param class-string<\Throwable> $exception
     * @param array<string, mixed> $properties
     * @param list<string> $audit
     */
    #[DataProvider('refusals')]
    public function testEachRefusalKeepsItsKindMessageAndAudit(string $gateway, string $status, array $result, string $exception, string $message, array $properties, array $audit): void
    {
        $this->answer($status, $result);
        $revision = str_repeat('a', 64);
        $editor = $this->gateway($gateway);
        try {
            match ($gateway) {
                LegacyGraphCreationGateway::class => $editor->reloadQuery(1, 7, 3),
                LegacyDataTemplateEditorGateway::class => $editor->removeRrdItem(1, 7, 3, $revision),
                LegacyGraphTemplateItemEditorGateway::class => $editor->saveItem(1, 7, 3, self::itemEdit(), $revision),
                default => $editor->apply(1, 'delete', [7 => $revision]),
            };
            self::fail('The refusal was accepted');
        } catch (\Exception $error) {
            self::assertInstanceOf($exception, $error);
            self::assertSame($message, $error->getMessage());
            foreach ($properties as $property => $value) {
                self::assertSame($value, $error->{$property}, $property);
            }
        }
        self::assertCount(1, $this->audited);
        self::assertSame($audit, [$this->audited[0][3], $this->audited[0][4]]);
    }

    public function testOnlyTheAggregateWorkerSaysWhetherTheAccountSignedIn(): void
    {
        $this->answer('denied', ['unauthenticated' => true]);
        foreach ([
            [LegacyDataSourceEditorGateway::class, DataSourceAccessDenied::class, false],
            [LegacyGraphEditorGateway::class, AggregateTemplateAccessDenied::class, false],
            [LegacyGraphCreationGateway::class, AggregateTemplateAccessDenied::class, false],
            [LegacyAggregateGraphEditorGateway::class, AggregateTemplateAccessDenied::class, true],
            [LegacyDataTemplateEditorGateway::class, DataTemplateAccessDenied::class, false],
            [LegacyGraphTemplateItemEditorGateway::class, GraphTemplateAccessDenied::class, false],
        ] as [$gateway, $exception, $unauthenticated]) {
            $editor = $this->gateway($gateway);
            try {
                match ($gateway) {
                    LegacyGraphCreationGateway::class => $editor->catalog(1, null, null, '', 10),
                    LegacyDataTemplateEditorGateway::class => $editor->find(1, 7),
                    LegacyGraphTemplateItemEditorGateway::class => $editor->findItem(1, 7, 3),
                    default => $editor->list(1, []),
                };
                self::fail('The refusal was accepted');
            } catch (\Exception $error) {
                self::assertInstanceOf($exception, $error);
                self::assertSame($unauthenticated, $error->unauthenticated, $gateway);
            }
        }
        self::assertSame([], $this->audited, 'A read is not audited');
    }

    /** @return array{id: string, node_id: string, parent: string, position: int, kind: string, label: string, sort_type: string, host_grouping: string, depth: int} */
    private static function treeItem(): array
    {
        return ['id' => '18446744073709551615', 'node_id' => 'tbranch:18446744073709551615', 'parent' => '#', 'position' => 1, 'kind' => 'branch', 'label' => 'Core', 'sort_type' => 'alpha', 'host_grouping' => 'hsgt', 'depth' => 0];
    }

    private static function aggregateEdit(): AggregateGraphEdit
    {
        return new AggregateGraphEdit('Total', false, 5, 0, '', false, 0, 0, 0, '', 0, [], []);
    }

    private static function templateEdit(): DataTemplateEdit
    {
        return DataTemplateEdit::fromArray(['template_name' => 'Traffic', 'name' => '|host_description| - Traffic', 'data_source_profile_id' => 1, 'rrd_maximum' => 'U', 'rrd_minimum' => '0', 'data_source_name' => 'traffic_in']);
    }

    private static function itemEdit(): GraphTemplateItemEdit
    {
        return GraphTemplateItemEdit::fromArray(['graph_type_id' => 4, 'text_format' => 'In']);
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $worker how the worker misbehaves, as WORKER reads it
     */
    private function answer(string $status, array $result, array $worker = []): void
    {
        file_put_contents($this->directory . '/answer.json', json_encode(['status' => $status, 'result' => $result] + $worker, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function asked(): array
    {
        return (array) json_decode((string) file_get_contents($this->directory . '/asked.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @param class-string $class */
    private function gateway(string $class, float ...$timeout): object
    {
        return match ($class) {
            LegacyDataTemplateEditorGateway::class, LegacyGraphTemplateItemEditorGateway::class => new $class($this->database(), $this->auditTrail(), $this->directory, ...$timeout),
            LegacyTreeNodeEditor::class => $this->treeEditor($this->createStub(Connection::class)),
            default => new $class($this->database(), $this->directory, $this->auditTrail()),
        };
    }

    private function database(): DatabaseConnection
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);

        return $database;
    }

    private function auditTrail(): AuditTrail
    {
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audited[] = [$event->action, $event->targetType, $event->targetId, $event->decision, $event->outcome];
        });

        return $audit;
    }
}
