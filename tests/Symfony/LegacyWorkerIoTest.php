<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony;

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

abstract class LegacyWorkerIoFixture extends TestCase
{
    /** @return resource */
    protected static function stream(string $input)
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $input);
        rewind($stream);

        return $stream;
    }

    /** A JSON object of exactly $bytes bytes. */
    protected static function payload(int $bytes): string
    {
        $json = '{"a":""}';

        return '{"a":"' . str_repeat('x', $bytes - strlen($json)) . '"}';
    }

    /** @return iterable<string, array{string}> */
    public static function invalidJson(): iterable
    {
        yield 'empty input' => [''];
        yield 'truncated object' => ['{'];
        yield 'not JSON' => ['actor=1'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function legacyOutput(): iterable
    {
        yield 'no output' => ['', ''];
        yield 'output ending a line' => ["OK\n", "OK\n"];
        yield 'output without a final newline' => ['OK', 'OK' . PHP_EOL];
        yield 'only the end of the output counts' => ["a\nb", "a\nb" . PHP_EOL];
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
}

pest()->extend(LegacyWorkerIoFixture::class);

dataset('invalid json', LegacyWorkerIoFixture::invalidJson(...));

dataset('legacy output', LegacyWorkerIoFixture::legacyOutput(...));

dataset('endings', LegacyWorkerIoFixture::endings(...));

dataset('envelopes', LegacyWorkerIoFixture::envelopes(...));

/** Without the transaction every statement of the worker would be stored on its own. */
test('a worker does not go on without its transaction', function (): void {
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
        expect($error->getMessage())->toBe('Transaction unavailable.');
    }
    $database->refuses = false;
    begin_repeatable_read($database);
    expect($database->inTransaction())->toBeTrue();
    expect($database->statements)->toBe(array_fill(0, 2, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
});

test('a payload at the cap is decoded', function (): void {
    $payload = self::payload(2000);

    expect(strlen($payload))->toBe(2000);
    expect(read_json_command(self::stream($payload), 2000, 4))->toBe(['a' => str_repeat('x', 1992)]);
});

test('a payload one byte over the cap is refused before decoding', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Payload too large');
    read_json_command(self::stream(self::payload(2001)), 2000, 4);
});

test('the worker chooses the oversize exception', function (): void {
    try {
        read_json_command(self::stream(self::payload(4097)), 4096, 8, \InvalidArgumentException::class, 'Invalid command');
        self::fail('An oversize payload was accepted');
    } catch (\InvalidArgumentException $refused) {
        expect($refused::class)->toBe(\InvalidArgumentException::class);
        expect($refused->getMessage())->toBe('Invalid command');
    }
});

test('only cap plus one bytes are read', function (): void {
    $stream = self::stream(str_repeat(' ', 10) . '{}');

    try {
        read_json_command($stream, 5, 4);
        self::fail('An oversize payload was accepted');
    } catch (\RuntimeException) {
        expect(ftell($stream))->toBe(6);
    }
});

test('input that is not json throws json exception', function (string $input): void {
    $this->expectException(\JsonException::class);
    read_json_command(self::stream($input), 1000, 4);
})->with('invalid json');

test('nesting deeper than the depth is refused', function (): void {
    expect(read_json_command(self::stream('[[[1]]]'), 1000, 4))->toBe([[[1]]]);

    $this->expectException(\JsonException::class);
    $this->expectExceptionMessage('Maximum stack depth exceeded');
    read_json_command(self::stream('[[[[1]]]]'), 1000, 4);
});

test('scalars decode as they did inline', function (): void {
    expect(read_json_command(self::stream('[]'), 20000, 4))->toBe([]);
    expect(read_json_command(self::stream('null'), 20000, 4))->toBeNull();
    expect(read_json_command(self::stream('7'), 20000, 4))->toBe(7);
});

test('the marker always starts a line', function (string $printed, string $before): void {
    ob_start();
    $finish = pass_through_output();
    echo $printed;
    echo '';
    $finish('KADUPUL_TEST_RESULT', ['status' => 'ok', 'reason' => "\xff"], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    $output = ob_get_clean();

    expect($output)->toBe($before . 'KADUPUL_TEST_RESULT={"status":"ok","reason":"\\ufffd"}' . PHP_EOL);
})->with('legacy output');

test('buffers end until one cannot be ended', function (bool $flush, string $kept): void {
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

    expect(end_output_buffers($end))->toBeFalse();
    expect(ob_get_level())->toBe($base);
    expect($calls)->toBe(3);
    $this->expectOutputString($kept);
})->with('endings');

test('a buffer whose level does not drop stops the loop', function (): void {
    $level = ob_get_level();
    $calls = 0;

    expect(end_output_buffers(static function () use (&$calls): bool {
        $calls++;

        return true;
    }))->toBeFalse();
    expect($calls)->toBe(1);
    expect(ob_get_level())->toBe($level);
});

test('only a whole command is accepted', function (mixed $command, bool $accepted): void {
    expect(is_command_envelope($command, ['find'], 10))->toBe($accepted);
})->with('envelopes');

test('the result line echoes what the command named', function (): void {
    expect(command_result('MARK', ['actor' => 2, 'action' => 'find', 'id' => 3, 'nonce' => 'n', 'payload' => []], 'ok', ['id' => 3]))->toBe('MARK={"actor":2,"action":"find","request_id":3,"nonce":"n","status":"ok","result":{"id":3}}' . "\n");
    expect(command_result('MARK', 'not a command', 'failed', []))->toBe('MARK={"actor":0,"action":"","request_id":0,"nonce":"","status":"failed","result":[]}' . "\n");
});

test('an editor failure is a refusal or names its class', function (): void {
    $failure = static fn(\Throwable $error): array => editor_failure($error, ['kept' => 1], \OutOfBoundsException::class, RefusedForTest::class, \OverflowException::class);

    expect($failure(new \OutOfBoundsException('gone')))->toBe(['not_found', ['message' => 'gone']]);
    expect($failure(new \OverflowException('stale')))->toBe(['conflict', ['message' => 'stale']]);
    expect($failure(new RefusedForTest('no', 'title', ['a' => 'b'])))->toBe(['rejected', ['message' => 'no', 'field' => 'title', 'parameters' => ['a' => 'b']]]);
    expect($failure(new \JsonException('detail')))->toBe(['rejected', ['message' => 'Invalid command.', 'field' => null, 'parameters' => []]]);
    expect($failure(new \LogicException('detail')))->toBe(['failed', ['error' => 'LogicException']]);
});

test('a form failure keeps the result and logs only the unexpected', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        require_once __DIR__ . '/../../lib/data_input_worker.php';
        require_once __DIR__ . '/../../bin/worker-io.php';
        eval('function cacti_log($message, $output = false, $environ = "") { $GLOBALS["logged"][] = [$message, $environ]; }');
        $GLOBALS['logged'] = [];
        $failure = static fn(\Throwable $error): array => form_failure($error, ['kept' => 1], \OutOfBoundsException::class, RefusedForTest::class, \OverflowException::class, 'Fixture operation', 'FIXTURE');

        expect($failure(new \DataInputWorkerDenied()))->toBe(['denied', ['kept' => 1]]);
        expect($failure(new \OverflowException('stale')))->toBe(['conflict', ['kept' => 1]]);
        expect($failure(new \OutOfBoundsException('gone')))->toBe(['not_found', ['message' => 'gone']]);
        expect($failure(new RefusedForTest('no')))->toBe(['invalid', ['message' => 'no', 'parameters' => [], 'field' => null]]);
        expect($failure(new \InvalidArgumentException('detail')))->toBe(['invalid', ['message' => 'Invalid command.', 'parameters' => [], 'field' => null]]);
        expect(editor_failure(new \DataInputWorkerDenied(), [], \OutOfBoundsException::class, RefusedForTest::class))->toBe(['denied', []]);
        expect($GLOBALS['logged'])->toBe([]);

        $line = __LINE__ + 1;
        expect($failure(new \LogicException('a stored secret')))->toBe(['failed', ['kept' => 1]]);
        expect($GLOBALS['logged'])->toBe([['Fixture operation failed (LogicException at LegacyWorkerIoTest.php:' . $line . ').', 'FIXTURE']]);
    });
});

