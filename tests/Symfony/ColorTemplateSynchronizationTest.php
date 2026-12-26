<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ColorTemplateSynchronization;

use Kadupul\Graphing\Application\Query\ColorTemplateAccessDenied;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyColorTemplateStore;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyColorTemplateSynchronization;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

beforeEach(function (): void {
    $this->events = [];
    $this->directory = sys_get_temp_dir() . '/kadupul-color-sync-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/bin', 0700, true);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory . '/bin');
    rmdir($this->directory);
});

test('the worker receives the confirmed revision and its summary is returned', function (): void {
    worker('file_put_contents(__DIR__ . "/command", stream_get_contents(STDIN)); print "legacy notice\n"; print "KADUPUL_COLOR_SYNC_RESULT=" . json_encode(["status" => "ok", "summary" => ["template" => "Reds", "aggregate_templates" => 2, "aggregate_graphs" => 1]]) . "\n";');
    expect(adapter()->synchronize(42, 7, 'revision'))->toBe(['template' => 'Reds', 'aggregate_templates' => 2, 'aggregate_graphs' => 1])
        ->and(json_decode((string) file_get_contents($this->directory . '/bin/command'), true))->toBe(['actor' => 42, 'template_id' => 7, 'revision' => 'revision'])
        ->and(array_map(static fn(AuditEvent $event): array => [$event->decision, $event->outcome, $event->targetId], $this->events))->toBe([[AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, '7']]);
});

test('a committed result is reported even for an invalid utf8 name', function (): void {
    $line = LegacyColorTemplateSynchronization::result('ok', ['template' => "Reds \xff", 'aggregate_templates' => 1, 'aggregate_graphs' => 2]);
    expect($line)->toStartWith('KADUPUL_COLOR_SYNC_RESULT={');
    worker('print ' . var_export($line . "\n", true) . ';');
    expect(adapter()->synchronize(42, 7, 'revision'))->toBe(['template' => "Reds \u{FFFD}", 'aggregate_templates' => 1, 'aggregate_graphs' => 2])
        ->and(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::SUCCEEDED]);
});

test('denied and changed results keep their meaning', function (): void {
    worker('print "KADUPUL_COLOR_SYNC_RESULT=" . json_encode(["status" => "denied", "summary" => null]) . "\n"; exit(1);');
    expect(fn() => adapter()->synchronize(42, 7, 'revision'))->toThrow(ColorTemplateAccessDenied::class, message: 'A denied worker result was accepted.');
    worker('print "KADUPUL_COLOR_SYNC_RESULT=" . json_encode(["status" => "changed", "summary" => null]) . "\n"; exit(1);');
    expect(fn() => adapter()->synchronize(42, 7, 'revision'))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(LegacyColorTemplateStore::CHANGED);
    }, message: 'A changed worker result was accepted.');
    expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::DENIED, AuditEvent::DENIED]);
});

dataset('unconfirmed', function (): iterable {
    $ok = '{"status":"ok","summary":{"template":"Reds","aggregate_templates":1,"aggregate_graphs":0}}';
    yield 'failed' => ['print "KADUPUL_COLOR_SYNC_RESULT={\"status\":\"failed\",\"summary\":null}\n"; exit(1);'];
    yield 'no marker' => ['print "done\n";'];
    yield 'two markers' => ['print "KADUPUL_COLOR_SYNC_RESULT=' . addslashes($ok) . '\nKADUPUL_COLOR_SYNC_RESULT=' . addslashes($ok) . '\n";'];
    yield 'ok with failing exit' => ['print "KADUPUL_COLOR_SYNC_RESULT=' . addslashes($ok) . '\n"; exit(1);'];
    yield 'malformed json' => ['print "KADUPUL_COLOR_SYNC_RESULT={broken}\n";'];
    yield 'negative count' => ['print "KADUPUL_COLOR_SYNC_RESULT={\"status\":\"ok\",\"summary\":{\"template\":\"Reds\",\"aggregate_templates\":-1,\"aggregate_graphs\":0}}\n";'];
});

test('unconfirmed outcomes are never reported as synchronized', function (string $body): void {
    worker($body);
    expect(fn() => adapter()->synchronize(42, 7, 'revision'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toStartWith('Color Template synchronization');
    }, message: 'An unconfirmed synchronization was reported as complete.');
    expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::FAILED]);
})->with('unconfirmed');

function worker(string $body): void
{
    file_put_contents(test()->directory . '/bin/legacy-color-template-sync.php', '<?php ' . $body);
}

function adapter(): LegacyColorTemplateSynchronization
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $audit = test()->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });
    return new LegacyColorTemplateSynchronization($database, $audit, test()->directory);
}
