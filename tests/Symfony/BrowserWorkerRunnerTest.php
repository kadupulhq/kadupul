<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BrowserWorkerRunner;

use Kadupul\IdentityAccess\Contract\BrowserSession;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerNotStarted;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerUnavailable;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyBrowserWorkerRunner;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/browser-runner-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/include', 0700, true);
    mkdir($this->directory . '/bin', 0700);
    file_put_contents($this->directory . '/include/config.php', '<?php $url_path = "/nested/"; $session_name = "Cacti";');
    file_put_contents($this->directory . '/include/cacti_version', '1.3.0');
    file_put_contents($this->directory . '/bin/legacy-probe.php', <<<'WORKER'
<?php
$raw = stream_get_contents(STDIN);
$command = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
echo json_encode(['status' => 'ok', 'actor' => $command['actor'], 'bytes' => strlen($raw), 'arguments' => count($argv), 'query' => $command['query']]);
WORKER);
});

afterEach(function (): void {
    foreach (['/bin/*', '/include/*'] as $pattern) {
        foreach (glob($this->directory . $pattern) ?: [] as $file) {
            unlink($file);
        }
    }
    rmdir($this->directory . '/bin');
    rmdir($this->directory . '/include');
    rmdir($this->directory);
});

dataset('methods', function (): iterable {
    yield 'GET read' => ['GET', BrowserWorkerMode::Read, true];
    yield 'HEAD read' => ['HEAD', BrowserWorkerMode::Read, true];
    yield 'POST read refused' => ['POST', BrowserWorkerMode::Read, false];
    yield 'GET mutation refused' => ['GET', BrowserWorkerMode::Mutation, false];
    yield 'HEAD mutation refused' => ['HEAD', BrowserWorkerMode::Mutation, false];
    yield 'PUT mutation refused' => ['PUT', BrowserWorkerMode::Mutation, false];
    yield 'POST mutation' => ['POST', BrowserWorkerMode::Mutation, true];
});

test('method admission uses the actual request', function (string $method, BrowserWorkerMode $mode, bool $admitted): void {
    if (!$admitted) {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('admitted native session');
    }
    $result = runner($method)->run('legacy-probe.php', ['page_path' => '/nested/managers.php'], 7, mode: $mode);
    expect($result['actor'])->toBe(7)
        ->and($result['arguments'])->toBe(1, 'Credentials and command must stay off argv.');
})->with('methods');

test('mutation accepts escaped text above the read limit', function (): void {
    $result = runner('POST')->run('legacy-probe.php', ['notes' => str_repeat("\x01", 65535)], 7, forwardRequest: false, mode: BrowserWorkerMode::Mutation);
    expect($result['bytes'])->toBeGreaterThan(BrowserWorkerMode::Read->inputLimit())
        ->and($result['query'])->toBe([]);
});

test('read retains its original input limit', function (): void {
    $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
    runner('GET')->run('legacy-probe.php', ['notes' => str_repeat('a', 65536)], 7);
});

test('mutation has a bounded input limit', function (): void {
    $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
    runner('POST')->run('legacy-probe.php', ['notes' => str_repeat('a', 1048576)], 7, mode: BrowserWorkerMode::Mutation);
});

test('an entry cannot replace the admitted actor', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    runner('POST')->run('legacy-probe.php', ['actor' => 9], 7, mode: BrowserWorkerMode::Mutation);
});

test('an entry cannot select a worker outside the owned bin directory', function (): void {
    symlink($this->directory . '/include/config.php', $this->directory . '/bin/legacy-outside.php');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('worker is unavailable');
    runner('POST')->run('legacy-outside.php', [], 7, mode: BrowserWorkerMode::Mutation);
});

dataset('invalid outputs', function (): iterable {
    yield 'malformed JSON' => ['echo "not JSON";', 'invalid response'];
    yield 'wrong actor' => ['echo json_encode(["status" => "ok", "actor" => 9]);', 'could not be confirmed'];
    yield 'failed exit' => ['fwrite(STDERR, "credential-canary"); exit(1);', 'could not be confirmed'];
    yield 'oversized stdout' => ['echo str_repeat("x", 8388609);', 'exceeds its limit'];
    yield 'oversized stderr' => ['fwrite(STDERR, str_repeat("x", 8388609));', 'exceeds its limit'];
    yield 'non-object envelope keys' => ['echo json_encode(["status" => "ok", "actor" => 7, 0 => "value"]);', 'invalid response'];
});

test('invalid worker output fails closed', function (string $body, string $message): void {
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php ' . $body);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);
    runner('POST')->run('legacy-probe.php', [], 7, mode: BrowserWorkerMode::Mutation);
})->with('invalid outputs');

