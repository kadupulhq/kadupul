<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateEditorGateway;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateEditorGateway;
use Kadupul\Platform\Contract\DatabaseConnection;

// The worker answer is trusted only when it is framed, bound to this request, well formed and from a process that exited 0.

beforeEach(function (): void {
    $this->directories = [];
});

afterEach(function (): void {
    foreach ($this->directories as $directory) {
        foreach (['bin/legacy-device-template-editor.php', 'mode.json', 'command.json'] as $file) {
            if (is_file($directory . '/' . $file)) {
                unlink($directory . '/' . $file);
            }
        }
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

test('rejected worker answers cannot confirm a change', function (string $mode, string $exception, string $outcome): void {
    foreach (['save', 'link', 'unlink'] as $operation) {
        [$gateway, $audit] = gateway($mode);
        expect(fn() => match ($operation) {
            'save' => $gateway->save(9, 3, settings(), 'rev'),
            'link' => $gateway->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5),
            'unlink' => $gateway->unlink(9, 3, DeviceTemplateEditorGateway::DATA_QUERY, 5),
        })->toThrow(function (\Throwable $error) use (&$exception, &$operation, &$mode): void {
            expect($error)->toBeInstanceOf($exception, $operation . ' ' . $mode);
        }, message: 'A rejected answer confirmed the ' . $operation . '.');
        expect($audit->events)->toHaveCount(1)
            ->and([$audit->events[0]->action, $audit->events[0]->targetType, $audit->events[0]->targetId, $audit->events[0]->outcome])->toBe(['device-template.' . $operation, 'device-template', '3', $outcome]);
    }
})->with('rejected answers');

dataset('rejected answers', function (): iterable {
    foreach (['actor', 'action', 'request_id', 'nonce', 'result'] as $key) {
        yield $key => [$key, \RuntimeException::class, AuditEvent::FAILED];
    }
    yield 'missing framing' => ['missing', \RuntimeException::class, AuditEvent::FAILED];
    yield 'malformed JSON' => ['malformed', \RuntimeException::class, AuditEvent::FAILED];
    yield 'malformed braced JSON' => ['malformed_braced', \RuntimeException::class, AuditEvent::FAILED];
    yield 'worker failure' => ['failed', \RuntimeException::class, AuditEvent::FAILED];
    yield 'ok with failed exit' => ['exit', \RuntimeException::class, AuditEvent::FAILED];
    yield 'unknown status' => ['unknown', \RuntimeException::class, AuditEvent::FAILED];
    yield 'grant denied' => ['denied', InventoryAccessDenied::class, AuditEvent::DENIED];
    yield 'stale revision' => ['conflict', DeviceTemplateConflict::class, AuditEvent::FAILED];
    yield 'missing template' => ['not_found', DeviceTemplateNotFound::class, AuditEvent::FAILED];
    yield 'refused input' => ['invalid', DeviceTemplateRejected::class, AuditEvent::FAILED];
});

test('a save other than the requested template is not confirmed', function (): void {
    foreach (['target', 'zero'] as $mode) {
        [$gateway, $audit] = gateway($mode);
        expect(fn() => $gateway->save(9, 3, settings(), 'rev'))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('Save outcome is unknown');
        }, message: 'Another template was accepted.');
        expect($audit->events[0]->outcome)->toBe(AuditEvent::FAILED);
    }
});

test('a refusal keeps its field and parameters', function (): void {
    [$gateway] = gateway('invalid');
    try {
        $gateway->save(9, 3, settings(), 'rev');
        $this->fail('The refusal was not raised.');
    } catch (DeviceTemplateRejected $error) {
        expect([$error->field, $error->parameters])->toBe(['class', ['%count%' => '40']]);
    }
    [$gateway] = gateway('invalid_bare');
    expect(fn() => $gateway->save(9, 3, settings(), 'rev'))->toThrow(function (DeviceTemplateRejected $error): void {
        expect([$error->getMessage(), $error->parameters, $error->field])->toBe(['Invalid command.', [], null]);
    }, message: 'The refusal was not raised.');
});

test('not found keeps the workers message or a fixed one', function (): void {
    [$gateway] = gateway('not_found');
    try {
        $gateway->find(9, 3);
        $this->fail('Not found was not raised.');
    } catch (DeviceTemplateNotFound $error) {
        expect($error->getMessage())->toBe('Device template not found.');
    }
    [$gateway] = gateway('not_found_bare');
    expect(fn() => $gateway->find(9, 3))->toThrow(function (DeviceTemplateNotFound $error): void {
        expect($error->getMessage())->toBe('Device template not found.');
    }, message: 'Not found was not raised.');
});

test('confirmed changes audit their outcome and pass exactly the validated payload', function (): void {
    foreach (['ok' => AuditEvent::SUCCEEDED, 'audit_failure' => AuditEvent::SUCCEEDED] as $mode => $outcome) {
        [$gateway, $audit, $directory] = gateway($mode);
        expect($gateway->save(9, 3, settings(), 'rev'))->toBe(['id' => 3], $mode)
            ->and([$audit->events[0]->decision, $audit->events[0]->outcome])->toBe([AuditEvent::ALLOWED, $outcome], $mode);
        $command = json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
        expect($command['payload'])->toBe(['settings' => settings()->columns(), 'revision' => 'rev'])
            ->and([$command['actor'], $command['action'], $command['id']])->toBe([9, 'save', 3]);
    }
    [$gateway, $audit, $directory] = gateway('ok');
    $gateway->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5);
    $gateway->unlink(9, 3, DeviceTemplateEditorGateway::DATA_QUERY, 6);
    expect(array_map(static fn(AuditEvent $event): string => $event->action, $audit->events))->toBe(['device-template.link', 'device-template.unlink'])
        ->and(array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events))->toBe([AuditEvent::SUCCEEDED, AuditEvent::SUCCEEDED]);
    $command = json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
    expect($command['payload'])->toBe(['kind' => 'data-query', 'item' => 6]);
    [$gateway, $audit] = gateway('created');
    expect($gateway->save(9, 0, settings(), ''))->toBe(['id' => 11])
        ->and($audit->events[0]->targetId)->toBe('11');
});