test('the database is the configured connection and a collector reads only', function (): void {
    $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);

    expect(database_connection(['h:1:d' => $db], 'h:1:d', 2, false))->toBe($db);
    expect($db->getAttribute(\PDO::ATTR_ERRMODE))->toBe(\PDO::ERRMODE_EXCEPTION);
    expect(database_connection(['h:1:d' => $db], 'h:1:d', '1'))->toBe($db);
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
            expect($refused->getMessage())->toBe($message);
        }
    }

    roll_back(null);
    $db->beginTransaction();
    roll_back($db);
    roll_back($db);
    expect($db->inTransaction())->toBeFalse();
});

test('only columns of the chosen directions are listed', function (): void {
    $xml = ['fields' => ['a' => ['direction' => 'input', 'name' => 'A'], 'b' => ['direction' => 'output'], 'c' => 'not a field', 'd' => ['name' => 'D']]];

    expect(data_query_columns($xml, ['input']))->toBe(['a' => 'A']);
    expect(data_query_columns($xml, ['input', 'output']))->toBe(['a' => 'A', 'b' => '']);
    expect(data_query_columns(false, ['input']))->toBe([]);
    expect(data_query_columns(['fields' => 'none'], ['input']))->toBe([]);
});

final class RefusedForTest extends \DomainException
{
    /** @param array<string, string> $parameters */
    public function __construct(string $message, public readonly ?string $field = null, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
