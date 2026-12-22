<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\DataInput\Domain\DataInputNotFound;
use Kadupul\DataInput\Domain\DataQueryRejected;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * How each editor worker answers a command it cannot carry out: the exact
 * result line, the exit status, the log line and the order of the transaction
 * steps. Byte-identical copies of the workers run beside a stand-in bootstrap,
 * whose authorization check throws the chosen exception inside the worker's
 * transaction, so no database server is needed.
 */
final class EditorWorkerStatusTest extends TestCase
{
    private const string NONCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const array LIBRARIES = [
        'aggregate', 'api_aggregate', 'api_automation', 'api_data_source', 'api_device', 'api_graph', 'api_tree', 'data_query',
        'graph_data_removal', 'graph_item_editor', 'graph_template_input', 'graphs', 'html_form_template', 'html_graph', 'html_tree',
        'poller', 'reports', 'rrd', 'snmp', 'sort', 'template', 'utility', 'variables',
    ];

    /**
     * worker => [marker, action, realms, refusal status, conflict, not found, rejected, log]
     */
    private const array WORKERS = [
        'graph-editor' => ['GRAPH_EDITOR', 'list', '[8,5]', 'rejected', GraphConflict::class, GraphNotFound::class, GraphRejected::class, null],
        'data-source-editor' => ['DATA_SOURCE', 'list', '[8,3]', 'rejected', DataSourceConflict::class, DataSourceNotFound::class, DataSourceRejected::class, null],
        'graph-create' => ['GRAPH_CREATE', 'catalog', '[8,5]', 'rejected', null, GraphNotFound::class, GraphRejected::class, null],
        'data-template-editor' => ['DATA_TEMPLATE', 'find', '[8,11]', 'invalid', DataTemplateConflict::class, DataTemplateNotFound::class, DataTemplateRejected::class, 'Data template operation failed (RuntimeException at data_input_worker.php:N). [DATATEMPLATE]'],
        'graph-template-editor' => ['GRAPH_TEMPLATE', 'find', '[8,10]', 'invalid', GraphTemplateConflict::class, GraphTemplateNotFound::class, GraphTemplateRejected::class, 'Graph template operation failed (RuntimeException at data_input_worker.php:N). [GRAPHTEMPLATE]'],
        'aggregate-graph-editor' => ['AGGREGATE_GRAPH', 'save', '[8,5]', 'invalid', AggregateTemplateConflict::class, AggregateTemplateNotFound::class, AggregateTemplateRejected::class, 'Aggregate graph operation failed (RuntimeException at data_input_worker.php:N). [AGGREGATE]'],
        'aggregate-template-editor' => ['AGGREGATE_TEMPLATE', 'find', '[8,5]', 'invalid', AggregateTemplateConflict::class, AggregateTemplateNotFound::class, AggregateTemplateRejected::class, 'Aggregate template operation failed (RuntimeException at data_input_worker.php:N). [AGGREGATE]'],
        'data-query' => ['DATA_QUERY', 'find', '[8,13]', 'invalid', \DataInputWorkerConflict::class, DataInputNotFound::class, DataQueryRejected::class, 'Data query operation failed (RuntimeException at data_input_worker.php:N). [DATAQUERY]'],
        'device-template-editor' => ['DEVICE_TEMPLATE', 'find', '[8,12]', 'invalid', DeviceTemplateConflict::class, DeviceTemplateNotFound::class, DeviceTemplateRejected::class, 'Device template operation failed (RuntimeException at data_input_worker.php:N). [DEVICETEMPLATE]'],
    ];

    private string $root;

