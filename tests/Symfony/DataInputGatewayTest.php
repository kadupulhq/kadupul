<?php

declare(strict_types=1);

/* SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later */

namespace Kadupul\Tests\DataInputGateway;

use Kadupul\DataInput\Application\DataInputConflict;
use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\DataInput\Infrastructure\Legacy\LegacyDataInputGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

test('rejected worker responses cannot confirm mutation', function (string $mode, string $exception, string $message): void {
    [$gateway, $audit, $directory] = gateway($mode);
    try {
        expect(fn() => $gateway->execute(9, 'save', 3))->toThrow(function (\Throwable $error) use (&$exception, &$message): void {
            expect($error)->toBeInstanceOf($exception)
                ->and($error->getMessage())->toContain($message);
        }, message: 'Rejected response confirmed the mutation.');
        expect($audit->events)->toHaveCount(1)
            ->and($audit->events[0]->outcome)->toBe($mode === 'denied' ? AuditEvent::DENIED : AuditEvent::FAILED);
    } finally {
        cleanup($directory);
    }
})->with('rejected responses');

dataset('rejected responses', function (): iterable {
    foreach (['actor', 'action', 'request_id', 'nonce', 'result'] as $key) {
        yield $key => [$key, \RuntimeException::class, 'could not be verified'];
    }
    yield 'missing framing' => ['missing', \RuntimeException::class, 'outcome is unknown'];
    yield 'malformed JSON' => ['malformed', \JsonException::class, 'Syntax error'];
    yield 'target mismatch' => ['target', \RuntimeException::class, 'target could not be verified'];
    yield 'worker failure' => ['failed', \RuntimeException::class, 'Operation failed'];
    yield 'worker exit' => ['exit', \RuntimeException::class, 'Operation failed'];
    yield 'grant denied' => ['denied', DataInputDenied::class, 'Access denied'];
    yield 'stale revision' => ['conflict', DataInputConflict::class, 'changed'];
    yield 'missing input' => ['not_found', \Kadupul\DataInput\Domain\DataInputNotFound::class, 'Data input not found.'];
    yield 'missing field' => ['field_not_found', \Kadupul\DataInput\Domain\DataInputNotFound::class, 'Field does not belong to this input.'];
    yield 'validation rejected' => ['invalid', \InvalidArgumentException::class, 'Invalid input fixture'];
});

test('confirmed and partial responses keep their audit meaning', function (string $mode, string $action, bool $partial, int $id): void {
    [$gateway, $audit, $directory] = gateway($mode);
    try {
        $result = $gateway->execute(9, $action, 3);
        expect($result['id'])->toBe($id)
            ->and($result['partial'])->toBe($partial)
            ->and($audit->events)->toHaveCount(1)
            ->and($audit->events[0]->outcome)->toBe($partial ? AuditEvent::FAILED : AuditEvent::SUCCEEDED)
            ->and($audit->events[0]->decision)->toBe(AuditEvent::ALLOWED);
    } finally {
        cleanup($directory);
    }
})->with('accepted responses');

dataset('accepted responses', function (): iterable {
    yield ['ok', 'save', false, 3];
    yield ['partial', 'propagate', true, 3];
    yield ['duplicate', 'duplicate', false, 4];
    yield ['audit_failure', 'save', false, 3];
});

test('bulk selection responses are verified before presentation', function (string $mode, bool $valid): void {
    [$gateway, $audit, $directory] = gateway($mode);
    try {
        if (!$valid) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('target could not be verified');
        }
        $result = $gateway->execute(9, 'selection', 0, ['ids' => [3]]);
        expect($result['selection'])->toBe([3 => str_repeat('a', 64)])
            ->and($result['names'])->toBe(['Fixture'])
            ->and($audit->events)->toBe([]);
    } finally {
        cleanup($directory);
    }
})->with('selection responses');

dataset('selection responses', function (): iterable {
    yield ['selection_ok', true];
    yield ['selection_id', false];
    yield ['selection_revision', false];
    yield ['selection_name', false];
});

