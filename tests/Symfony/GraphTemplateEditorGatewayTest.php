<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateEditorGateway;

use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGraphTemplateEditorGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

// A worker answer counts only when it is framed, bound to this request, well formed and from a process that exited 0.

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

beforeEach(function (): void {
    $this->directories = [];
});

afterEach(function (): void {
    foreach ($this->directories as $directory) {
        foreach (['bin/legacy-graph-template-editor.php', 'mode.json', 'command.json'] as $file) {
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
    expect([$form['template']['id'], $form['revision'], $form['graphs'], $form['graph_template_graph_id']])->toBe([3, REVISION, 2, 4]);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, 'find', 3, []]);
    $new = $gateway->find(9, 0);
    expect([$new['template'], $new['revision'], $new['graph_template_graph_id'], $new['items_revision']])->toBe([null, '', 0, ''])
        ->and($form['items_revision'])->toBe(REVISION);
});

test('an unverifiable form is not returned', function (string $mode, int $id): void {
    [$gateway] = gateway($mode);
    $this->expectException(\RuntimeException::class);
    $gateway->find(9, $id);
})->with('unverifiable forms');

dataset('unverifiable forms', function (): iterable {
    yield 'template for another id' => ['find_id', 3];
    yield 'template not an object' => ['find_template_scalar', 3];
    yield 'template for a new one' => ['find_new_template', 0];
    yield 'no template for an existing one' => ['find_no_template', 3];
    yield 'template flags not booleans' => ['find_flags', 3];
    yield 'template without a name' => ['find_name', 3];
    yield 'row id negative' => ['find_row', 3];
    yield 'revision missing' => ['find_revision', 3];
    yield 'revision of a new template' => ['find_new_revision', 0];
    yield 'graphs negative' => ['find_graphs', 3];
    yield 'fields not a list' => ['find_fields', 3];
    yield 'no fields' => ['find_no_fields', 3];
    yield 'items missing' => ['find_items', 3];
    yield 'inputs not a list' => ['find_inputs', 3];
    yield 'field without a name' => ['find_field_name', 3];
    yield 'item without an id' => ['find_item', 3];
    yield 'input without a name' => ['find_input', 3];
    yield 'new template with a graph row' => ['find_new_row', 0];
    yield 'items revision missing' => ['find_items_revision', 3];
    yield 'items revision of another shape' => ['find_items_revision_shape', 3];
    yield 'items revision of a new template' => ['find_new_items_revision', 0];
});

test('a template without its graph row is opened so that a save can create it', function (): void {
    [$gateway] = gateway('row_zero');
    expect($gateway->find(9, 3)['graph_template_graph_id'])->toBe(0);
});

test('a save is audited with its target and passes the edit exactly', function (): void {
    $edit = edit();
    [$gateway, $audit, $directory] = gateway('ok');
    $saved = $gateway->save(9, 3, $edit, REVISION);
    expect([$saved->id, $saved->graphs])->toBe([3, 2]);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, 'save', 3, ['settings' => $edit->toArray(), 'revision' => REVISION]])
        ->and(array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->outcome], $audit->events))->toBe([['graph-template.save', '3', AuditEvent::SUCCEEDED]]);
});

test('a new template is audited as new until it has an id', function (): void {
    [$gateway, $audit] = gateway('new');
    $saved = $gateway->save(9, 0, edit(), null);
    expect([$saved->id, $saved->graphs])->toBe([7, 0])
        ->and($audit->events[0]->targetId)->toBe('7');
    [$gateway, $audit] = gateway('conflict');
    try {
        $gateway->save(9, 0, edit(), null);
        $this->fail('A refused save was confirmed.');
    } catch (GraphTemplateConflict) {
        expect($audit->events[0]->targetId)->toBe('new');
    }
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
    foreach (['actor', 'action', 'request_id', 'nonce', 'result', 'missing', 'garbage', 'failed', 'exit', 'save_id', 'save_other_id', 'save_graphs'] as $mode) {
        yield $mode => [$mode, \RuntimeException::class, AuditEvent::FAILED];
    }
    yield 'grant denied' => ['denied', GraphTemplateAccessDenied::class, AuditEvent::DENIED];
    yield 'stale revision' => ['conflict', GraphTemplateConflict::class, AuditEvent::FAILED];
    yield 'missing template' => ['not_found', GraphTemplateNotFound::class, AuditEvent::FAILED];
    yield 'refused input' => ['invalid', GraphTemplateRejected::class, AuditEvent::FAILED];
});

