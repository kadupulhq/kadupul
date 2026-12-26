<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataQueryGateway;

use Kadupul\DataInput\Application\DataInputConflict;
use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\DataInput\Domain\DataInputNotFound;
use Kadupul\DataInput\Domain\DataQueryRejected;
use Kadupul\DataInput\Domain\DataQuerySettings;
use Kadupul\DataInput\Infrastructure\Legacy\LegacyDataQueryGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

// The worker answer is trusted only when it is framed, bound to this request and well formed.

beforeEach(function (): void {
    $this->directories = [];
});

afterEach(function (): void {
    foreach ($this->directories as $directory) {
        foreach (['bin/legacy-data-query.php', 'mode.json', 'command.json'] as $file) {
            if (is_file($directory . '/' . $file)) {
                unlink($directory . '/' . $file);
            }
        }
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

test('rejected worker answers cannot confirm a save', function (string $mode, string $exception, string $message, string $outcome): void {
    [$gateway, $audit] = gateway($mode);
    expect(fn() => $gateway->save(9, 3, settings(), 'rev'))->toThrow(function (\Throwable $error) use (&$exception, &$message): void {
        expect($error)->toBeInstanceOf($exception)
            ->and($error->getMessage())->toContain($message);
    }, message: 'A rejected answer confirmed the save.');
    expect($audit->events)->toHaveCount(1)
        ->and([$audit->events[0]->action, $audit->events[0]->targetType, $audit->events[0]->targetId, $audit->events[0]->outcome])->toBe(['data-query.save', 'data-query', '3', $outcome]);
})->with('rejected saves');

dataset('rejected saves', function (): iterable {
    foreach (['actor', 'action', 'request_id', 'nonce', 'result'] as $key) {
        yield $key => [$key, \RuntimeException::class, 'could not be verified', AuditEvent::FAILED];
    }
    yield 'missing framing' => ['missing', \RuntimeException::class, 'outcome is unknown', AuditEvent::FAILED];
    yield 'malformed JSON' => ['malformed', \RuntimeException::class, 'outcome is unknown', AuditEvent::FAILED];
    yield 'malformed braced JSON' => ['malformed_braced', \RuntimeException::class, 'outcome is unknown', AuditEvent::FAILED];
    yield 'other id saved' => ['target', \RuntimeException::class, 'Save outcome is unknown', AuditEvent::FAILED];
    yield 'partial not boolean' => ['partial_type', \RuntimeException::class, 'Save outcome is unknown', AuditEvent::FAILED];
    yield 'worker failure' => ['failed', \RuntimeException::class, 'Operation failed', AuditEvent::FAILED];
    yield 'ok with failed exit' => ['exit', \RuntimeException::class, 'Operation failed', AuditEvent::FAILED];
    yield 'grant denied' => ['denied', DataInputDenied::class, 'Access denied', AuditEvent::DENIED];
    yield 'stale revision' => ['conflict', DataInputConflict::class, 'changed since you opened', AuditEvent::FAILED];
    yield 'missing query' => ['not_found', DataInputNotFound::class, 'Data query not found.', AuditEvent::FAILED];
    yield 'refused settings' => ['invalid', DataQueryRejected::class, 'readable XML file', AuditEvent::FAILED];
});

test('a refusal keeps its field and parameters', function (): void {
    [$gateway] = gateway('invalid');
    expect(fn() => $gateway->save(9, 3, settings(), 'rev'))->toThrow(function (DataQueryRejected $error): void {
        expect([$error->field, $error->parameters])->toBe(['xml_path', ['%count%' => '255']]);
    }, message: 'The refusal was not raised.');
});

test('confirmed saves audit their outcome', function (): void {
    foreach (['ok' => AuditEvent::SUCCEEDED, 'partial' => AuditEvent::FAILED, 'audit_failure' => AuditEvent::SUCCEEDED] as $mode => $outcome) {
        [$gateway, $audit, $directory] = gateway($mode);
        expect($gateway->save(9, 3, settings(), 'rev'))->toBe(['id' => 3, 'partial' => $mode === 'partial'], $mode)
            ->and([$audit->events[0]->decision, $audit->events[0]->outcome])->toBe([AuditEvent::ALLOWED, $outcome], $mode);
        // The worker receives exactly the validated columns and the revision.
        $command = json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
        expect($command['payload'])->toBe(['settings' => settings()->columns(), 'revision' => 'rev'])
            ->and([$command['actor'], $command['action'], $command['id']])->toBe([9, 'save', 3]);
    }
    [$gateway, $audit] = gateway('created');
    expect($gateway->save(9, 0, settings(), ''))->toBe(['id' => 11, 'partial' => false])
        ->and($audit->events[0]->targetId)->toBe('11');
});

test('find verifies the row and choices', function (string $mode, int $id, bool $valid): void {
    [$gateway] = gateway($mode);
    if (!$valid) {
        $this->expectException(\RuntimeException::class);
    }
    $state = $gateway->find(9, $id);
    expect($state['inputs'])->toBe([2 => 'SNMP'])
        ->and($state['query']['id'] ?? null)->toBe($id === 0 ? null : 3);
})->with('find answers');

dataset('find answers', function (): iterable {
    yield 'stored query' => ['find', 3, true];
    yield 'new query' => ['find_new', 0, true];
    yield 'row for another id' => ['find_target', 3, false];
    yield 'row with a wrong type' => ['find_type', 3, false];
    yield 'no row for an existing id' => ['find_new', 3, false];
    yield 'unknown XML state' => ['find_xml', 3, false];
    yield 'choice name not text' => ['find_choice', 3, false];
});

function settings(): DataQuerySettings
{
    return new DataQuerySettings('Interfaces', '', '<path_cacti>/resource/snmp_queries/interface.xml', 2);
}

/** @return array{LegacyDataQueryGateway, object{events: list<AuditEvent>}, string} */
function gateway(string $mode): array
{
    $directory = sys_get_temp_dir() . '/data-query-gateway-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    test()->directories = [...test()->directories, $directory];
    file_put_contents($directory . '/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/bin/legacy-data-query.php', <<<'PHP'
<?php
$input = stream_get_contents(STDIN);
file_put_contents('command.json', $input);
$c = json_decode($input, true);
$mode = json_decode(file_get_contents('mode.json'), true);
$row = ['id' => $c['id'], 'name' => 'Interfaces', 'description' => '', 'xml_path' => 'x', 'data_input_id' => 2];
$result = str_starts_with($mode, 'find')
    ? ['query' => $mode === 'find_new' ? null : $row, 'revision' => 'rev', 'xml' => 'found', 'inputs' => ['2' => 'SNMP']]
    : ['id' => $c['id'] > 0 ? $c['id'] : 11, 'partial' => $mode === 'partial'];
if ($mode === 'find_target') $result['query']['id'] = 4;
if ($mode === 'find_type') $result['query']['data_input_id'] = '2';
if ($mode === 'find_xml') $result['xml'] = 'maybe';
if ($mode === 'find_choice') $result['inputs'] = [2 => 7];
if ($mode === 'target') $result['id'] = 4;
if ($mode === 'partial_type') $result['partial'] = 'no';
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid'], true)) $r['status'] = $mode;
if ($mode === 'not_found') $r['result'] = ['message' => 'Data query not found.'];
if ($mode === 'invalid') $r['result'] = ['message' => 'Enter the path of a readable XML file under the resource directory.', 'parameters' => ['%count%' => '255', 'bad' => 1], 'field' => 'xml_path'];
if ($mode === 'missing') { echo 'NO_RESULT'; exit; }
if ($mode === 'malformed') { echo 'KADUPUL_DATA_QUERY_RESULT=broken', PHP_EOL; exit; }
if ($mode === 'malformed_braced') { echo 'KADUPUL_DATA_QUERY_RESULT={broken}', PHP_EOL; exit; }
echo "legacy output\n", 'KADUPUL_DATA_QUERY_RESULT=', json_encode($r), PHP_EOL;
exit($mode === 'exit' ? 1 : 0);
PHP);
    $audit = new class ($mode === 'audit_failure') implements AuditTrail {
        /** @var list<AuditEvent> */
        public array $events = [];

        public function __construct(private readonly bool $fail) {}

        public function record(AuditEvent $event): void
        {
            $this->events[] = $event;
            if ($this->fail) {
                throw new \RuntimeException('Audit sink unavailable.');
            }
        }
    };
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);

    return [new LegacyDataQueryGateway($database, $audit, $directory), $audit, $directory];
}