    private string $directory;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/editor-worker-status-' . bin2hex(random_bytes(8));
        $files = new Filesystem();
        $files->mkdir([$this->directory . '/bin', $this->directory . '/include', $this->directory . '/lib'], 0700);
        foreach (glob($this->root . '/bin/worker-*.php') ?: [] as $shared) {
            $files->copy($shared, $this->directory . '/bin/' . basename($shared));
        }
        foreach (self::LIBRARIES as $library) {
            $files->dumpFile($this->directory . '/lib/' . $library . '.php', '<?php');
        }
        $files->dumpFile($this->directory . '/include/cli_check.php', sprintf(
            <<<'PHP'
            <?php
            require_once %s;
            function fixture_event(string $event): void { file_put_contents(__DIR__ . '/../events', $event . "\n", FILE_APPEND); }
            final class FixtureDatabase extends PDO {
                public function exec(string $statement): int|false { fixture_event($statement); return 0; }
                public function beginTransaction(): bool { fixture_event('begin'); return parent::beginTransaction(); }
                public function commit(): bool { fixture_event('commit'); return parent::commit(); }
                public function rollBack(): bool { fixture_event('rollback'); return parent::rollBack(); }
            }
            function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP'): void {
                fixture_event(preg_replace('/\.php:\d+/', '.php:N', $message) . ' [' . $environ . ']');
            }
            function get_data_query_array(int $id): array {
                return ['fields' => ['ifIndex' => ['direction' => 'input', 'name' => 'Index'], 'ifName' => ['direction' => 'input-output', 'name' => 'Name'],
                    'ifIn' => ['direction' => 'output', 'name' => ['not scalar']], 'ifBad' => 'not a field', 'ifNone' => ['name' => 'No direction']]];
            }
            $config = ['base_path' => dirname(__DIR__), 'poller_id' => (int) (getenv('FIXTURE_POLLER') ?: 1)];
            $database_hostname = 'fixture';
            $database_port = '0';
            $database_default = 'fixture';
            $database_sessions = ["$database_hostname:$database_port:$database_default" => new FixtureDatabase('sqlite::memory:')];
            print 'bootstrap output';
            PHP,
            var_export($this->root . '/include/vendor/autoload.php', true),
        ));
        $files->dumpFile($this->directory . '/lib/data_input_worker.php', <<<'PHP'
            <?php
            final class DataInputWorkerDenied extends RuntimeException {}
            final class DataInputWorkerConflict extends RuntimeException {}
            function dataInputWorkerAuthorize(PDO $db, int $actor, array $realms = [8, 2]): void {
                fixture_event('authorize ' . json_encode($realms) . ($db->inTransaction() ? ' in a transaction' : ''));
                [$class, $arguments] = json_decode((string) getenv('FIXTURE_THROW'), true, 8, JSON_THROW_ON_ERROR);
                throw new $class(...$arguments);
            }
            PHP);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** @return iterable<string, array{string, class-string<\Throwable>, list<mixed>, string, string}> */
    public static function refusals(): iterable
    {
        foreach (self::WORKERS as $worker => [, , , $refused, $conflict, $notFound, $rejected, $log]) {
            $editor = $log === null;
            // The domain classes do not agree on the order of field and parameters.
            $arguments = in_array($rejected, [GraphRejected::class, DataSourceRejected::class], true)
                ? ['Refused.', 'title', ['name' => 'x']]
                : ['Refused.', ['name' => 'x'], 'title'];
            yield $worker . ': denied' => [$worker, \DataInputWorkerDenied::class, [], 'denied',
                $worker === 'aggregate-graph-editor' ? '{"unauthenticated":false}' : '[]'];
            if ($conflict !== null) {
                yield $worker . ': conflict' => [$worker, $conflict, ['Changed.'], 'conflict', $editor ? '{"message":"Changed."}' : '[]'];
            }
            yield $worker . ': not found' => [$worker, $notFound, ['Gone.'], 'not_found', '{"message":"Gone."}'];
            yield $worker . ': rejected' => [$worker, $rejected, $arguments, $refused, $worker === 'graph-create' || $editor
                ? '{"message":"Refused.","field":"title","parameters":{"name":"x"}}'
                : '{"message":"Refused.","parameters":{"name":"x"},"field":"title"}'];
            $invalid = $editor
                ? '{"message":"Invalid command.","field":null,"parameters":[]}'
                : '{"message":"Invalid command.","parameters":[],"field":null}';
            yield $worker . ': invalid argument' => [$worker, \InvalidArgumentException::class, ['Internal detail.'], $refused, $invalid];
            yield $worker . ': malformed JSON' => [$worker, \JsonException::class, ['Internal detail.'], $refused, $invalid];
            yield $worker . ': unexpected' => [$worker, \RuntimeException::class, ['Internal detail.'], 'failed',
                $editor ? '{"error":"RuntimeException"}' : '[]'];
        }
        // New Graphs has no conflict answer: a conflict is an unexpected failure there.
        yield 'graph-create: conflict is unexpected' => ['graph-create', GraphConflict::class, ['Changed.'], 'failed',
            '{"error":"Kadupul\\\\Graphing\\\\Domain\\\\GraphConflict"}'];
        foreach (['aggregate-graph-editor', 'aggregate-template-editor'] as $worker) {
            yield $worker . ': regeneration failed' => [$worker, AggregateTemplateRegenerationFailed::class, [], 'regeneration_failed', '[]'];
        }
    }

    /**
     * @param class-string<\Throwable> $class
     * @param list<mixed> $arguments
     */
    #[DataProvider('refusals')]
    public function testARefusedCommandIsRolledBackAndAnswered(string $worker, string $class, array $arguments, string $status, string $result): void
    {
        [$marker, $action, $realms, , , , , $log] = self::WORKERS[$worker];

        $run = $this->worker($worker, $this->command($action), [$class, $arguments]);

        self::assertSame(
            'KADUPUL_' . $marker . '_RESULT={"actor":7,"action":"' . $action . '","request_id":0,"nonce":"' . self::NONCE . '","status":"' . $status . '","result":' . $result . "}\n",
            $run['stdout'],
        );
        self::assertSame([1, ''], [$run['exit'], $run['stderr']]);
        $logged = $log !== null && $class === \RuntimeException::class;
        // The template workers log before their finally block rolls back.
        self::assertSame([
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'begin', 'authorize ' . $realms . ' in a transaction',
            ...($logged ? [$log] : []), 'rollback',
        ], $run['events']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function editors(): iterable
    {
        foreach (self::WORKERS as $worker => [1 => $action]) {
            yield $worker => [$worker, $action];
        }
    }

    #[DataProvider('editors')]
    public function testInputThatIsNotACommandOpensNoTransaction(string $worker, string $action): void
    {
        [$marker, , , $refused] = self::WORKERS[$worker];
        $result = self::WORKERS[$worker][7] === null
            ? '{"message":"Invalid command.","field":null,"parameters":[]}'
            : '{"message":"Invalid command.","parameters":[],"field":null}';
        foreach (['', '[]', '7', $this->command('unknown'), $this->command($action, ['nonce' => 'short']), $this->command($action, ['actor' => 0]),
            $this->command($action, ['id' => -1]), $this->command($action, ['extra' => 1]), $this->command($action, ['payload' => 1])] as $input) {
            $run = $this->worker($worker, $input, null);
            $sent = json_decode($input, true);
            $sent = is_array($sent) ? $sent : [];
            $echoed = json_encode(['actor' => $sent['actor'] ?? 0, 'action' => $sent['action'] ?? '', 'request_id' => $sent['id'] ?? 0,
                'nonce' => $sent['nonce'] ?? '', 'status' => $refused], JSON_THROW_ON_ERROR);

            self::assertSame('KADUPUL_' . $marker . '_RESULT=' . substr($echoed, 0, -1) . ',"result":' . $result . "}\n", $run['stdout'], $input);
            self::assertSame([1, '', []], [$run['exit'], $run['stderr'], $run['events']], $input);
        }
    }

    #[DataProvider('editors')]
    public function testACollectorOpensNoTransaction(string $worker, string $action): void
    {
        [$marker, , , , , , , $log] = self::WORKERS[$worker];

        $run = $this->worker($worker, $this->command($action), null, '2');

        self::assertSame(
            'KADUPUL_' . $marker . '_RESULT={"actor":7,"action":"' . $action . '","request_id":0,"nonce":"' . self::NONCE . '","status":"failed","result":'
                . ($log === null ? '{"error":"RuntimeException"}' : '[]') . "}\n",
            $run['stdout'],
        );
        self::assertSame(1, $run['exit']);
        self::assertCount($log === null ? 0 : 1, $run['events']);
        self::assertStringNotContainsString('begin', implode("\n", $run['events']));
    }

    /** @return iterable<string, array{class-string<\Throwable>, string, string, list<string>}> */
    public static function treeRefusals(): iterable
    {
        yield 'denied' => [\DataInputWorkerDenied::class, 'denied', '{"unauthenticated":false}', []];
        yield 'invalid argument' => [\InvalidArgumentException::class, 'invalid', '{"message":"Detail."}', []];
        yield 'unexpected' => [\RuntimeException::class, 'failed', '[]', ['ERROR: Tree node worker failed: RuntimeException [WEBLOG]']];
    }

    /**
     * @param class-string<\Throwable> $class
     * @param list<string> $logged
     */
    #[DataProvider('treeRefusals')]
    public function testARefusedTreeCommandIsRolledBackAndAnswered(string $class, string $status, string $result, array $logged): void
    {
        $run = $this->worker('tree-nodes', $this->command('items'), [$class, ['Detail.']]);

        self::assertSame(
            'KADUPUL_TREE_NODE_RESULT={"status":"' . $status . '","actor":7,"action":"items","request_id":0,"nonce":"' . self::NONCE . '","result":' . $result . "}\n",
            $run['stdout'],
        );
        self::assertSame([1, ''], [$run['exit'], $run['stderr']]);
        self::assertSame(['begin', 'authorize [8,4] in a transaction', 'rollback', ...$logged], $run['events']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function fieldWorkers(): iterable
    {
        yield 'association columns' => ['data-query-fields', 'KADUPUL_DATA_QUERY_FIELDS_RESULT',
            '{"status":"ok","result":{"xml":"found","fields":{"ifName":"ifName (Name)","ifIn":"ifIn ()"}}}'];
        yield 'rule columns' => ['automation-rule-fields', 'KADUPUL_AUTOMATION_RULE_FIELDS_RESULT',
            '{"status":"ok","result":{"query_id":4,"fields":{"ifIndex":"ifIndex - Index","ifName":"ifName - Name"}}}'];
    }

    #[DataProvider('fieldWorkers')]
    public function testTheDataQueryColumnsAreChosenAndLabelled(string $worker, string $marker, string $answer): void
    {
        $run = $this->worker($worker, '{"snmp_query_id":4}', null);

        self::assertSame($marker . '=' . $answer . "\n", $run['stdout']);
        self::assertSame([0, ''], [$run['exit'], $run['stderr']]);

        foreach (['', '[]', '{"snmp_query_id":"4"}', '{"snmp_query_id":0}', '{"snmp_query_id":4,"x":1}'] as $input) {
            $refused = $this->worker($worker, $input, null);

            self::assertSame($marker . '={"status":"failed","result":{}}' . "\n", $refused['stdout'], $input);
            self::assertSame(1, $refused['exit'], $input);
        }
    }

    /**
     * These three once retried such a buffer for ever; the process timeout
     * turns that into an error.
     */
    public function testABufferThatCannotBeRemovedEndsTheWorkerWithoutSuccess(): void
    {
        $unremovable = '$none = set_error_handler(static fn(): bool => true, E_NOTICE); ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);';
        file_put_contents($this->directory . '/include/cli_check.php', $unremovable, FILE_APPEND);

        foreach (['aggregate-template-editor' => 'AGGREGATE_TEMPLATE', 'device-template-editor' => 'DEVICE_TEMPLATE'] as $worker => $marker) {
            $run = $this->worker($worker, '[]', null);

            self::assertSame('bootstrap outputKADUPUL_' . $marker . '_RESULT={"actor":0,"action":"","request_id":0,"nonce":"","status":"failed","result":[]}' . "\n", $run['stdout']);
            self::assertSame(1, $run['exit']);
        }
        $run = $this->worker('data-query-fields', '{"snmp_query_id":4}', null);
        self::assertSame(['bootstrap output', 1], [$run['stdout'], $run['exit']]);
    }

    /** @param array<string, mixed> $change */
    private function command(string $action, array $change = []): string
    {
        return json_encode($change + ['actor' => 7, 'action' => $action, 'id' => 0, 'nonce' => self::NONCE, 'payload' => []], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{class-string<\Throwable>, list<mixed>}|null $throw
     * @return array{exit: ?int, stdout: string, stderr: string, events: list<string>}
     */
    private function worker(string $worker, string $command, ?array $throw, string $poller = '1'): array
    {
        $script = $this->directory . '/bin/legacy-' . $worker . '.php';
        copy($this->root . '/bin/legacy-' . $worker . '.php', $script);
        @unlink($this->directory . '/events');
        $process = new Process(
            [PHP_BINARY, '-d', 'auto_prepend_file=', $script],
            $this->directory,
            ['FIXTURE_POLLER' => $poller, 'FIXTURE_THROW' => json_encode($throw, JSON_THROW_ON_ERROR)],
            $command,
            30,
        );
        $process->run();
        $events = is_file($this->directory . '/events') ? (file($this->directory . '/events', FILE_IGNORE_NEW_LINES) ?: []) : [];

        return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput(), 'events' => $events];
    }
}