test('the workers refusal keeps its field and parameters', function (): void {
    [$gateway] = gateway('invalid');
    try {
        $gateway->save(9, 3, edit(), REVISION);
        $this->fail('A refused save was confirmed.');
    } catch (GraphTemplateRejected $error) {
        expect([$error->getMessage(), $error->parameters, $error->field])->toBe(['Enter at most %count% characters.', ['%count%' => '64'], 'name']);
    }
    [$gateway] = gateway('invalid_blank');
    expect(fn() => $gateway->save(9, 3, edit(), REVISION))->toThrow(function (GraphTemplateRejected $error): void {
        expect([$error->getMessage(), $error->parameters, $error->field])->toBe(['Invalid command.', [], null]);
    }, message: 'A refused save was confirmed.');
    [$gateway] = gateway('not_found_blank');
    $this->expectExceptionObject(new GraphTemplateNotFound('Graph template not found.'));
    $gateway->find(9, 3);
});

dataset('item actions', function (): iterable {
    yield 'up' => ['moveItemUp', 'item_move_up'];
    yield 'down' => ['moveItemDown', 'item_move_down'];
    yield 'remove' => ['removeItem', 'item_remove'];
});

test('an item action sends its item and revision and is audited with both ids', function (string $method, string $action): void {
    [$gateway, $audit, $directory] = gateway('ok');
    $gateway->$method(9, 3, 11, REVISION);
    $command = command($directory);
    expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, $action, 3, ['item' => 11, 'revision' => REVISION]])
        ->and(array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->outcome], $audit->events))->toBe([['graph-template.' . str_replace('_', '-', $action), '3:11', AuditEvent::SUCCEEDED]]);
})->with('item actions');

test('a refused item action is audited and not confirmed', function (string $method, string $action): void {
    foreach (['denied' => [GraphTemplateAccessDenied::class, AuditEvent::DENIED], 'conflict' => [GraphTemplateConflict::class, AuditEvent::FAILED], 'not_found' => [GraphTemplateNotFound::class, AuditEvent::FAILED],
        'invalid' => [GraphTemplateRejected::class, AuditEvent::FAILED], 'failed' => [\RuntimeException::class, AuditEvent::FAILED], 'exit' => [\RuntimeException::class, AuditEvent::FAILED],
        // An answer for another item, or none, cannot confirm this one.
        'item_other' => [\RuntimeException::class, AuditEvent::FAILED], 'item_missing' => [\RuntimeException::class, AuditEvent::FAILED], 'nonce' => [\RuntimeException::class, AuditEvent::FAILED]] as $mode => [$exception, $outcome]) {
        [$gateway, $audit] = gateway($mode);
        expect(fn() => $gateway->$method(9, 3, 11, REVISION))->toThrow(function (\Throwable $error) use (&$exception, &$action, &$mode): void {
            expect($error)->toBeInstanceOf($exception, $action . ' ' . $mode);
        }, message: 'A refused item action was confirmed: ' . $action . ' ' . $mode);
        expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events))->toBe([$outcome], $action . ' ' . $mode);
    }
})->with('item actions');

test('an audit failure does not change a confirmed item action', function (): void {
    [$gateway, $audit] = gateway('ok');
    $audit->failing = true;
    $gateway->removeItem(9, 3, 11, REVISION);
    expect($audit->events)->toBe([]);
});

test('an audit failure does not change a confirmed save', function (): void {
    [$gateway, $audit] = gateway('ok');
    $audit->failing = true;
    expect($gateway->save(9, 3, edit(), REVISION)->id)->toBe(3)
        ->and($audit->events)->toBe([]);
});

