<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateBulkGateway;

use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateTemplateEditorGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

// A worker answer counts only when it is framed, bound to this request, well formed and from a process that exited 0.

const REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function (): void {
    $this->directories = [];
});

afterEach(function (): void {
    foreach ($this->directories as $directory) {
        foreach (['bin/legacy-aggregate-template-editor.php', 'mode.json', 'command.json'] as $file) {
            if (is_file($directory . '/' . $file)) {
                unlink($directory . '/' . $file);
            }
        }
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

test('a selection is read in one call and verified', function (): void {
    [$gateway, , $directory] = gateway('ok');
    $templates = $gateway->select(9, [3, 4]);
    expect($templates)->toBe([['id' => 3, 'name' => 'Edge', 'graphs' => 2, 'revision' => REVISION], ['id' => 4, 'name' => 'Edge', 'graphs' => 2, 'revision' => REVISION]]);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, 'select', 0, ['ids' => [3, 4]]]);
});

test('an unverifiable selection is not returned', function (string $mode): void {
    [$gateway] = gateway($mode);
    $this->expectException(\RuntimeException::class);
    $gateway->select(9, [3, 4]);
})->with('bad selects');

dataset('bad selects', function (): iterable {
    foreach (['select_count', 'select_list', 'select_id', 'select_name', 'select_graphs', 'select_negative', 'select_revision', 'select_short_revision', 'select_missing'] as $mode) {
        yield $mode => [$mode];
    }
});

test('a delete is audited once per template under one correlation and passes the selection exactly', function (): void {
    $selection = new AggregateTemplateSelection([3 => REVISION, 4 => REVISION]);
    [$gateway, $audit, $directory] = gateway('ok');
    $gateway->delete(9, $selection);
    expect(command($directory)['payload'])->toBe(['revisions' => [3 => REVISION, 4 => REVISION]])
        ->and(array_map(static fn(AuditEvent $event): int => (int) $event->targetId, $audit->events))->toBe([3, 4])
        ->and(array_map(static fn(AuditEvent $event): string => $event->action, $audit->events))->toBe(['aggregate-template.delete', 'aggregate-template.delete'])
        ->and(count(array_unique(array_map(static fn(AuditEvent $event): string => $event->correlationId, $audit->events))))->toBe(1)
        ->and(array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events))->toBe([AuditEvent::SUCCEEDED, AuditEvent::SUCCEEDED]);
});

test('refused answers cannot confirm a delete', function (string $mode, string $exception, string $outcome): void {
    [$gateway, $audit] = gateway($mode);
    expect(fn() => $gateway->delete(9, new AggregateTemplateSelection([3 => REVISION])))->toThrow(function (\Throwable $error) use (&$exception, &$mode): void {
        expect($error)->toBeInstanceOf($exception, $mode);
    }, message: 'A refused answer confirmed the delete.');
    expect($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->outcome)->toBe($outcome);
})->with('refusals');

dataset('refusals', function (): iterable {
    foreach (['actor', 'action', 'request_id', 'nonce', 'result'] as $key) {
        yield $key => [$key, \RuntimeException::class, AuditEvent::FAILED];
    }
    yield 'missing framing' => ['missing', \RuntimeException::class, AuditEvent::FAILED];
    yield 'not JSON' => ['garbage', \RuntimeException::class, AuditEvent::FAILED];
    yield 'worker failure' => ['failed', \RuntimeException::class, AuditEvent::FAILED];
    yield 'ok with failed exit' => ['exit', \RuntimeException::class, AuditEvent::FAILED];
    yield 'grant denied' => ['denied', AggregateTemplateAccessDenied::class, AuditEvent::DENIED];
    yield 'stale revision' => ['conflict', AggregateTemplateConflict::class, AuditEvent::FAILED];
    yield 'missing template' => ['not_found', AggregateTemplateNotFound::class, AuditEvent::FAILED];
    yield 'refused input' => ['invalid', \InvalidArgumentException::class, AuditEvent::FAILED];
});

