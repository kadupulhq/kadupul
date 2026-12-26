<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateEditorGateway;

use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateTemplateEditorGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

// An editor answer counts only when it is framed, bound to this request, well formed and from a process that exited 0.

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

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

test('an existing template is read in one call and verified', function (): void {
    [$gateway, , $directory] = gateway('ok');
    $form = $gateway->find(9, 3);
    expect([$form['template']['id'], $form['revision'], $form['graphs'], $form['graph_template']['name']])->toBe([3, REVISION, 2, 'Traffic']);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, 'find', 3, []]);
});

test('the first step of a new template lists the graph templates and the second opens the form', function (): void {
    [$gateway, , $directory] = gateway('ok');
    $first = $gateway->find(9, 0);
    expect([$first['template'], $first['graph_template'], $first['revision']])->toBe([null, null, ''])
        ->and(array_values(array_intersect_key(command($directory), array_flip(['actor', 'action', 'id', 'payload']))))->toBe([9, 'find', 0, []]);
    $second = $gateway->find(9, 0, 4);
    expect($second['graph_template']['id'])->toBe(4)
        ->and(command($directory)['payload'])->toBe(['graph_template_id' => 4]);
});

test('an unverifiable form is not returned', function (string $mode, int $id, int $graphTemplateId): void {
    [$gateway] = gateway($mode);
    $this->expectException(\RuntimeException::class);
    $gateway->find(9, $id, $graphTemplateId);
})->with('unverifiable forms');

dataset('unverifiable forms', function (): iterable {
    yield 'template for another id' => ['find_id', 3, 0];
    yield 'template of another graph template' => ['find_graph_template', 3, 0];
    yield 'template not an object' => ['find_template_scalar', 3, 0];
    yield 'template for a new one' => ['find_new_template', 0, 0];
    yield 'no template for an existing one' => ['find_no_template', 3, 0];
    yield 'no graph template for an existing one' => ['find_no_chosen', 3, 0];
    yield 'another graph template than chosen' => ['find_other_chosen', 0, 4];
    yield 'graph template without an id' => ['find_chosen_id', 0, 4];
    yield 'revision missing' => ['find_revision', 3, 0];
    yield 'revision of a new template' => ['find_new_revision', 0, 0];
    yield 'graphs negative' => ['find_graphs', 3, 0];
    yield 'list not a list' => ['find_list', 3, 0];
    yield 'fields missing' => ['find_fields', 3, 0];
    yield 'helpers missing' => ['find_helpers', 3, 0];
    yield 'choices missing' => ['find_choices', 3, 0];
});

test('a save is audited with its target and passes the edit exactly', function (): void {
    $edit = edit();
    [$gateway, $audit, $directory] = gateway('ok');
    $saved = $gateway->save(9, 3, $edit, REVISION);
    expect([$saved->id, $saved->changed, $saved->graphs, $saved->nothingToRegenerate()])->toBe([3, true, 2, false]);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, 'save', 3, ['settings' => $edit->toArray(), 'revision' => REVISION]])
        ->and(array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->outcome], $audit->events))->toBe([['aggregate-template.save', '3', AuditEvent::SUCCEEDED]]);
});

test('a new template is audited as new until it has an id', function (): void {
    [$gateway, $audit] = gateway('new');
    $saved = $gateway->save(9, 0, edit(), null);
    expect([$saved->id, $saved->changed, $saved->graphs, $saved->nothingToRegenerate()])->toBe([7, true, 0, true])
        ->and($audit->events[0]->targetId)->toBe('7');
    [$gateway, $audit] = gateway('conflict');
    try {
        $gateway->save(9, 0, edit(), null);
        $this->fail('A refused save was confirmed.');
    } catch (AggregateTemplateConflict) {
        expect($audit->events[0]->targetId)->toBe('new');
    }
});

test('an unchanged save is not a regeneration', function (): void {
    [$gateway] = gateway('unchanged');
    $saved = $gateway->save(9, 3, edit(), REVISION);
    expect([$saved->changed, $saved->graphs, $saved->nothingToRegenerate()])->toBe([false, 0, false]);
});

test('refused answers cannot confirm a save', function (string $mode, string $exception, string $outcome): void {
    [$gateway, $audit] = gateway($mode);
    expect(fn() => $gateway->save(9, 3, edit(), REVISION))->toThrow(function (\Throwable $error) use (&$exception, &$mode): void {
        expect($error)->toBeInstanceOf($exception, $mode);
    }, message: 'A refused answer confirmed the save.');
    expect($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->outcome)->toBe($outcome);
})->with('refusals');

dataset('refusals', function (): iterable {
    foreach (['actor', 'action', 'request_id', 'nonce', 'result', 'missing', 'garbage', 'failed', 'exit', 'save_id', 'save_other_id', 'save_changed', 'save_graphs', 'save_unchanged_graphs'] as $mode) {
        yield $mode => [$mode, \RuntimeException::class, AuditEvent::FAILED];
    }
    yield 'grant denied' => ['denied', AggregateTemplateAccessDenied::class, AuditEvent::DENIED];
    yield 'stale revision' => ['conflict', AggregateTemplateConflict::class, AuditEvent::FAILED];
    yield 'missing template' => ['not_found', AggregateTemplateNotFound::class, AuditEvent::FAILED];
    yield 'refused input' => ['invalid', AggregateTemplateRejected::class, AuditEvent::FAILED];
    yield 'regeneration failed' => ['regeneration_failed', AggregateTemplateRegenerationFailed::class, AuditEvent::FAILED];
});