test('a selection is read in id order and verified', function (): void {
    [$gateway, , $directory] = gateway('ok');
    $templates = $gateway->select(9, [2, 5]);
    expect(array_map(static fn(array $row): array => array_values($row), $templates))->toBe([[2, 'Template 2', 3, REVISION], [5, 'Template 5', 3, REVISION]])
        ->and(array_values(array_intersect_key(command($directory), array_flip(['actor', 'action', 'id', 'payload']))))->toBe([9, 'select', 0, ['ids' => [2, 5]]]);
});

test('an unverifiable selection is not returned', function (string $mode): void {
    [$gateway] = gateway($mode);
    $this->expectException(\RuntimeException::class);
    $gateway->select(9, [2, 5]);
})->with('unverifiable selections');

dataset('unverifiable selections', function (): iterable {
    foreach (['select_missing', 'select_count', 'select_id', 'select_name', 'select_graphs', 'select_revision', 'select_not_list', 'select_row'] as $mode) {
        yield $mode => [$mode];
    }
});

dataset('changes', function (): iterable {
    foreach (['delete', 'duplicate', 'resize', 'sync'] as $action) {
        yield $action => [$action];
    }
});

function change(string $action, LegacyGraphTemplateEditorGateway $gateway, GraphTemplateSelection $selection): mixed
{
    return match ($action) {
        'delete' => $gateway->delete(9, $selection),
        'duplicate' => $gateway->duplicate(9, $selection, '<template_title> (1)'),
        'resize' => $gateway->resize(9, $selection, new GraphTemplateResize(640, 200, 1)),
        'sync' => $gateway->sync(9, $selection, true),
    };
}

test('every change sends its selection and audits each template', function (): void {
    $selection = new GraphTemplateSelection([2 => REVISION, 5 => REVISION]);
    $payloads = ['delete' => ['revisions' => $selection->revisions], 'duplicate' => ['revisions' => $selection->revisions, 'title_format' => '<template_title> (1)'],
        'resize' => ['revisions' => $selection->revisions, 'resize' => ['width' => 640, 'height' => 200, 'image_format' => 1]], 'sync' => ['revisions' => $selection->revisions, 'quick' => true]];
    foreach ($payloads as $action => $payload) {
        [$gateway, $audit, $directory] = gateway('ok');
        $result = change($action, $gateway, $selection);
        $command = command($directory);
        expect([$command['actor'], $command['action'], $command['id'], $command['payload']])->toBe([9, $action, 0, $payload], $action)
            ->and(array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->outcome], $audit->events))->toBe([['graph-template.' . $action, '2', AuditEvent::SUCCEEDED], ['graph-template.' . $action, '5', AuditEvent::SUCCEEDED]], $action)
            ->and($result)->toBe(['duplicate' => [8, 9], 'sync' => [['id' => 2, 'name' => 'Template 2', 'repairs' => 0], ['id' => 5, 'name' => 'Template 5', 'repairs' => 2]]][$action] ?? null, $action);
    }
});

test('a refused change is audited and not confirmed', function (string $action): void {
    $selection = new GraphTemplateSelection([2 => REVISION, 5 => REVISION]);
    foreach (['denied' => [GraphTemplateAccessDenied::class, AuditEvent::DENIED], 'conflict' => [GraphTemplateConflict::class, AuditEvent::FAILED], 'failed' => [\RuntimeException::class, AuditEvent::FAILED], 'exit' => [\RuntimeException::class, AuditEvent::FAILED]] as $mode => [$exception, $outcome]) {
        [$gateway, $audit] = gateway($mode);
        expect(fn() => change($action, $gateway, $selection))->toThrow(function (\Throwable $error) use (&$exception, &$mode): void {
            expect($error)->toBeInstanceOf($exception, $mode);
        }, message: 'A refused change was confirmed: ' . $mode);
        expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events))->toBe([$outcome, $outcome], $mode)
            ->and(array_map(static fn(AuditEvent $event): string => $event->targetId, $audit->events))->toBe(['2', '5'], $mode);
    }
})->with('changes');