test('a slow worker is stopped and not treated as confirmed', function (): void {
    [$gateway, $audit, $directory] = gateway('ok');
    // The reflection keeps the production timeout out of the test run time.
    $timeout = new \ReflectionClassConstant(LegacyDeviceTemplateEditorGateway::class, 'TIMEOUT');
    expect($timeout->getValue() > 0 && $timeout->getValue() <= 120.0)->toBeTrue();
    file_put_contents($directory . '/mode.json', json_encode('hang', JSON_THROW_ON_ERROR));
    $slow = new LegacyDeviceTemplateEditorGateway(database(), $audit, $directory, 1.0);
    $started = microtime(true);
    expect(fn() => $slow->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5))->toThrow(function (\Throwable $error): void {
        expect($error)->not->toBeInstanceOf(DeviceTemplateConflict::class);
    }, message: 'A worker that never answered was confirmed.');
    expect(microtime(true) - $started)->toBeLessThan(10.0)
        ->and($audit->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('find verifies the row and lists', function (string $mode, int $id, bool $valid): void {
    [$gateway] = gateway($mode);
    if (!$valid) {
        $this->expectException(\RuntimeException::class);
    }
    $state = $gateway->find(9, $id);
    expect($state['classes'])->toBe(['router' => 'Network Router'])
        ->and($state['template']['id'] ?? null)->toBe($id === 0 ? null : 3)
        ->and($state['graph_templates'])->toBe([['id' => 5, 'name' => 'Traffic']]);
})->with('find answers');

dataset('find answers', function (): iterable {
    yield 'stored template' => ['find', 3, true];
    yield 'new template' => ['find_new', 0, true];
    yield 'row for another id' => ['find_target', 3, false];
    yield 'row with a wrong type' => ['find_type', 3, false];
    yield 'no row for an existing id' => ['find_new', 3, false];
    yield 'revision not text' => ['find_revision', 3, false];
    yield 'class label not text' => ['find_class', 3, false];
    yield 'empty class key' => ['find_class_key', 3, false];
    yield 'list not a list' => ['find_list', 3, false];
    yield 'list item without a name' => ['find_item', 3, false];
    yield 'list missing' => ['find_missing_list', 3, false];
});

function settings(): DeviceTemplateSettings
{
    return new DeviceTemplateSettings('Edge', 'router');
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

/** @return array{LegacyDeviceTemplateEditorGateway, object{events: list<AuditEvent>}, string} */
function gateway(string $mode): array
{
    $directory = sys_get_temp_dir() . '/device-template-gateway-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    test()->directories = [...test()->directories, $directory];
    file_put_contents($directory . '/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/bin/legacy-device-template-editor.php', <<<'PHP'
<?php
$input = stream_get_contents(STDIN);
file_put_contents('command.json', $input);
$c = json_decode($input, true);
$mode = json_decode(file_get_contents('mode.json'), true);
if ($mode === 'hang') { sleep(30); exit; }
$row = ['id' => $c['id'], 'name' => 'Edge', 'class' => 'router'];
$list = [['id' => 5, 'name' => 'Traffic']];
$result = str_starts_with($mode, 'find')
    ? ['template' => $mode === 'find_new' ? null : $row, 'revision' => 'rev', 'classes' => ['router' => 'Network Router'], 'graph_templates' => $list, 'data_queries' => [], 'available_graph_templates' => [], 'available_data_queries' => []]
    : ['id' => $c['id'] > 0 ? $c['id'] : 11];
if ($mode === 'find_target') $result['template']['id'] = 4;
if ($mode === 'find_type') $result['template']['name'] = 7;
if ($mode === 'find_revision') $result['revision'] = 7;
if ($mode === 'find_class') $result['classes'] = ['router' => 7];
if ($mode === 'find_class_key') $result['classes'] = ['' => 'x'];
if ($mode === 'find_list') $result['graph_templates'] = ['a' => $list[0]];
if ($mode === 'find_item') $result['graph_templates'] = [['id' => 5]];
if ($mode === 'find_missing_list') unset($result['data_queries']);
if ($mode === 'target') $result['id'] = 4;
if ($mode === 'zero') $result['id'] = 0;
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid'], true)) $r['status'] = $mode;
if ($mode === 'unknown') $r['status'] = 'maybe';
if ($mode === 'not_found') $r['result'] = ['message' => 'Device template not found.'];
if ($mode === 'not_found_bare') { $r['status'] = 'not_found'; $r['result'] = []; }
if ($mode === 'invalid') $r['result'] = ['message' => 'Enter at most %count% characters.', 'parameters' => ['%count%' => '40', 'bad' => 1], 'field' => 'class'];
if ($mode === 'invalid_bare') { $r['status'] = 'invalid'; $r['result'] = []; }
if ($mode === 'missing') { echo 'NO_RESULT'; exit; }
if ($mode === 'malformed') { echo 'KADUPUL_DEVICE_TEMPLATE_RESULT=broken', PHP_EOL; exit; }
if ($mode === 'malformed_braced') { echo 'KADUPUL_DEVICE_TEMPLATE_RESULT={broken}', PHP_EOL; exit; }
echo "legacy output\n", 'KADUPUL_DEVICE_TEMPLATE_RESULT=', json_encode($r), PHP_EOL;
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

    return [new LegacyDeviceTemplateEditorGateway(database(), $audit, $directory), $audit, $directory];
}