test('configured executable path reaches the process unchanged', function (string $name): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX executable filenames and shell wrappers.');
    }
    [, $audit, $directory] = gateway('ok');
    $wrapper = $directory . '/' . $name;
    try {
        file_put_contents($wrapper, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
        chmod($wrapper, 0700);
        if ($name !== trim($name)) {
            expect($directory . '/' . trim($name))->not->toBeFile();
        }
        $direct = new \Symfony\Component\Process\Process([$wrapper, '-r', 'echo "working executable";']);
        $direct->run();
        expect($direct->isSuccessful())->toBeTrue($direct->getErrorOutput())
            ->and($direct->getOutput())->toBe('working executable');
        $configuredGateway = gatewayForDirectory($directory, $audit, $wrapper);
        expect($configuredGateway->execute(9, 'save', 3))->toBe(['id' => 3, 'partial' => false])
            ->and($audit->events[0]->outcome)->toBe(AuditEvent::SUCCEEDED);
    } finally {
        if (is_file($wrapper)) {
            unlink($wrapper);
        }
        cleanup($directory);
    }
})->with('configured executable names');

dataset('configured executable names', function (): iterable {
    yield 'normal filename' => ['php-normal'];
    yield 'leading whitespace filename' => [' php-leading'];
    yield 'trailing whitespace filename' => ['php-trailing '];
});

test('whitespace only configured executable uses the runtime fallback', function (): void {
    [, $audit, $directory] = gateway('ok');
    try {
        $fallbackGateway = gatewayForDirectory($directory, $audit, " \t\n");
        expect($fallbackGateway->execute(9, 'save', 3))->toBe(['id' => 3, 'partial' => false])
            ->and($audit->events[0]->outcome)->toBe(AuditEvent::SUCCEEDED);
    } finally {
        cleanup($directory);
    }
});

test('windows fallback launches php exe when the setting is empty', function (): void {
    [$gateway, $audit, $directory] = gateway('ok');
    try {
        $wrapper = null;
        $binaryDirectory = PHP_BINDIR;
        if (PHP_OS_FAMILY !== 'Windows') {
            $wrapper = $directory . '/php.exe';
            file_put_contents($wrapper, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
            chmod($wrapper, 0700);
            $binaryDirectory = $directory;
        }
        $program = 'require ' . var_export(dirname(__DIR__, 2) . '/include/vendor/autoload.php', true) . ';'
            . 'define("Kadupul\\DataInput\\Infrastructure\\Legacy\\PHP_OS_FAMILY", "Windows");'
            . 'define("Kadupul\\DataInput\\Infrastructure\\Legacy\\PHP_BINDIR", ' . var_export($binaryDirectory, true) . ');'
            . '$pdo = new PDO("sqlite::memory:"); $pdo->exec("CREATE TABLE settings(name TEXT,value TEXT)");'
            . '$database = new class($pdo) implements \Kadupul\Platform\Contract\DatabaseConnection { public function __construct(private PDO $pdo) {} public function get(): PDO { return $this->pdo; } };'
            . '$audit = new class implements \Kadupul\IdentityAccess\Contract\AuditTrail { public function record(\Kadupul\IdentityAccess\Contract\AuditEvent $event): void {} };'
            . '$gateway = new \Kadupul\DataInput\Infrastructure\Legacy\LegacyDataInputGateway($database, $audit, ' . var_export($directory, true) . ');'
            . 'echo json_encode($gateway->execute(9,"save",3));';
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $program]);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['id'])->toBe(3);
    } finally {
        if ($wrapper !== null) {
            unlink($wrapper);
        }
        cleanup($directory);
    }
});

test('bulk audit identifies every validated target', function (string $mode, string $action, bool $valid, array $expectedIds, string $outcome): void {
    [$gateway, $audit, $directory] = gateway($mode);
    try {
        try {
            $gateway->execute(9, $action, 0, ['selection' => [3 => str_repeat('a', 64), 5 => str_repeat('b', 64)]]);
            expect($valid)->toBeTrue('Invalid worker targets were accepted.');
        } catch (\RuntimeException $error) {
            expect($valid)->toBeFalse($error->getMessage());
        }
        expect(array_map(static fn(AuditEvent $event): string => $event->targetId, $audit->events))->toBe($expectedIds)
            ->and(array_unique(array_map(static fn(AuditEvent $event): string => $event->correlationId, $audit->events)))->toHaveCount(1);
        foreach ($audit->events as $event) {
            expect($event->outcome)->toBe($outcome)
                ->and($event->action)->toBe('data-input.' . $action);
        }
    } finally {
        cleanup($directory);
    }
})->with('bulk audit responses');