test('an unverifiable outcome of duplicate or sync is not confirmed', function (string $action, string $mode): void {
    $selection = new GraphTemplateSelection([2 => REVISION, 5 => REVISION]);
    [$gateway] = gateway($mode);
    $this->expectException(\RuntimeException::class);
    change($action, $gateway, $selection);
})->with('unverifiable changes');

dataset('unverifiable changes', function (): iterable {
    foreach (['duplicate_missing', 'duplicate_count', 'duplicate_id'] as $mode) {
        yield $mode => ['duplicate', $mode];
    }
    foreach (['sync_missing', 'sync_count', 'sync_id', 'sync_name', 'sync_repairs', 'sync_extra'] as $mode) {
        yield $mode => ['sync', $mode];
    }
});

test('a hung worker is not confirmed', function (): void {
    [, $audit, $directory] = gateway('hang');
    $short = new LegacyGraphTemplateEditorGateway(database(), $audit, $directory, 1.0);
    $started = microtime(true);
    expect(fn() => $short->find(9, 3))->toThrow(function (\RuntimeException $error): void {
        expect($error)->not->toBeInstanceOf(GraphTemplateConflict::class);
    }, message: 'A worker that never answered was confirmed.');
    expect(microtime(true) - $started)->toBeLessThan(10.0);
});

