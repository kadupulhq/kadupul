<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker answer is trusted only when it is framed, bound to this request, well formed and from a process that exited 0. */
final class DeviceTemplateEditorGatewayTest extends TestCase
{
    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (['bin/legacy-device-template-editor.php', 'mode.json', 'command.json'] as $file) {
                if (is_file($directory . '/' . $file)) {
                    unlink($directory . '/' . $file);
                }
            }
            rmdir($directory . '/bin');
            rmdir($directory);
        }
    }

    #[DataProvider('rejectedAnswers')]
    public function testRejectedWorkerAnswersCannotConfirmAChange(string $mode, string $exception, string $outcome): void
    {
        foreach (['save', 'link', 'unlink'] as $operation) {
            [$gateway, $audit] = $this->gateway($mode);
            try {
                match ($operation) {
                    'save' => $gateway->save(9, 3, self::settings(), 'rev'),
                    'link' => $gateway->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5),
                    'unlink' => $gateway->unlink(9, 3, DeviceTemplateEditorGateway::DATA_QUERY, 5),
                };
                self::fail('A rejected answer confirmed the ' . $operation . '.');
            } catch (\Throwable $error) {
                self::assertInstanceOf($exception, $error, $operation . ' ' . $mode);
            }
            self::assertCount(1, $audit->events);
            self::assertSame(['device-template.' . $operation, 'device-template', '3', $outcome], [$audit->events[0]->action, $audit->events[0]->targetType, $audit->events[0]->targetId, $audit->events[0]->outcome]);
        }
    }

    public static function rejectedAnswers(): iterable
    {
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
    }

    public function testASaveOtherThanTheRequestedTemplateIsNotConfirmed(): void
    {
        foreach (['target', 'zero'] as $mode) {
            [$gateway, $audit] = $this->gateway($mode);
            try {
                $gateway->save(9, 3, self::settings(), 'rev');
                self::fail('Another template was accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Save outcome is unknown', $error->getMessage());
            }
            self::assertSame(AuditEvent::FAILED, $audit->events[0]->outcome);
        }
    }

    public function testARefusalKeepsItsFieldAndParameters(): void
    {
        [$gateway] = $this->gateway('invalid');
        try {
            $gateway->save(9, 3, self::settings(), 'rev');
            self::fail('The refusal was not raised.');
        } catch (DeviceTemplateRejected $error) {
            self::assertSame(['class', ['%count%' => '40']], [$error->field, $error->parameters]);
        }
        [$gateway] = $this->gateway('invalid_bare');
        try {
            $gateway->save(9, 3, self::settings(), 'rev');
            self::fail('The refusal was not raised.');
        } catch (DeviceTemplateRejected $error) {
            self::assertSame(['Invalid command.', [], null], [$error->getMessage(), $error->parameters, $error->field]);
        }
    }

    public function testNotFoundKeepsTheWorkersMessageOrAFixedOne(): void
    {
        [$gateway] = $this->gateway('not_found');
        try {
            $gateway->find(9, 3);
            self::fail('Not found was not raised.');
        } catch (DeviceTemplateNotFound $error) {
            self::assertSame('Device template not found.', $error->getMessage());
        }
        [$gateway] = $this->gateway('not_found_bare');
        try {
            $gateway->find(9, 3);
            self::fail('Not found was not raised.');
        } catch (DeviceTemplateNotFound $error) {
            self::assertSame('Device template not found.', $error->getMessage());
        }
    }

    public function testConfirmedChangesAuditTheirOutcomeAndPassExactlyTheValidatedPayload(): void
    {
        foreach (['ok' => AuditEvent::SUCCEEDED, 'audit_failure' => AuditEvent::SUCCEEDED] as $mode => $outcome) {
            [$gateway, $audit, $directory] = $this->gateway($mode);
            self::assertSame(['id' => 3], $gateway->save(9, 3, self::settings(), 'rev'), $mode);
            self::assertSame([AuditEvent::ALLOWED, $outcome], [$audit->events[0]->decision, $audit->events[0]->outcome], $mode);
            $command = json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame(['settings' => self::settings()->columns(), 'revision' => 'rev'], $command['payload']);
            self::assertSame([9, 'save', 3], [$command['actor'], $command['action'], $command['id']]);
        }
        [$gateway, $audit, $directory] = $this->gateway('ok');
        $gateway->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5);
        $gateway->unlink(9, 3, DeviceTemplateEditorGateway::DATA_QUERY, 6);
        self::assertSame(['device-template.link', 'device-template.unlink'], array_map(static fn(AuditEvent $event): string => $event->action, $audit->events));
        self::assertSame([AuditEvent::SUCCEEDED, AuditEvent::SUCCEEDED], array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events));
        $command = json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(['kind' => 'data-query', 'item' => 6], $command['payload']);
        [$gateway, $audit] = $this->gateway('created');
        self::assertSame(['id' => 11], $gateway->save(9, 0, self::settings(), ''));
        self::assertSame('11', $audit->events[0]->targetId);
    }

    public function testASlowWorkerIsStoppedAndNotTreatedAsConfirmed(): void
    {
        [$gateway, $audit, $directory] = $this->gateway('ok');
        // The reflection keeps the production timeout out of the test run time.
        $timeout = new \ReflectionClassConstant(LegacyDeviceTemplateEditorGateway::class, 'TIMEOUT');
        self::assertTrue($timeout->getValue() > 0 && $timeout->getValue() <= 120.0);
        file_put_contents($directory . '/mode.json', json_encode('hang', JSON_THROW_ON_ERROR));
        $slow = new LegacyDeviceTemplateEditorGateway($this->database(), $audit, $directory, 1.0);
        $started = microtime(true);
        try {
            $slow->link(9, 3, DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 5);
            self::fail('A worker that never answered was confirmed.');
        } catch (\Throwable $error) {
            self::assertNotInstanceOf(DeviceTemplateConflict::class, $error);
        }
        self::assertLessThan(10.0, microtime(true) - $started);
        self::assertSame(AuditEvent::FAILED, $audit->events[0]->outcome);
    }

    #[DataProvider('findAnswers')]
    public function testFindVerifiesTheRowAndLists(string $mode, int $id, bool $valid): void
    {
        [$gateway] = $this->gateway($mode);
        if (!$valid) {
            $this->expectException(\RuntimeException::class);
        }
        $state = $gateway->find(9, $id);
        self::assertSame(['router' => 'Network Router'], $state['classes']);
        self::assertSame($id === 0 ? null : 3, $state['template']['id'] ?? null);
        self::assertSame([['id' => 5, 'name' => 'Traffic']], $state['graph_templates']);
    }

    public static function findAnswers(): iterable
    {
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
    }

    private static function settings(): DeviceTemplateSettings
    {
        return new DeviceTemplateSettings('Edge', 'router');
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

    /** @return array{LegacyDeviceTemplateEditorGateway, object{events: list<AuditEvent>}, string} */
    private function gateway(string $mode): array
    {
        $directory = sys_get_temp_dir() . '/device-template-gateway-' . bin2hex(random_bytes(8));
        mkdir($directory . '/bin', 0700, true);
        $this->directories[] = $directory;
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

        return [new LegacyDeviceTemplateEditorGateway($this->database(), $audit, $directory), $audit, $directory];
    }
}