test('the workers refusal keeps its field and parameters', function (): void {
    [$gateway] = gateway('invalid');
    try {
        $gateway->save(9, 3, edit(), REVISION);
        $this->fail('A refused save was confirmed.');
    } catch (AggregateTemplateRejected $error) {
        expect([$error->getMessage(), $error->parameters, $error->field])->toBe(['Enter at most %count% characters.', ['%count%' => '64'], 'name']);
    }
    [$gateway] = gateway('invalid_blank');
    expect(fn() => $gateway->save(9, 3, edit(), REVISION))->toThrow(function (AggregateTemplateRejected $error): void {
        expect([$error->getMessage(), $error->parameters, $error->field])->toBe(['Invalid command.', [], null]);
    }, message: 'A refused save was confirmed.');
});

test('an audit failure does not change a confirmed save', function (): void {
    [$gateway, $audit] = gateway('ok');
    $audit->failing = true;
    expect($gateway->save(9, 3, edit(), REVISION)->id)->toBe(3)
        ->and($audit->events)->toBe([]);
});

test('a hung worker is not confirmed', function (): void {
    [, $audit, $directory] = gateway('hang');
    $short = new LegacyAggregateTemplateEditorGateway(database(), $audit, $directory, 1.0);
    $started = microtime(true);
    expect(fn() => $short->find(9, 3))->toThrow(function (\RuntimeException $error): void {
        expect($error)->not->toBeInstanceOf(AggregateTemplateConflict::class);
    }, message: 'A worker that never answered was confirmed.');
    expect(microtime(true) - $started)->toBeLessThan(10.0);
});

function edit(): AggregateTemplateEdit
{
    return AggregateTemplateEdit::fromArray(['name' => 'Edge', 'graph_template_id' => 1, 'gprint_prefix' => '', 'gprint_format' => false, 'graph_type' => 8, 'total' => 1, 'total_type' => 1,
        'total_prefix' => '', 'order_type' => 1, 'parameters' => ['height' => ['override' => true, 'value' => '120']], 'items' => [5 => ['color_template' => 0, 'skip' => false, 'total' => true]]]);
}

/** @return array<string, mixed> */
function command(string $directory): array
{
    return json_decode((string) file_get_contents($directory . '/command.json'), true, 16, JSON_THROW_ON_ERROR);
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
    $directory = sys_get_temp_dir() . '/aggregate-template-editor-' . bin2hex(random_bytes(8));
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
$rev = str_repeat('c', 64);
$id = $c['id'];
$chosenId = $id > 0 ? 1 : ($c['payload']['graph_template_id'] ?? 0);
$chosen = $chosenId > 0 ? ['id' => $chosenId, 'name' => 'Traffic'] : null;
$template = $id > 0 ? ['id' => $id, 'name' => 'Edge', 'graph_template_id' => $chosenId] : null;
$result = ['template' => $template, 'graph_template' => $chosen, 'revision' => $id > 0 ? $rev : '', 'graphs' => 2, 'graph_templates' => [['id' => 1, 'name' => 'Traffic']]];
if ($chosen !== null) { $result += ['fields' => [], 'items' => [], 'color_templates' => [], 'choices' => [], 'defaults' => [], 'helpers' => '|host_description|']; }
if ($c['action'] === 'save') { $result = ['id' => $mode === 'new' ? 7 : $id, 'changed' => $mode !== 'unchanged', 'graphs' => $mode === 'new' || $mode === 'unchanged' ? 0 : 2]; }
switch ($mode) {
  case 'find_id': $result['template']['id'] = 99; break;
  case 'find_graph_template': $result['template']['graph_template_id'] = 99; break;
  case 'find_template_scalar': $result['template'] = 'x'; break;
  case 'find_new_template': $result['template'] = ['id' => 0, 'graph_template_id' => 1]; break;
  case 'find_no_template': $result['template'] = null; break;
  case 'find_no_chosen': $result['graph_template'] = null; break;
  case 'find_other_chosen': $result['graph_template']['id'] = 9; break;
  case 'find_chosen_id': $result['graph_template'] = ['id' => 'x']; break;
  case 'find_revision': $result['revision'] = 7; break;
  case 'find_new_revision': $result['revision'] = $rev; break;
  case 'find_graphs': $result['graphs'] = -1; break;
  case 'find_list': $result['graph_templates'] = ['a' => 1]; break;
  case 'find_fields': $result['fields'] = 'x'; break;
  case 'find_helpers': $result['helpers'] = 5; break;
  case 'find_choices': $result['choices'] = 'x'; break;
  case 'save_id': $result['id'] = 0; break;
  case 'save_other_id': $result['id'] = 4; break;
  case 'save_changed': $result['changed'] = 1; break;
  case 'save_graphs': $result['graphs'] = -1; break;
  case 'save_unchanged_graphs': $result['changed'] = false; break;
}
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid', 'regeneration_failed'], true)) $r['status'] = $mode;
if ($mode === 'invalid') $r['result'] = ['message' => 'Enter at most %count% characters.', 'parameters' => ['%count%' => '64', 'x' => 1], 'field' => 'name'];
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