function edit(): GraphTemplateEdit
{
    return GraphTemplateEdit::fromArray(['name' => 'Edge', 'multiple' => false, 'test_source' => true, 'graph_template_graph_id' => 4,
        'parameters' => ['height' => ['value' => '120', 'override' => true], 'slope_mode' => ['value' => true, 'override' => false]]]);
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

/** @return array{LegacyGraphTemplateEditorGateway, object{events: list<AuditEvent>, failing: bool}, string} */
function gateway(string $mode): array
{
    $directory = sys_get_temp_dir() . '/graph-template-editor-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    test()->directories = [...test()->directories, $directory];
    file_put_contents($directory . '/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/bin/legacy-graph-template-editor.php', <<<'PHP'
<?php
$input = stream_get_contents(STDIN);
file_put_contents('command.json', $input);
$c = json_decode($input, true);
$mode = json_decode(file_get_contents('mode.json'), true);
if ($mode === 'hang') { sleep(30); exit; }
$rev = str_repeat('c', 64);
$id = $c['id'];
$ids = array_keys($c['payload']['revisions'] ?? array_flip($c['payload']['ids'] ?? []));
$result = ['template' => $id > 0 ? ['id' => $id, 'name' => 'Edge', 'multiple' => false, 'test_source' => true] : null, 'graph_template_graph_id' => $id > 0 ? 4 : 0, 'revision' => $id > 0 ? $rev : '',
    'graphs' => $id > 0 ? 2 : 0, 'fields' => [['name' => 'height']], 'items' => [['id' => 5]], 'inputs' => [['id' => 1, 'name' => 'Color']],
    'items_revision' => $id > 0 ? $rev : ''];
if (in_array($c['action'], ['item_move_up', 'item_move_down', 'item_remove'], true)) { $result = ['item' => $mode === 'item_other' ? $c['payload']['item'] + 1 : ($mode === 'item_missing' ? null : $c['payload']['item'])]; }
if ($c['action'] === 'save') { $result = ['id' => $mode === 'new' ? 7 : $id, 'graphs' => $mode === 'new' ? 0 : 2]; }
if ($c['action'] === 'select') { $result = ['templates' => array_map(fn($i) => ['id' => (int) $i, 'name' => 'Template ' . $i, 'graphs' => 3, 'revision' => $rev], $c['payload']['ids'])]; }
if ($c['action'] === 'delete' || $c['action'] === 'resize') { $result = []; }
if ($c['action'] === 'duplicate') { $result = ['ids' => [8, 9]]; }
if ($c['action'] === 'sync') { $result = ['templates' => [['id' => 2, 'name' => 'Template 2', 'repairs' => 0], ['id' => 5, 'name' => 'Template 5', 'repairs' => 2]]]; }
switch ($mode) {
  case 'find_id': $result['template']['id'] = 99; break;
  case 'find_template_scalar': $result['template'] = 'x'; break;
  case 'find_new_template': $result['template'] = ['id' => 0, 'name' => 'x', 'multiple' => false, 'test_source' => false]; break;
  case 'find_no_template': $result['template'] = null; break;
  case 'find_flags': $result['template']['multiple'] = 'on'; break;
  case 'find_name': $result['template']['name'] = 5; break;
  case 'find_row': $result['graph_template_graph_id'] = -1; break;
  case 'find_revision': $result['revision'] = 7; break;
  case 'find_new_revision': $result['revision'] = $rev; break;
  case 'find_graphs': $result['graphs'] = -1; break;
  case 'find_fields': $result['fields'] = ['a' => 1]; break;
  case 'find_no_fields': $result['fields'] = []; break;
  case 'find_items': unset($result['items']); break;
  case 'find_inputs': $result['inputs'] = 'x'; break;
  case 'find_field_name': $result['fields'] = [['label' => 'x']]; break;
  case 'find_item': $result['items'] = [['sequence' => 1]]; break;
  case 'find_input': $result['inputs'] = [['id' => 1]]; break;
  case 'find_new_row': $result['graph_template_graph_id'] = 4; break;
  case 'find_items_revision': unset($result['items_revision']); break;
  case 'find_items_revision_shape': $result['items_revision'] = 'XYZ'; break;
  case 'find_new_items_revision': $result['items_revision'] = $rev; break;
  case 'row_zero': $result['graph_template_graph_id'] = 0; break;
  case 'save_id': $result['id'] = 0; break;
  case 'save_other_id': $result['id'] = 4; break;
  case 'save_graphs': $result['graphs'] = -1; break;
  case 'select_missing': unset($result['templates']); break;
  case 'select_count': array_pop($result['templates']); break;
  case 'select_id': $result['templates'][0]['id'] = 9; break;
  case 'select_name': $result['templates'][0]['name'] = 5; break;
  case 'select_graphs': $result['templates'][0]['graphs'] = -1; break;
  case 'select_revision': $result['templates'][0]['revision'] = 'abc'; break;
  case 'select_not_list': $result['templates'] = ['a' => $result['templates'][0], 'b' => $result['templates'][1]]; break;
  case 'select_row': $result['templates'][0] = 'x'; break;
  case 'duplicate_missing': unset($result['ids']); break;
  case 'duplicate_count': $result['ids'] = [8]; break;
  case 'duplicate_id': $result['ids'] = [8, 0]; break;
  case 'sync_missing': unset($result['templates']); break;
  case 'sync_count': array_pop($result['templates']); break;
  case 'sync_id': $result['templates'][1]['id'] = 6; break;
  case 'sync_name': $result['templates'][0]['name'] = 5; break;
  case 'sync_repairs': $result['templates'][1]['repairs'] = -1; break;
  case 'sync_extra': $result['templates'][] = ['id' => 7, 'name' => 'x', 'repairs' => 0]; break;
}
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid'], true)) $r['status'] = $mode;
if ($mode === 'invalid') $r['result'] = ['message' => 'Enter at most %count% characters.', 'parameters' => ['%count%' => '64', 'x' => 1], 'field' => 'name'];
if ($mode === 'invalid_blank') $r['status'] = 'invalid';
if ($mode === 'not_found_blank') $r['status'] = 'not_found';
if ($mode === 'missing') { echo 'NO_RESULT'; exit; }
if ($mode === 'garbage') { echo "KADUPUL_GRAPH_TEMPLATE_RESULT={not json}\n"; exit; }
echo "legacy output\n", 'KADUPUL_GRAPH_TEMPLATE_RESULT=', json_encode($r), PHP_EOL;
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

    return [new LegacyGraphTemplateEditorGateway(database(), $audit, $directory), $audit, $directory];
}