dataset('denied phases', function (): iterable {
    yield 'handoff' => ['handoff'];
    yield 'denial identity' => ['denial-identity'];
    yield 'denial session' => ['denial-session'];
});

test('a failed worker logs its reported phase', function (string $phase): void {
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php fwrite(STDERR, json_encode(["phase" => ' . var_export($phase, true) . ', "class" => "RuntimeException", "file" => "probe.php", "line" => 3])); exit(1);');
    $logger = new class extends AbstractLogger {
        /** @var list<array<string, mixed>> */
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = $context;
        }
    };
    expect(fn() => runner('POST', logger: $logger)->run('legacy-probe.php', [], 7, mode: BrowserWorkerMode::Mutation))->toThrow(\RuntimeException::class, message: 'A failed worker must not succeed.');
    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['phase'])->toBe($phase);
})->with('denied phases');

test('a denied envelope is never returned as an admitted result', function (): void {
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php echo json_encode(["status" => "ok", "actor" => 7, "outcome" => "denied"]);');
    $this->expectException(BrowserWorkerDenied::class);
    runner('POST')->run('legacy-probe.php', [], 7, mode: BrowserWorkerMode::Mutation);
});

test('timeout stops the child before it can finish', function (): void {
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php usleep(1000000); file_put_contents(__DIR__ . "/finished", "unexpected");');
    try {
        runner('POST')->run('legacy-probe.php', [], 7, timeout: 0.02, mode: BrowserWorkerMode::Mutation);
        $this->fail('The child must time out.');
    } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
        expect($this->directory . '/bin/finished')->not->toBeFile();
    }
});

test('malformed utf8 is rejected before starting the worker', function (): void {
    $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
    runner('POST')->run('legacy-probe.php', ['notes' => "\xff"], 7, mode: BrowserWorkerMode::Mutation);
});

test('unavailable schema is rejected', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('installation version is unavailable');
    runner('POST', schema: '')->run('legacy-probe.php', [], 7, mode: BrowserWorkerMode::Mutation);
});

test('unavailable configured interpreter is rejected', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('configured PHP interpreter is unavailable');
    runner('POST', binary: $this->directory . '/missing-php')->run('legacy-probe.php', [], 7, mode: BrowserWorkerMode::Mutation);
});

test('a missing session cookie name is a worker that never started', function (): void {
    file_put_contents($this->directory . '/include/config.php', '<?php $url_path = "/nested/"; $cacti_session_name = "";');
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php file_put_contents(__DIR__."/started", "unexpected");');
    expect(fn() => runner('GET')->run('legacy-probe.php', [], 7, forwardRequest: false))->toThrow(function (BrowserWorkerUnavailable $error): void {
        expect($error)->toBeInstanceOf(BrowserWorkerNotStarted::class)
            ->and($error->getMessage())->toBe('The console session cookie name is unavailable.');
    }, message: 'Started a worker without the session cookie name.');
    expect($this->directory . '/bin/started')->not->toBeFile();
});

test('a false configuration query stops before starting any worker', function (): void {
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $runner = runner('GET', pdo: $pdo);
    expect($pdo->exec('DROP TABLE settings'))->not->toBeFalse();
    file_put_contents($this->directory . '/bin/legacy-probe.php', '<?php file_put_contents(__DIR__."/started", "unexpected");');
    $failure = null;
    try {
        $runner->run('legacy-probe.php', [], 7);
    } catch (\RuntimeException $error) {
        $failure = $error;
    }
    expect($failure)->not->toBeNull()
        ->and($failure->getMessage())->toBe('The installation configuration is unavailable.')
        ->and($this->directory . '/bin/started')->not->toBeFile();
});

function runner(string $method, string $schema = '1.3.0', string $binary = PHP_BINARY, ?\PDO $pdo = null, ?LoggerInterface $logger = null): LegacyBrowserWorkerRunner
{
    $pdo ??= new \PDO('sqlite::memory:');
    $pdo->exec("CREATE TABLE version (cacti TEXT); INSERT INTO version VALUES ('1.3.0'); CREATE TABLE settings (name TEXT, value TEXT)");
    $pdo->prepare('UPDATE version SET cacti = ?')->execute([$schema]);
    $statement = $pdo->prepare('INSERT INTO settings VALUES (?, ?)');
    $statement->execute(['path_php_binary', $binary]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $session = test()->createMock(BrowserSession::class);
    $session->method('read')->willReturn(['sess_user_id' => 7, 'sess_user_credential' => str_repeat('a', 64)]);
    $requests = new RequestStack();
    $requests->push(Request::create('/nested/managers.php?client=ignored', $method));

    return new LegacyBrowserWorkerRunner(test()->directory, $requests, $session, $database, new InstallationConfiguration(test()->directory), $logger ?? new NullLogger());
}
