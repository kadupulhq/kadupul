<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An editor answer counts only when it is framed, bound to this request, well formed and from a process that exited 0. */
final class AggregateTemplateEditorGatewayTest extends TestCase
{
    private const string REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (['bin/legacy-aggregate-template-editor.php', 'mode.json', 'command.json'] as $file) {
                if (is_file($directory . '/' . $file)) {
                    unlink($directory . '/' . $file);
                }
            }
            rmdir($directory . '/bin');
            rmdir($directory);
        }
    }

    public function testAnExistingTemplateIsReadInOneCallAndVerified(): void
    {
        [$gateway, , $directory] = $this->gateway('ok');
        $form = $gateway->find(9, 3);
        self::assertSame([3, self::REVISION, 2, 'Traffic'], [$form['template']['id'], $form['revision'], $form['graphs'], $form['graph_template']['name']]);
        $command = $this->command($directory);
        self::assertSame([9, 'find', 3, []], [$command['actor'], $command['action'], $command['id'], $command['payload']]);
    }

    public function testTheFirstStepOfANewTemplateListsTheGraphTemplatesAndTheSecondOpensTheForm(): void
    {
        [$gateway, , $directory] = $this->gateway('ok');
        $first = $gateway->find(9, 0);
        self::assertSame([null, null, ''], [$first['template'], $first['graph_template'], $first['revision']]);
        self::assertSame([9, 'find', 0, []], array_values(array_intersect_key($this->command($directory), array_flip(['actor', 'action', 'id', 'payload']))));
        $second = $gateway->find(9, 0, 4);
        self::assertSame(4, $second['graph_template']['id']);
        self::assertSame(['graph_template_id' => 4], $this->command($directory)['payload']);
    }

    #[DataProvider('unverifiableForms')]
    public function testAnUnverifiableFormIsNotReturned(string $mode, int $id, int $graphTemplateId): void
    {
        [$gateway] = $this->gateway($mode);
        $this->expectException(\RuntimeException::class);
        $gateway->find(9, $id, $graphTemplateId);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function unverifiableForms(): iterable
    {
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
    }

    public function testASaveIsAuditedWithItsTargetAndPassesTheEditExactly(): void
    {
        $edit = $this->edit();
        [$gateway, $audit, $directory] = $this->gateway('ok');
        $saved = $gateway->save(9, 3, $edit, self::REVISION);
        self::assertSame([3, true, 2, false], [$saved->id, $saved->changed, $saved->graphs, $saved->nothingToRegenerate()]);
        $command = $this->command($directory);
        self::assertSame([9, 'save', 3, ['settings' => $edit->toArray(), 'revision' => self::REVISION]], [$command['actor'], $command['action'], $command['id'], $command['payload']]);
        self::assertSame([['aggregate-template.save', '3', AuditEvent::SUCCEEDED]], array_map(static fn(AuditEvent $event): array => [$event->action, $event->targetId, $event->outcome], $audit->events));
    }

    public function testANewTemplateIsAuditedAsNewUntilItHasAnId(): void
    {
        [$gateway, $audit] = $this->gateway('new');
        $saved = $gateway->save(9, 0, $this->edit(), null);
        self::assertSame([7, true, 0, true], [$saved->id, $saved->changed, $saved->graphs, $saved->nothingToRegenerate()]);
        self::assertSame('7', $audit->events[0]->targetId);
        [$gateway, $audit] = $this->gateway('conflict');
        try {
            $gateway->save(9, 0, $this->edit(), null);
            self::fail('A refused save was confirmed.');
        } catch (AggregateTemplateConflict) {
            self::assertSame('new', $audit->events[0]->targetId);
        }
    }

    public function testAnUnchangedSaveIsNotARegeneration(): void
    {
        [$gateway] = $this->gateway('unchanged');
        $saved = $gateway->save(9, 3, $this->edit(), self::REVISION);
        self::assertSame([false, 0, false], [$saved->changed, $saved->graphs, $saved->nothingToRegenerate()]);
    }

    #[DataProvider('refusals')]
    public function testRefusedAnswersCannotConfirmASave(string $mode, string $exception, string $outcome): void
    {
        [$gateway, $audit] = $this->gateway($mode);
        try {
            $gateway->save(9, 3, $this->edit(), self::REVISION);
            self::fail('A refused answer confirmed the save.');
        } catch (\Throwable $error) {
            self::assertInstanceOf($exception, $error, $mode);
        }
        self::assertCount(1, $audit->events);
        self::assertSame($outcome, $audit->events[0]->outcome);
    }

    /** @return iterable<string, array{string, class-string<\Throwable>, string}> */
    public static function refusals(): iterable
    {
        foreach (['actor', 'action', 'request_id', 'nonce', 'result', 'missing', 'garbage', 'failed', 'exit', 'save_id', 'save_other_id', 'save_changed', 'save_graphs', 'save_unchanged_graphs'] as $mode) {
            yield $mode => [$mode, \RuntimeException::class, AuditEvent::FAILED];
        }
        yield 'grant denied' => ['denied', AggregateTemplateAccessDenied::class, AuditEvent::DENIED];
        yield 'stale revision' => ['conflict', AggregateTemplateConflict::class, AuditEvent::FAILED];
        yield 'missing template' => ['not_found', AggregateTemplateNotFound::class, AuditEvent::FAILED];
        yield 'refused input' => ['invalid', AggregateTemplateRejected::class, AuditEvent::FAILED];
        yield 'regeneration failed' => ['regeneration_failed', AggregateTemplateRegenerationFailed::class, AuditEvent::FAILED];
    }

    public function testTheWorkersRefusalKeepsItsFieldAndParameters(): void
    {
        [$gateway] = $this->gateway('invalid');
        try {
            $gateway->save(9, 3, $this->edit(), self::REVISION);
            self::fail('A refused save was confirmed.');
        } catch (AggregateTemplateRejected $error) {
            self::assertSame(['Enter at most %count% characters.', ['%count%' => '64'], 'name'], [$error->getMessage(), $error->parameters, $error->field]);
        }
        [$gateway] = $this->gateway('invalid_blank');
        try {
            $gateway->save(9, 3, $this->edit(), self::REVISION);
            self::fail('A refused save was confirmed.');
        } catch (AggregateTemplateRejected $error) {
            self::assertSame(['Invalid command.', [], null], [$error->getMessage(), $error->parameters, $error->field]);
        }
    }

    public function testAnAuditFailureDoesNotChangeAConfirmedSave(): void
    {
        [$gateway, $audit] = $this->gateway('ok');
        $audit->failing = true;
        self::assertSame(3, $gateway->save(9, 3, $this->edit(), self::REVISION)->id);
        self::assertSame([], $audit->events);
    }

    public function testAHungWorkerIsNotConfirmed(): void
    {
        [, $audit, $directory] = $this->gateway('hang');
        $short = new LegacyAggregateTemplateEditorGateway($this->database(), $audit, $directory, 1.0);
        $started = microtime(true);
        try {
            $short->find(9, 3);
            self::fail('A worker that never answered was confirmed.');
        } catch (\RuntimeException $error) {
            self::assertNotInstanceOf(AggregateTemplateConflict::class, $error);
        }
        self::assertLessThan(10.0, microtime(true) - $started);
    }

    private function edit(): AggregateTemplateEdit
    {
        return AggregateTemplateEdit::fromArray(['name' => 'Edge', 'graph_template_id' => 1, 'gprint_prefix' => '', 'gprint_format' => false, 'graph_type' => 8, 'total' => 1, 'total_type' => 1,
            'total_prefix' => '', 'order_type' => 1, 'parameters' => ['height' => ['override' => true, 'value' => '120']], 'items' => [5 => ['color_template' => 0, 'skip' => false, 'total' => true]]]);
    }

    /** @return array<string, mixed> */
    private function command(string $directory): array
    {
        return json_decode((string) file_get_contents($directory . '/command.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    private function database(): DatabaseConnection
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);

        return $database;
    }

    /** @return array{LegacyAggregateTemplateEditorGateway, object{events: list<AuditEvent>, failing: bool}, string} */
    private function gateway(string $mode): array
    {
        $directory = sys_get_temp_dir() . '/aggregate-template-editor-' . bin2hex(random_bytes(8));
        mkdir($directory . '/bin', 0700, true);
        $this->directories[] = $directory;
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

        return [new LegacyAggregateTemplateEditorGateway($this->database(), $audit, $directory), $audit, $directory];
    }
}