dataset('bulk audit responses', function (): iterable {
    yield ['bulk_delete', 'bulk_delete', true, ['3', '5'], AuditEvent::SUCCEEDED];
    yield ['bulk_duplicate', 'bulk_duplicate', true, ['7', '8'], AuditEvent::SUCCEEDED];
    yield ['bulk_audit_failure', 'bulk_duplicate', true, ['7', '8'], AuditEvent::SUCCEEDED];
    yield ['bulk_partial', 'bulk_duplicate', true, ['7', '8'], AuditEvent::FAILED];
    yield ['bulk_bad_id', 'bulk_duplicate', false, ['3', '5'], AuditEvent::FAILED];
    yield ['bulk_mismatch', 'bulk_delete', false, ['3', '5'], AuditEvent::FAILED];
    yield ['bulk_repeated', 'bulk_duplicate', false, ['3', '5'], AuditEvent::FAILED];
});

function gateway(string $mode): array
{
    $directory = sys_get_temp_dir() . '/data-input-gateway-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/bin/legacy-data-input.php', <<<'PHP'
<?php
$c=json_decode(stream_get_contents(STDIN),true);
$mode=json_decode(file_get_contents('mode.json'),true);
if (str_starts_with($mode, 'selection_')) {
    $result = ['selection' => [3 => str_repeat('a', 64)], 'names' => ['Fixture']];
    if ($mode === 'selection_id') $result['selection'] = [4 => str_repeat('a', 64)];
    if ($mode === 'selection_revision') $result['selection'][3] = 'bad';
    if ($mode === 'selection_name') $result['names'] = [42];
    echo 'KADUPUL_DATA_INPUT_RESULT=', json_encode(['actor' => $c['actor'], 'action' => $c['action'], 'request_id' => $c['id'], 'nonce' => $c['nonce'], 'status' => 'ok', 'result' => $result]), PHP_EOL;
    exit;
}

$r=['actor'=>$c['actor'],'action'=>$c['action'],'request_id'=>$c['id'],'nonce'=>$c['nonce'],'status'=>'ok','result'=>['id'=>$c['id']]];
if (str_starts_with($mode, 'bulk_')) {
    $r['result'] = ['ids' => $mode === 'bulk_delete' ? [3, 5] : [7, 8]];
    if ($mode === 'bulk_bad_id') $r['result']['ids'] = [7, 'bad'];
    if ($mode === 'bulk_repeated') $r['result']['ids'] = [7, 7];
    if ($mode === 'bulk_partial') $r['status'] = 'partial';
}

if (in_array($mode,['actor','action','request_id','nonce','result'],true)) $r[$mode]='mismatch';
if ($mode==='target'||$mode==='duplicate') $r['result']['id']=4;
if (in_array($mode,['denied','conflict','invalid','failed','partial','not_found'],true)) $r['status']=$mode;
if ($mode==='invalid') $r['result']['message']='Invalid input fixture';
if ($mode==='not_found') $r['result']['message']='Data input not found.';
if ($mode==='field_not_found') { $r['status']='not_found'; $r['result']['message']='Field does not belong to this input.'; }
if ($mode==='missing') { echo 'NO_RESULT'; exit; }
if ($mode==='malformed') { echo 'KADUPUL_DATA_INPUT_RESULT={broken}',PHP_EOL; exit; }
echo 'KADUPUL_DATA_INPUT_RESULT=',json_encode($r),PHP_EOL;
exit($mode==='exit'?1:0);
PHP);
    $audit = new class (in_array($mode, ['audit_failure', 'bulk_audit_failure'], true)) implements AuditTrail {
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
    return [gatewayForDirectory($directory, $audit, PHP_BINARY), $audit, $directory];
}

function gatewayForDirectory(string $directory, AuditTrail $audit, string $binary): LegacyDataInputGateway
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT,value TEXT)');
    $statement = $pdo->prepare('INSERT INTO settings VALUES (?,?)');
    $statement->execute(['path_php_binary', $binary]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    return new LegacyDataInputGateway($database, $audit, $directory);
}

function cleanup(string $directory): void
{
    unlink($directory . '/bin/legacy-data-input.php');
    unlink($directory . '/mode.json');
    rmdir($directory . '/bin');
    rmdir($directory);
}
