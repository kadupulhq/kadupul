<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function Kadupul\LegacyWorker\begin_repeatable_read;
use function Kadupul\LegacyWorker\command_result;
use function Kadupul\LegacyWorker\data_query_columns;
use function Kadupul\LegacyWorker\database_connection;
use function Kadupul\LegacyWorker\editor_failure;
use function Kadupul\LegacyWorker\end_output_buffers;
use function Kadupul\LegacyWorker\form_failure;
use function Kadupul\LegacyWorker\is_command_envelope;
use function Kadupul\LegacyWorker\pass_through_output;
use function Kadupul\LegacyWorker\read_json_command;
use function Kadupul\LegacyWorker\roll_back;

require_once __DIR__ . '/../../bin/worker-io.php';

final class LegacyWorkerIoTest extends TestCase
{
    /** @return resource */
    private static function stream(string $input)
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $input);
        rewind($stream);

        return $stream;
    }

    /** A JSON object of exactly $bytes bytes. */
    private static function payload(int $bytes): string
    {
        $json = '{"a":""}';

        return '{"a":"' . str_repeat('x', $bytes - strlen($json)) . '"}';
    }

    /** Without the transaction every statement of the worker would be stored on its own. */
    public function testAWorkerDoesNotGoOnWithoutItsTransaction(): void
    {
        $database = new class ('sqlite::memory:') extends \PDO {
            /** @var list<string> */
            public array $statements = [];
            public bool $refuses = true;

            public function exec(string $statement): int|false
            {
                $this->statements[] = $statement;

                return 0;
            }

            public function beginTransaction(): bool
            {
                return !$this->refuses && parent::beginTransaction();
            }
        };
        try {
            begin_repeatable_read($database);
            self::fail('The worker went on without a transaction.');
        } catch (\RuntimeException $error) {
            self::assertSame('Transaction unavailable.', $error->getMessage());
        }
        $database->refuses = false;
        begin_repeatable_read($database);
        self::assertTrue($database->inTransaction());
        self::assertSame(array_fill(0, 2, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'), $database->statements);
    }

    public function testAPayloadAtTheCapIsDecoded(): void
    {
        $payload = self::payload(2000);

        self::assertSame(2000, strlen($payload));
        self::assertSame(['a' => str_repeat('x', 1992)], read_json_command(self::stream($payload), 2000, 4));
    }

    public function testAPayloadOneByteOverTheCapIsRefusedBeforeDecoding(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payload too large');
        read_json_command(self::stream(self::payload(2001)), 2000, 4);
    }

    public function testTheWorkerChoosesTheOversizeException(): void
    {
        try {
            read_json_command(self::stream(self::payload(4097)), 4096, 8, \InvalidArgumentException::class, 'Invalid command');
            self::fail('An oversize payload was accepted');
        } catch (\InvalidArgumentException $refused) {
            self::assertSame(\InvalidArgumentException::class, $refused::class);
            self::assertSame('Invalid command', $refused->getMessage());
        }
    }

    public function testOnlyCapPlusOneBytesAreRead(): void
    {
        $stream = self::stream(str_repeat(' ', 10) . '{}');

        try {
            read_json_command($stream, 5, 4);
            self::fail('An oversize payload was accepted');
        } catch (\RuntimeException) {
            self::assertSame(6, ftell($stream));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidJson(): iterable
    {
        yield 'empty input' => [''];
        yield 'truncated object' => ['{'];
        yield 'not JSON' => ['actor=1'];
    }

    #[DataProvider('invalidJson')]
    public function testInputThatIsNotJsonThrowsJsonException(string $input): void
    {
        $this->expectException(\JsonException::class);
        read_json_command(self::stream($input), 1000, 4);
    }

    public function testNestingDeeperThanTheDepthIsRefused(): void
    {
        self::assertSame([[[1]]], read_json_command(self::stream('[[[1]]]'), 1000, 4));

        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('Maximum stack depth exceeded');
        read_json_command(self::stream('[[[[1]]]]'), 1000, 4);
    }

    public function testScalarsDecodeAsTheyDidInline(): void
    {
        self::assertSame([], read_json_command(self::stream('[]'), 20000, 4));
        self::assertNull(read_json_command(self::stream('null'), 20000, 4));
        self::assertSame(7, read_json_command(self::stream('7'), 20000, 4));
    }

    /** @return iterable<string, array{string, string}> */
    public static function legacyOutput(): iterable
    {
        yield 'no output' => ['', ''];
        yield 'output ending a line' => ["OK\n", "OK\n"];
        yield 'output without a final newline' => ['OK', 'OK' . PHP_EOL];
        yield 'only the end of the output counts' => ["a\nb", "a\nb" . PHP_EOL];
    }

    #[DataProvider('legacyOutput')]
    public function testTheMarkerAlwaysStartsALine(string $printed, string $before): void
    {
        ob_start();
        $finish = pass_through_output();
        echo $printed;
        echo '';
        $finish('KADUPUL_TEST_RESULT', ['status' => 'ok', 'reason' => "\xff"], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $output = ob_get_clean();

        self::assertSame($before . 'KADUPUL_TEST_RESULT={"status":"ok","reason":"\\ufffd"}' . PHP_EOL, $output);
    }

    /**
     * PHPUnit's own buffer stands in for one that cannot be removed: $end
     * refuses it, as ob_end_clean() refuses a buffer without
     * PHP_OUTPUT_HANDLER_REMOVABLE. Every buffer above it still ends.
     *
     * @return iterable<string, array{bool, string}>
     */
    public static function endings(): iterable
    {
        yield 'discarded' => [false, ''];
        yield 'flushed' => [true, 'outerinner'];
    }

    #[DataProvider('endings')]
    public function testBuffersEndUntilOneCannotBeEnded(bool $flush, string $kept): void
    {
        $base = ob_get_level();
        ob_start();
        echo 'outer';
        ob_start();
        echo 'inner';
        $calls = 0;
        $end = static function () use ($base, $flush, &$calls): bool {
            $calls++;

            return ob_get_level() > $base && ($flush ? ob_end_flush() : ob_end_clean());
        };

        self::assertFalse(end_output_buffers($end));
        self::assertSame($base, ob_get_level());
        self::assertSame(3, $calls);
        $this->expectOutputString($kept);
    }

    public function testABufferWhoseLevelDoesNotDropStopsTheLoop(): void
    {
        $level = ob_get_level();
        $calls = 0;

        self::assertFalse(end_output_buffers(static function () use (&$calls): bool {
            $calls++;

            return true;
        }));
        self::assertSame(1, $calls);
        self::assertSame($level, ob_get_level());
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function envelopes(): iterable
    {
        $command = ['actor' => 1, 'action' => 'find', 'id' => 5, 'nonce' => str_repeat('a', 32), 'payload' => []];
        yield 'a command' => [$command, true];
        yield 'the highest id' => [['id' => 10] + $command, true];
        yield 'not an array' => [7, false];
        yield 'an extra key' => [$command + ['extra' => 1], false];
        yield 'no payload' => [array_diff_key($command, ['payload' => true]), false];
        yield 'an anonymous actor' => [['actor' => 0] + $command, false];
        yield 'a text actor' => [['actor' => '1'] + $command, false];
        yield 'an id past the maximum' => [['id' => 11] + $command, false];
        yield 'a negative id' => [['id' => -1] + $command, false];
        yield 'an unknown action' => [['action' => 'drop'] + $command, false];
        yield 'a short nonce' => [['nonce' => 'a'] + $command, false];
        yield 'a nonce with a newline' => [['nonce' => str_repeat('a', 32) . "\n"] + $command, false];
    }

    #[DataProvider('envelopes')]
    public function testOnlyAWholeCommandIsAccepted(mixed $command, bool $accepted): void
    {
        self::assertSame($accepted, is_command_envelope($command, ['find'], 10));
    }

    public function testTheResultLineEchoesWhatTheCommandNamed(): void
    {
        self::assertSame(
            'MARK={"actor":2,"action":"find","request_id":3,"nonce":"n","status":"ok","result":{"id":3}}' . "\n",
            command_result('MARK', ['actor' => 2, 'action' => 'find', 'id' => 3, 'nonce' => 'n', 'payload' => []], 'ok', ['id' => 3]),
        );
        self::assertSame('MARK={"actor":0,"action":"","request_id":0,"nonce":"","status":"failed","result":[]}' . "\n", command_result('MARK', 'not a command', 'failed', []));
    }

    public function testAnEditorFailureIsARefusalOrNamesItsClass(): void
    {
        $failure = static fn(\Throwable $error): array => editor_failure($error, ['kept' => 1], \OutOfBoundsException::class, RefusedForTest::class, \OverflowException::class);

        self::assertSame(['not_found', ['message' => 'gone']], $failure(new \OutOfBoundsException('gone')));
        self::assertSame(['conflict', ['message' => 'stale']], $failure(new \OverflowException('stale')));
        self::assertSame(['rejected', ['message' => 'no', 'field' => 'title', 'parameters' => ['a' => 'b']]], $failure(new RefusedForTest('no', 'title', ['a' => 'b'])));
        self::assertSame(['rejected', ['message' => 'Invalid command.', 'field' => null, 'parameters' => []]], $failure(new \JsonException('detail')));
        self::assertSame(['failed', ['error' => 'LogicException']], $failure(new \LogicException('detail')));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFormFailureKeepsTheResultAndLogsOnlyTheUnexpected(): void
    {
        require_once __DIR__ . '/../../lib/data_input_worker.php';
        require_once __DIR__ . '/../../bin/worker-io.php';
        eval('function cacti_log($message, $output = false, $environ = "") { $GLOBALS["logged"][] = [$message, $environ]; }');
        $GLOBALS['logged'] = [];
        $failure = static fn(\Throwable $error): array => form_failure($error, ['kept' => 1], \OutOfBoundsException::class, RefusedForTest::class, \OverflowException::class, 'Fixture operation', 'FIXTURE');

        self::assertSame(['denied', ['kept' => 1]], $failure(new \DataInputWorkerDenied()));
        self::assertSame(['conflict', ['kept' => 1]], $failure(new \OverflowException('stale')));
        self::assertSame(['not_found', ['message' => 'gone']], $failure(new \OutOfBoundsException('gone')));
        self::assertSame(['invalid', ['message' => 'no', 'parameters' => [], 'field' => null]], $failure(new RefusedForTest('no')));
        self::assertSame(['invalid', ['message' => 'Invalid command.', 'parameters' => [], 'field' => null]], $failure(new \InvalidArgumentException('detail')));
        self::assertSame(['denied', []], editor_failure(new \DataInputWorkerDenied(), [], \OutOfBoundsException::class, RefusedForTest::class));
        self::assertSame([], $GLOBALS['logged']);

        $line = __LINE__ + 1;
        self::assertSame(['failed', ['kept' => 1]], $failure(new \LogicException('a stored secret')));
        self::assertSame([['Fixture operation failed (LogicException at LegacyWorkerIoTest.php:' . $line . ').', 'FIXTURE']], $GLOBALS['logged']);
    }

    public function testTheDatabaseIsTheConfiguredConnectionAndACollectorReadsOnly(): void
    {
        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);

        self::assertSame($db, database_connection(['h:1:d' => $db], 'h:1:d', 2, false));
        self::assertSame(\PDO::ERRMODE_EXCEPTION, $db->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertSame($db, database_connection(['h:1:d' => $db], 'h:1:d', '1'));
        $refusals = [
            [['h:1:d' => $db], 2, 'Primary database required.'],
            [['h:1:d' => $db], 0, 'Primary database required.'],
            [['h:1:d' => null], 1, 'Database unavailable.'],
            [['h:1:other' => $db], 1, 'Database unavailable.'],
        ];
        foreach ($refusals as [$sessions, $poller, $message]) {
            try {
                database_connection($sessions, 'h:1:d', $poller, true, $message);
                self::fail('A connection was given out');
            } catch (\RuntimeException $refused) {
                self::assertSame($message, $refused->getMessage());
            }
        }

        roll_back(null);
        $db->beginTransaction();
        roll_back($db);
        roll_back($db);
        self::assertFalse($db->inTransaction());
    }

    public function testOnlyColumnsOfTheChosenDirectionsAreListed(): void
    {
        $xml = ['fields' => ['a' => ['direction' => 'input', 'name' => 'A'], 'b' => ['direction' => 'output'], 'c' => 'not a field', 'd' => ['name' => 'D']]];

        self::assertSame(['a' => 'A'], data_query_columns($xml, ['input']));
        self::assertSame(['a' => 'A', 'b' => ''], data_query_columns($xml, ['input', 'output']));
        self::assertSame([], data_query_columns(false, ['input']));
        self::assertSame([], data_query_columns(['fields' => 'none'], ['input']));
    }
}

final class RefusedForTest extends \DomainException
{
    /** @param array<string, string> $parameters */
    public function __construct(string $message, public readonly ?string $field = null, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
