<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\UnixSocketAuditTrail;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Infrastructure\Audit\UnixSocketAuditTrail;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->directory = realpath(sys_get_temp_dir()) . '/audit-' . bin2hex(random_bytes(5));
    mkdir($this->directory, 0o700);
    $this->socket = $this->directory . '/events.sock';
    $this->owner = fileowner($this->directory);
    $this->event = new AuditEvent(str_repeat('a', 32), 7, 'monitoring.plan.activate.authorize', 'collection_plan', '42:abc', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
});

afterEach(function (): void {
    if (isset($this->collector)) {
        $this->collector->stop(0.1);
    }
    (new Filesystem())->remove($this->directory);
});

/** A single-use local collector. Only the synthetic event is echoed back to the test. */
function collector(string $mode): Process
{
    $program = <<<'PHP'
        $server = stream_socket_server('unix://' . $argv[1]);
        if (!$server || !chmod($argv[1], 0600)) {
            exit(2);
        }
        echo "READY\n";
        $client = stream_socket_accept($server, 3);
        if (!$client) {
            exit(3);
        }
        stream_set_timeout($client, 2);
        $line = stream_get_contents($client, 1024);
        if (!$line || !feof($client)) {
            exit(4);
        }
        echo $line;
        $receipt = 'STORED ' . hash('sha256', $line) . "\n";
        switch ($argv[2]) {
            case 'accepted':
                fwrite($client, substr($receipt, 0, 7));
                usleep(5000);
                fwrite($client, substr($receipt, 7));
                break;
            case 'stale':
                $other = str_replace('"outcome":"succeeded"', '"outcome":"failed"', $line);
                fwrite($client, 'STORED ' . hash('sha256', $other) . "\n");
                break;
            case 'partial':
                fwrite($client, rtrim($receipt));
                break;
            case 'excess':
                fwrite($client, $receipt . "unexpected payload\n");
                break;
            case 'diagnostic':
                fwrite($client, "collector diagnostic\n");
                break;
            case 'silent':
                break;
            case 'open':
                fwrite($client, $receipt);
                usleep(1000000);
                break;
            case 'slow':
                foreach (str_split($receipt) as $byte) {
                    if (@fwrite($client, $byte) !== 1) {
                        break;
                    }
                    usleep(30000);
                }
                break;
            default:
                exit(5);
        }
        fclose($client);
        fclose($server);
        PHP;
    $server = test()->collector = new Process([PHP_BINARY, '-n', '-r', $program, test()->socket, $mode]);
    $server->setTimeout(5);
    $server->start();
    expect($server->waitUntil(static fn(string $type, string $chunk): bool => $type === Process::OUT && $chunk === "READY\n"))->toBeTrue();

    return $server;
}

test('a collector receives only the closed event and confirms its exact bytes', function (): void {
    $server = collector('accepted');
    chmod($this->directory, 0o710);
    chmod($this->socket, 0o660);
    (new UnixSocketAuditTrail($this->socket, $this->owner))->record($this->event);

    expect($server->wait())->toBe(0)
        ->and($server->getOutput())->toBe("READY\n" . $this->event->json() . "\n");
});

test('the receipt must confirm this event and contain no other data', function (string $mode): void {
    $server = collector($mode);
    $trail = new UnixSocketAuditTrail($this->socket, $this->owner);

    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class, 'Audit collector did not confirm storage.')
        ->and($server->wait())->toBe(0)
        ->and($server->getOutput())->toBe("READY\n" . $this->event->json() . "\n");
})->with(['silent', 'stale', 'partial', 'excess', 'diagnostic']);

test('a single deadline limits even a peer sending bytes or holding a valid receipt open', function (string $mode): void {
    $server = collector($mode);
    $trail = new UnixSocketAuditTrail($this->socket, $this->owner, 120);
    $start = hrtime(true);
    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class);
    $elapsed = (hrtime(true) - $start) / 1e6;

    expect($elapsed)->toBeGreaterThan(60)->toBeLessThan(850)
        ->and($server->getOutput())->toBe("READY\n" . $this->event->json() . "\n");
})->with(['slow', 'open']);

test('an unsafe endpoint cannot receive an event', function (string $fault): void {
    if ($fault === 'writable ancestor') {
        mkdir($this->directory . '/private', 0o700);
        $this->socket = $this->directory . '/private/events.sock';
    }
    $server = collector('accepted');
    $socket = $this->socket;
    $owner = $this->owner;
    switch ($fault) {
        case 'owner':
            $owner++;
            break;
        case 'socket mode':
            chmod($socket, 0o666);
            break;
        case 'writable directory':
        case 'writable ancestor':
            chmod($this->directory, 0o770);
            break;
        case 'socket symlink':
            $socket = $this->directory . '/alias';
            symlink($this->socket, $socket);
            break;
        case 'parent symlink':
            symlink($this->directory, $this->directory . '/alias');
            $socket = $this->directory . '/alias/events.sock';
            break;
    }
    $trail = new UnixSocketAuditTrail($socket, $owner);
    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class)
        ->and($server->getOutput())->toBe("READY\n");
})->with(['owner', 'socket mode', 'writable directory', 'writable ancestor', 'socket symlink', 'parent symlink']);

test('missing, inactive and ordinary files fail closed without local fallback', function (): void {
    $trail = new UnixSocketAuditTrail($this->socket, $this->owner);
    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class)
        ->and(scandir($this->directory))->toBe(['.', '..']);
    touch($this->socket);
    chmod($this->socket, 0o600);
    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class)
        ->and(file_get_contents($this->socket))->toBe('');
    unlink($this->socket);
    $listener = stream_socket_server('unix://' . $this->socket);
    chmod($this->socket, 0o600);
    fclose($listener);
    expect(fn() => $trail->record($this->event))->toThrow(\RuntimeException::class);
});

test('the operator configuration requires an absolute bounded path, uid and deadline', function (string $path, int $owner, int $timeout): void {
    expect(fn() => new UnixSocketAuditTrail($path, $owner, $timeout))->toThrow(\InvalidArgumentException::class);
})->with([
    ['tcp://localhost:8000', 0, 100],
    ['audit/events.sock', 0, 100],
    ['/run/../events.sock', 0, 100],
    ["/run/audit\0.sock", 0, 100],
    ['/run/' . str_repeat('a', 99), 0, 100],
    ['/run/events.sock', -1, 100],
    ['/run/events.sock', 0, 0],
    ['/run/events.sock', 0, 5001],
]);
