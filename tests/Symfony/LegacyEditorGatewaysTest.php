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
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateGraphEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphCreationGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphEditorGateway;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyTreeNodeEditor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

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
    ];

    private string $directory = '';

    /** @var list<array{string, string, string, string, string}> action, target type, target, decision, outcome */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-editor-gateways-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/bin', 0o700, true);
        foreach (self::SCRIPTS as $script => $marker) {
            file_put_contents($this->directory . '/bin/' . $script, '<?php $c = json_decode(stream_get_contents(STDIN), true);'
                . ' $dir = dirname(__DIR__); file_put_contents($dir . "/asked.json", json_encode($c));'
                . ' $a = json_decode(file_get_contents($dir . "/answer.json"), true);'
                . ' echo "' . $marker . '=", json_encode(["actor" => $c["actor"], "action" => $c["action"], "request_id" => $c["id"], "nonce" => $c["nonce"],'
                . ' "status" => $a["status"], "result" => (object) $a["result"]]), PHP_EOL;');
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
        yield 'data query reload' => [LegacyGraphCreationGateway::class, 'reloadQuery', [1, 7, 3], [], 'reload_query', 7, 'graph_creation.reload_query', 'graphing.graph_creation', '7:3'];
        yield 'creation preference' => [LegacyGraphCreationGateway::class, 'savePreference', [1, GraphCreationPreference::query(2, 4)], [], 'preference', 0, 'graph_creation.preference', 'graphing.graph_creation', '1'];
        yield 'aggregate action' => [LegacyAggregateGraphEditorGateway::class, 'apply', [1, 'associate', [7 => $revision], ['aggregate_id' => 9]], [], 'apply', 9, 'aggregate_graph.associate', 'graphing.aggregate_graph', '7'];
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

    /** @param array<string, mixed> $answer */
    #[TestWith([[]])]
    #[TestWith([['item_ids' => []]])]
    #[TestWith([['item_ids' => [101, 0]]])]
    #[TestWith([['item_ids' => ['101']]])]
    public function testAnItemSaveThatDoesNotNameItsItemsIsNotASuccess(array $answer): void
    {
        $this->answer('ok', $answer);
        try {
            $this->gateway(LegacyGraphEditorGateway::class)->saveItem(1, 7, 0, [], str_repeat('a', 64));
            self::fail('The answer was accepted.');
        } catch (\RuntimeException) {
            self::assertSame([['graph.item_create', 'graphing.graph', '7:0', AuditEvent::ALLOWED, AuditEvent::FAILED]], $this->audited);
        }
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

    public function testAnAnswerThatCannotBeVerifiedIsNotAuditedAsASuccess(): void
    {
        $this->answer('ok', []);
        foreach ([
            [LegacyDataSourceEditorGateway::class, 'addRrdItem', [1, 7, str_repeat('a', 64)]],
            [LegacyGraphEditorGateway::class, 'saveItem', [1, 7, 0, [], str_repeat('a', 64)]],
        ] as [$gateway, $method, $arguments]) {
            $this->audited = [];
            try {
                $this->gateway($gateway)->{$method}(...$arguments);
                self::fail('An answer without the record was accepted');
            } catch (\RuntimeException) {
                self::assertSame([AuditEvent::FAILED], array_column($this->audited, 4), $gateway);
            }
        }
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
        $gateway = $this->treeEditor($this->createStub(Connection::class));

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
        $revisions = [7 => str_repeat('a', 64)];
        try {
            $gateway === LegacyGraphCreationGateway::class
                ? $this->gateway($gateway)->reloadQuery(1, 7, 3)
                : $this->gateway($gateway)->apply(1, 'delete', $revisions);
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
        ] as [$gateway, $exception, $unauthenticated]) {
            try {
                $gateway === LegacyGraphCreationGateway::class ? $this->gateway($gateway)->catalog(1, null, null, '', 10) : $this->gateway($gateway)->list(1, []);
                self::fail('The refusal was accepted');
            } catch (\Exception $error) {
                self::assertInstanceOf($exception, $error);
                self::assertSame($unauthenticated, $error->unauthenticated, $gateway);
            }
        }
        self::assertSame([], $this->audited, 'A read is not audited');
    }

    /** @param array<string, mixed> $result */
    private function answer(string $status, array $result): void
    {
        file_put_contents($this->directory . '/answer.json', json_encode(['status' => $status, 'result' => $result], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function asked(): array
    {
        return (array) json_decode((string) file_get_contents($this->directory . '/asked.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @param class-string $class */
    private function gateway(string $class): object
    {
        return new $class($this->database(), $this->directory, $this->auditTrail());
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
