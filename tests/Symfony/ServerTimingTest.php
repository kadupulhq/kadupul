<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ServerTiming;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Profiling\RequestProfileLog;
use Kadupul\Platform\Infrastructure\Symfony\ServerTiming;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Middleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

beforeEach(function (): void {
    $this->logPath = '';
    $this->logPath = sys_get_temp_dir() . '/kadupul-profile-' . bin2hex(random_bytes(6)) . '/requests.jsonl';
    putenv('KADUPUL_PROFILE_LOG=' . $this->logPath);
});

afterEach(function (): void {
    putenv('KADUPUL_PROFILE_LOG');
    if (is_file($this->logPath)) {
        unlink($this->logPath);
    }
    if (is_dir(dirname($this->logPath))) {
        rmdir(dirname($this->logPath));
    }
});

test('adds server timing in test env', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $response = $kernel->handle(Request::create('/healthz'));

        expect((string) $response->headers->get('Server-Timing'))->toMatch('/\Aapp;dur=\d+(\.\d+)?, db;desc="\d+ queries", mem;desc="\d+"\z/');
    } finally {
        $kernel->shutdown();
    }
});

test('profiler collects workflows with a console only rendering fixture', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleAccess::class, $this->createStub(ConsoleAccess::class));

        $request = Request::create('/healthz');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->has('Server-Timing'))->toBeTrue();
    } finally {
        $kernel->shutdown();
    }
});

test('reports the doctrine query count', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer();
        $holder = $container->get('test.service_container')->get('doctrine.debug_data_holder');
        expect($holder)->toBeInstanceOf(DebugDataHolder::class);

        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            new \Doctrine\DBAL\Configuration()->setMiddlewares([new Middleware($holder, null, 'local')]),
        );
        $container->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($connection): void {
                $connection->executeQuery('SELECT 1');
                $connection->executeQuery('SELECT 2');
            },
        );

        $response = $kernel->handle(Request::create('/healthz'));

        expect((string) $response->headers->get('Server-Timing'))->toContain('db;desc="2 queries"');
    } finally {
        $kernel->shutdown();
    }
});

test('prod container has no profiler or server timing service', function (): void {
    $kernel = new Kernel('prod', false);
    try {
        $kernel->boot();
        $container = $kernel->getContainer();

        expect($container->has(ServerTiming::class))->toBeFalse()
            ->and($container->has('profiler'))->toBeFalse()
            ->and($container->has('web_profiler.controller.profiler'))->toBeFalse();
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('WebProfilerBundle', $kernel->getBundles());
        $response = $kernel->handle(Request::create('/healthz'));
        expect($response->headers->has('Server-Timing'))->toBeFalse();
    } finally {
        $kernel->shutdown();
    }
});

test('writes one json line per request carrying the profile id', function (): void {
    $kernel = new Kernel('test', true);
    try {
        foreach (['run-1', 'run-2'] as $id) {
            $request = Request::create('/healthz');
            $request->headers->set('X-Kadupul-Profile-Id', $id);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
        }
    } finally {
        $kernel->shutdown();
    }

    $lines = file($this->logPath, FILE_IGNORE_NEW_LINES);
    expect($lines)->toBeArray()
        ->toHaveCount(2);
    $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($record))->toBe(['id', 'path', 'ms', 'queries', 'peak_bytes'])
        ->and($record['id'])->toBe('run-1')
        ->and($record['path'])->toBe('/healthz')
        ->and($record['queries'])->toBeInt()
        ->and($record['peak_bytes'])->toBeGreaterThan(0)
        ->and(json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR)['id'])->toBe('run-2');
});

test('records null queries when the counter is absent', function (): void {
    $listener = new ServerTiming(new RequestProfileLog($this->logPath), true, null);
    $request = Request::create('/healthz');
    $request->headers->set('X-Kadupul-Profile-Id', 'no-holder');
    $response = new \Symfony\Component\HttpFoundation\Response();
    $kernel = $this->createStub(HttpKernelInterface::class);

    $listener->onResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
    $listener->onTerminate(new TerminateEvent($kernel, $request, $response));

    expect((string) $response->headers->get('Server-Timing'))->not->toContain('db;');
    $record = json_decode((string) file_get_contents($this->logPath), true, flags: JSON_THROW_ON_ERROR);
    \PHPUnit\Framework\Assert::assertArrayHasKey('queries', $record);
    expect($record['queries'])->toBeNull();
});

