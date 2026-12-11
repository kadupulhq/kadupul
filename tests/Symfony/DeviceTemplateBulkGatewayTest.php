<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateEditorGateway;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A bulk answer counts only when it is framed, bound to this request, well formed and from a process that exited 0. */
final class DeviceTemplateBulkGatewayTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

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

    public function testASelectionIsReadInOneCallAndVerified(): void
    {
        [$gateway, , $directory] = $this->gateway('ok');
        $templates = $gateway->select(9, [3, 4]);
        self::assertSame([['id' => 3, 'name' => 'Edge', 'class' => 'router', 'devices' => 2, 'revision' => self::REVISION], ['id' => 4, 'name' => 'Edge', 'class' => 'router', 'devices' => 2, 'revision' => self::REVISION]], $templates);
        $command = $this->command($directory);
        self::assertSame([9, 'select', 0, ['ids' => [3, 4]]], [$command['actor'], $command['action'], $command['id'], $command['payload']]);
    }

    #[DataProvider('badSelects')]
    public function testAnUnverifiableSelectionIsNotReturned(string $mode): void
    {
        [$gateway] = $this->gateway($mode);
        $this->expectException(\RuntimeException::class);
        $gateway->select(9, [3, 4]);
    }

    public static function badSelects(): iterable
    {
        foreach (['select_count', 'select_list', 'select_id', 'select_name', 'select_class', 'select_devices', 'select_negative', 'select_revision', 'select_short_revision', 'select_missing'] as $mode) {
            yield $mode => [$mode];
        }
    }

    public function testChangesAreAuditedOncePerTemplateUnderOneCorrelationAndPassTheSelectionExactly(): void
    {
        $selection = new DeviceTemplateSelection([3 => self::REVISION, 4 => self::REVISION]);
        [$gateway, $audit, $directory] = $this->gateway('ok');
        $gateway->delete(9, $selection);
        self::assertSame(['revisions' => [3 => self::REVISION, 4 => self::REVISION]], $this->command($directory)['payload']);
        self::assertSame([3, 4], array_map(static fn(AuditEvent $event): int => (int) $event->targetId, $audit->events));
        self::assertSame(['device-template.delete', 'device-template.delete'], array_map(static fn(AuditEvent $event): string => $event->action, $audit->events));
        self::assertSame(1, count(array_unique(array_map(static fn(AuditEvent $event): string => $event->correlationId, $audit->events))));
        self::assertSame([AuditEvent::SUCCEEDED, AuditEvent::SUCCEEDED], array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events));

        self::assertSame([11, 12], $gateway->duplicate(9, $selection, '<template_title> (copy)'));
        self::assertSame(['revisions' => [3 => self::REVISION, 4 => self::REVISION], 'title_format' => '<template_title> (copy)'], $this->command($directory)['payload']);
        self::assertSame(2, $gateway->synchronize(9, $selection));
        self::assertSame('sync', $this->command($directory)['action']);
        self::assertSame(['device-template.duplicate', 'device-template.duplicate', 'device-template.sync', 'device-template.sync'], array_map(static fn(AuditEvent $event): string => $event->action, array_slice($audit->events, 2)));
    }

    #[DataProvider('refusals')]
    public function testRefusedBulkAnswersCannotConfirmAChange(string $mode, string $exception, string $outcome): void
    {
        $selection = new DeviceTemplateSelection([3 => self::REVISION]);
        foreach (['delete', 'duplicate', 'synchronize'] as $operation) {
            [$gateway, $audit] = $this->gateway($mode);
            try {
                match ($operation) {
                    'delete' => $gateway->delete(9, $selection),
                    'duplicate' => $gateway->duplicate(9, $selection, 'x'),
                    'synchronize' => $gateway->synchronize(9, $selection),
                };
                self::fail('A refused answer confirmed the ' . $operation . '.');
            } catch (\Throwable $error) {
                self::assertInstanceOf($exception, $error, $operation . ' ' . $mode);
            }
            self::assertCount(1, $audit->events);
            self::assertSame($outcome, $audit->events[0]->outcome, $operation);
        }
    }

    public static function refusals(): iterable
    {
        foreach (['actor', 'action', 'request_id', 'nonce', 'result'] as $key) {
            yield $key => [$key, \RuntimeException::class, AuditEvent::FAILED];
        }
        yield 'missing framing' => ['missing', \RuntimeException::class, AuditEvent::FAILED];
        yield 'worker failure' => ['failed', \RuntimeException::class, AuditEvent::FAILED];
        yield 'ok with failed exit' => ['exit', \RuntimeException::class, AuditEvent::FAILED];
        yield 'grant denied' => ['denied', InventoryAccessDenied::class, AuditEvent::DENIED];
        yield 'stale revision' => ['conflict', DeviceTemplateConflict::class, AuditEvent::FAILED];
        yield 'missing template' => ['not_found', DeviceTemplateNotFound::class, AuditEvent::FAILED];
        yield 'refused input' => ['invalid', DeviceTemplateRejected::class, AuditEvent::FAILED];
    }

    #[DataProvider('unverifiedResults')]
    public function testAnOkAnswerWithoutTheExpectedResultIsNotConfirmed(string $mode, string $operation): void
    {
        $selection = new DeviceTemplateSelection([3 => self::REVISION, 4 => self::REVISION]);
        [$gateway, $audit] = $this->gateway($mode);
        try {
            match ($operation) {
                'duplicate' => $gateway->duplicate(9, $selection, 'x'),
                'synchronize' => $gateway->synchronize(9, $selection),
            };
            self::fail('An unverified result was confirmed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('outcome is unknown', $error->getMessage());
        }
        self::assertSame([AuditEvent::FAILED, AuditEvent::FAILED], array_map(static fn(AuditEvent $event): string => $event->outcome, $audit->events));
    }

    public static function unverifiedResults(): iterable
    {
        yield 'copies missing' => ['dup_missing', 'duplicate'];
        yield 'too few copies' => ['dup_count', 'duplicate'];
        yield 'copy ids not a list' => ['dup_list', 'duplicate'];
        yield 'copy id not an int' => ['dup_type', 'duplicate'];
        yield 'copy id zero' => ['dup_zero', 'duplicate'];
        yield 'warnings missing' => ['sync_missing', 'synchronize'];
        yield 'warnings negative' => ['sync_negative', 'synchronize'];
        yield 'warnings not an int' => ['sync_type', 'synchronize'];
    }

    public function testASyncGetsItsLongTimeoutAndAHungWorkerIsNotConfirmed(): void
    {
        $selection = new DeviceTemplateSelection([3 => self::REVISION]);
        [, $audit, $directory] = $this->gateway('hang');
        $slow = new LegacyDeviceTemplateEditorGateway($this->database(), $audit, $directory, 100.0, 1.0);
        $started = microtime(true);
        try {
            $slow->synchronize(9, $selection);
            self::fail('A worker that never answered was confirmed.');
        } catch (\Throwable $error) {
            self::assertNotInstanceOf(DeviceTemplateConflict::class, $error);
        }
        self::assertLessThan(10.0, microtime(true) - $started);
        self::assertSame(AuditEvent::FAILED, $audit->events[0]->outcome);
        $sync = new \ReflectionClassConstant(LegacyDeviceTemplateEditorGateway::class, 'SYNC_TIMEOUT');
        $plain = new \ReflectionClassConstant(LegacyDeviceTemplateEditorGateway::class, 'TIMEOUT');
        self::assertGreaterThan($plain->getValue(), $sync->getValue());
        // A change that is not a sync keeps the short timeout.
        $short = new LegacyDeviceTemplateEditorGateway($this->database(), $audit, $directory, 1.0, 100.0);
        $started = microtime(true);
        try {
            $short->delete(9, $selection);
            self::fail('A worker that never answered was confirmed.');
        } catch (\Throwable) {
        }
        self::assertLessThan(10.0, microtime(true) - $started);
    }

    /** @return array<string, mixed> */
    private function command(string $directory): array
    {
        return json_decode((string) file_get_contents($directory . '/command.json'), true, 8, JSON_THROW_ON_ERROR);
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
        $directory = sys_get_temp_dir() . '/device-template-bulk-' . bin2hex(random_bytes(8));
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
$rev = str_repeat('b', 64);
$templates = [];
foreach ($c['payload']['ids'] ?? [] as $id) { $templates[] = ['id' => $id, 'name' => 'Edge', 'class' => 'router', 'devices' => 2, 'revision' => $rev]; }
$result = match ($c['action']) {
    'select' => ['templates' => $templates],
    'duplicate' => ['ids' => [11, 12]],
    'sync' => ['warnings' => 2],
    default => [],
};
if ($mode === 'select_count') $result['templates'] = [$templates[0]];
if ($mode === 'select_list') $result['templates'] = ['a' => $templates[0], 'b' => $templates[1]];
if ($mode === 'select_id') $result['templates'][1]['id'] = 9;
if ($mode === 'select_name') $result['templates'][0]['name'] = 7;
if ($mode === 'select_class') $result['templates'][0]['class'] = null;
if ($mode === 'select_devices') $result['templates'][0]['devices'] = '2';
if ($mode === 'select_negative') $result['templates'][0]['devices'] = -1;
if ($mode === 'select_revision') $result['templates'][0]['revision'] = 7;
if ($mode === 'select_short_revision') $result['templates'][0]['revision'] = 'abc';
if ($mode === 'select_missing') unset($result['templates']);
if ($mode === 'dup_missing') $result = [];
if ($mode === 'dup_count') $result['ids'] = [11];
if ($mode === 'dup_list') $result['ids'] = ['a' => 11, 'b' => 12];
if ($mode === 'dup_type') $result['ids'] = [11, '12'];
if ($mode === 'dup_zero') $result['ids'] = [11, 0];
if ($mode === 'sync_missing') $result = [];
if ($mode === 'sync_negative') $result['warnings'] = -1;
if ($mode === 'sync_type') $result['warnings'] = '2';
$r = ['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result];
if (in_array($mode, ['actor', 'action', 'request_id', 'nonce', 'result'], true)) $r[$mode] = 'mismatch';
if (in_array($mode, ['denied', 'conflict', 'failed', 'not_found', 'invalid'], true)) $r['status'] = $mode;
if ($mode === 'missing') { echo 'NO_RESULT'; exit; }
echo "legacy output\n", 'KADUPUL_DEVICE_TEMPLATE_RESULT=', json_encode($r), PHP_EOL;
exit($mode === 'exit' ? 1 : 0);
PHP);
        $audit = new class implements AuditTrail {
            /** @var list<AuditEvent> */
            public array $events = [];

            public function record(AuditEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        return [new LegacyDeviceTemplateEditorGateway($this->database(), $audit, $directory), $audit, $directory];
    }
}