test('the workers messages survive and an empty one gets a default', function (): void {
    [$gateway] = gateway('not_found');
    try {
        $gateway->select(9, [3]);
        $this->fail('A missing template was returned.');
    } catch (AggregateTemplateNotFound $error) {
        expect($error->getMessage())->toBe('Gone.');
    }
    foreach (['not_found_blank' => [AggregateTemplateNotFound::class, 'Aggregate template not found.'], 'invalid_blank' => [AggregateTemplateRejected::class, 'Invalid command.']] as $mode => [$exception, $message]) {
        [$gateway] = gateway($mode);
        expect(fn() => $gateway->select(9, [3]))->toThrow(function (\Throwable $error) use (&$exception, &$message): void {
            expect([$error::class, $error->getMessage()])->toBe([$exception, $message]);
        }, message: 'A refused answer was returned.');
    }
});

test('an audit failure does not change a confirmed delete', function (): void {
    [$gateway, $audit] = gateway('ok');
    $audit->failing = true;
    $gateway->delete(9, new AggregateTemplateSelection([3 => REVISION]));
    expect($audit->events)->toBe([]);
});

test('a hung worker is not confirmed', function (): void {
    [, $audit, $directory] = gateway('hang');
    $short = new LegacyAggregateTemplateEditorGateway(database(), $audit, $directory, 1.0);
    $started = microtime(true);
    expect(fn() => $short->delete(9, new AggregateTemplateSelection([3 => REVISION])))->toThrow(function (\RuntimeException $error): void {
        expect($error)->not->toBeInstanceOf(AggregateTemplateConflict::class);
    }, message: 'A worker that never answered was confirmed.');
    expect(microtime(true) - $started)->toBeLessThan(10.0)
        ->and($audit->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

/** @return array<string, mixed> */
function command(string $directory): array
{
    return json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
}

function database(): DatabaseConnection
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);

    return $database;
}

/** @return array{LegacyAggregateTemplateEditorGateway, object{events: list<AuditEvent>, failing: bool}, string} */
function gateway(string $mode): array
{
    $directory = sys_get_temp_dir() . '/aggregate-template-bulk-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    test()->directories = [...test()->directories, $directory];
    file_put_contents($directory . '/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/bin/legacy-aggregate-template-editor.php', <<<'PHP'
<?php
$input = stream_get_contents(STDIN);
file_put_contents('command.json', $input);
$c = json_decode($input, true);
$mode = json_decode(file_get_contents('mode.json'), true);
if ($mode === 'hang') { sleep(30); exit; }
$rev = str_repeat('b', 64);
$templates = [];
foreach ($c['payload']['ids'] ?? [] as $id) { $templates[] = ['id' => $id, 'name' => 'Edge', 'graphs' => 2, 'revision' => $rev]; }
$result = $c['action'] === 'select' ? ['templates' => $templates] : [];
if ($mode === 'select_count') $result['templates'] = [$templates[0]];
if ($mode === 'select_list') $result['templates'] = ['a' => $templates[0], 'b' => $templates[1]];
if ($mode === 'select_id') $result['templates'][1]['id'] = 9;
if ($mode === 'select_name') $result['templates'][0]['name'] = 7;
if ($mode === 'select_graphs') $result['templates'][0]['graphs'] = '2';
if ($mode === 'select_negative') $result['templates'][0]['graphs'] = -1;
if ($mode === 'select_revision') $result['templates'][0]['revision'] = 7;
if ($mode === 'select_short_revision') $result['templates'][0]['revision'] = 'abc';
if ($mode === 'select_missing') unset($result['templates']);
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid'], true)) $r['status'] = $mode;
if ($mode === 'not_found') $r['result'] = ['message' => 'Gone.'];
if ($mode === 'not_found_blank') $r['status'] = 'not_found';
if ($mode === 'invalid_blank') $r['status'] = 'invalid';
if ($mode === 'missing') { echo 'NO_RESULT'; exit; }
if ($mode === 'garbage') { echo "KADUPUL_AGGREGATE_TEMPLATE_RESULT={not json}\n"; exit; }
echo "legacy output\n", 'KADUPUL_AGGREGATE_TEMPLATE_RESULT=', json_encode($r), PHP_EOL;
exit($mode === 'exit' ? 1 : 0);
PHP);
    $audit = new class implements AuditTrail {
        /** @var list<AuditEvent> */
        public array $events = [];
        public bool $failing = false;

        public function record(AuditEvent $event): void
        {
            if ($this->failing) {
                throw new \RuntimeException('audit store down');
            }
            $this->events[] = $event;
        }
    };

    return [new LegacyAggregateTemplateEditorGateway(database(), $audit, $directory), $audit, $directory];
}