test('reports no query count for an unusable holder value', function (): void {
    $holder = new class extends DebugDataHolder {
        public function getData(): array
        {
            return ['unavailable' => null];
        }
    };
    $listener = new ServerTiming(new RequestProfileLog($this->logPath), true, $holder);
    $request = Request::create('/healthz');
    $request->headers->set('X-Kadupul-Profile-Id', 'unusable-holder');
    $response = new \Symfony\Component\HttpFoundation\Response();
    $kernel = $this->createStub(HttpKernelInterface::class);

    $listener->onResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
    $listener->onTerminate(new TerminateEvent($kernel, $request, $response));

    expect((string) $response->headers->get('Server-Timing'))->not->toContain('db;');
    $record = json_decode((string) file_get_contents($this->logPath), true, flags: JSON_THROW_ON_ERROR);
    expect($record['queries'])->toBeNull();
});

test('writes nothing without the id header', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $request = Request::create('/healthz');
        $kernel->terminate($request, $kernel->handle($request));
    } finally {
        $kernel->shutdown();
    }

    expect($this->logPath)->not->toBeFile();
});

test('rejects a malformed id', function (): void {
    $log = new RequestProfileLog($this->logPath);
    foreach (['', 'a b', "x\n{\"id\":\"forged\"}", str_repeat('a', 65), "ok\n"] as $id) {
        $log->append($id, '/healthz', 1.5, 0, 1024);
    }
    expect($this->logPath)->not->toBeFile();

    $log->append(str_repeat('a', 64), '/healthz', 1.5, 3, 1024);
    $lines = file($this->logPath, FILE_IGNORE_NEW_LINES);
    expect($lines)->toHaveCount(1)
        ->and(json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR)['queries'])->toBe(3);
});

test('debug off in the test env keeps the header and reports no query count', function (): void {
    // Without kernel.debug DoctrineBundle registers no DebugDataHolder, so
    // the count must be absent rather than a misleading zero.
    $kernel = new Kernel('test', false);
    try {
        $request = Request::create('/healthz');
        $request->headers->set('X-Kadupul-Profile-Id', 'debug-off');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        expect((string) $response->headers->get('Server-Timing'))->toMatch('/\Aapp;dur=\d+(\.\d+)?, mem;desc="\d+"\z/');
    } finally {
        $kernel->shutdown();
    }

    $record = json_decode((string) file_get_contents($this->logPath), true, flags: JSON_THROW_ON_ERROR);
    expect($record['id'])->toBe('debug-off')
        ->and($record['queries'])->toBeNull();
});

test('leaves sub requests without a header', function (): void {
    $listener = new ServerTiming(new RequestProfileLog($this->logPath), true, null);
    $response = new \Symfony\Component\HttpFoundation\Response();

    $listener->onResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('/healthz'), HttpKernelInterface::SUB_REQUEST, $response));

    expect($response->headers->has('Server-Timing'))->toBeFalse();
});

// json_encode() drops a zero fraction by default, so 17.0 would be read back as the integer 17.
test('a whole millisecond duration stays a float', function (): void {
    new RequestProfileLog($this->logPath)->append('whole', '/healthz', 17.0, 1, 1024);

    $line = file_get_contents($this->logPath);
    expect($line)->toBeString()
        ->toContain('"ms":17.0,')
        ->and(json_decode($line, true, flags: JSON_THROW_ON_ERROR)['ms'])->toBe(17.0);
});

test('skips a record it cannot encode', function (): void {
    new RequestProfileLog($this->logPath)->append('not-finite', '/healthz', INF, 1, 1024);

    expect($this->logPath)->not->toBeFile();
});

test('skips the record when the log directory cannot be created', function (): void {
    mkdir(dirname($this->logPath));
    $blocker = dirname($this->logPath) . '/blocker';
    touch($blocker);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_WARNING);
    try {
        new RequestProfileLog($blocker . '/requests.jsonl')->append('blocked', '/healthz', 1.0, 1, 1024);
    } finally {
        restore_error_handler();
        unlink($blocker);
    }

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('mkdir')
        ->and($blocker . '/requests.jsonl')->not->toBeFile();
});
