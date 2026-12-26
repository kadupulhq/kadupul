<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CacheClearConcurrency;

use Kadupul\Platform\Infrastructure\Symfony\CacheDirectoryLock;
use Kadupul\Platform\Infrastructure\Symfony\CacheLockPolicy;
use Kadupul\Platform\Infrastructure\Symfony\CacheRefreshInProgress;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// cache:clear swaps the production build directory while booted web kernels
// still load container service files from it by path. The installer worker
// runs that refresh while the web installer polls its status.

beforeEach(function (): void {
    $this->server = null;
    $this->errorLog = false;
    $this->directory = sys_get_temp_dir() . '/kadupul-cache-swap-' . bin2hex(random_bytes(8));
    $this->cacheRoot = $this->directory . '/cache';
    expect(mkdir($this->directory, 0o700))->toBeTrue();
    // Refusal warnings from in-process locks go to an owned file.
    $this->errorLog = ini_set('error_log', $this->directory . '/php-error.log');
    $warmup = console('cache:warmup');
    $warmup->run();
    expect($warmup->getExitCode())->toBe(0, $warmup->getErrorOutput());
});

afterEach(function (): void {
    $this->server?->stop();
    if ($this->errorLog !== false) {
        ini_set('error_log', $this->errorLog);
    }
    // Rate-limit markers of in-process refusals live in the system temporary directory.
    foreach (['/fresh/cache/prod', '/fresh/cache/other', '/shared-777/prod', '/shared-757/prod'] as $buildDir) {
        $marker = sys_get_temp_dir() . '/kadupul-cache-lock-warning-' . hash('sha256', $this->directory . $buildDir);
        if (is_file($marker)) {
            unlink($marker);
        }
    }
    (new Filesystem())->remove($this->directory);
});

test('cache clear waits for booted web request before swapping its container', function (): void {
    $address = startServer();
    $request = send($address, '/?pause=1');
    waitFor(fn(): bool => is_file($this->directory . '/booted'), 'web kernel boots');

    $clear = console('cache:clear');
    $clear->start();
    $warmupDir = $this->cacheRoot . '/pro_';
    $deadline = microtime(true) + 4;
    $swapStarted = false;
    while (microtime(true) < $deadline && $clear->isRunning() && !$swapStarted) {
        $swapStarted = is_dir($warmupDir) || !is_dir($this->cacheRoot . '/prod');
        usleep(10000);
    }
    $waiting = $clear->isRunning();

    touch($this->directory . '/release');
    $response = receive($request, 20);
    $clear->wait();

    expect($swapStarted)->toBeFalse('cache:clear began replacing the build directory under a booted web request')
        ->and($waiting)->toBeTrue('cache:clear finished while a booted web request still used the old container')
        ->and(strtok($response, "\r\n"))->toInclude(' 200 ', $response)
        ->and($response)->toContain('{"status":"ok"}')
        ->and($clear->getExitCode())->toBe(0, $clear->getErrorOutput())
        ->and($this->cacheRoot . '/prod/Kadupul_KernelProdContainer.php')->toBeFile();
});

// The installer refresh runs these two commands. Catalogues compiled by
// cache:clear are compiled under the exclusive lock, where every shipped
// locale together outlasted the bound a web request waits for.
test('translation catalogues are compiled by the warmup not under the cache clear lock', function (): void {
    $catalogues = fn(): array => array_values(array_unique(array_map(
        static fn(string $file): string => explode('.', basename($file))[1],
        glob($this->cacheRoot . '/prod/translations/catalogue.*.php') ?: [],
    )));

    $clear = console('cache:clear', '--no-optional-warmers');
    $clear->run();
    expect($clear->getExitCode())->toBe(0, $clear->getErrorOutput())
        ->and($this->cacheRoot . '/prod/Kadupul_KernelProdContainer.php')->toBeFile()
        ->and($catalogues())->toBe([]);

    $warmup = console('cache:warmup');
    $warmup->run();
    expect($warmup->getExitCode())->toBe(0, $warmup->getErrorOutput());
    $shipped = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/locales/catalogs.json'), true, 8, JSON_THROW_ON_ERROR)['translated_locales'];
    expect(count($shipped))->toBeGreaterThanOrEqual(40);
    $compiled = $catalogues();
    foreach ($shipped as $locale) {
        // fr-FR is served as fr (ConsoleTranslations).
        expect($compiled)->toInclude($locale === 'fr-FR' ? 'fr' : str_replace('-', '_', $locale), $locale);
    }
});

test('web request waits while cache is being replaced', function (): void {
    $address = startServer();
    $lock = CacheDirectoryLock::exclusive($this->cacheRoot . '/prod', 1);
    try {
        $request = send($address, '/');
        $read = [$request];
        $write = $except = null;
        expect(stream_select($read, $write, $except, 1))->toBe(0, 'web request ran while the cache was locked for replacement');
    } finally {
        $lock->release();
    }
    $response = receive($request, 20);
    expect(strtok($response, "\r\n"))->toInclude(' 200 ', $response);
});

test('background child does not inherit shared lock', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('exec_background() uses start on Windows.');
    }
    $buildDir = $this->directory . '/inherit/prod';
    $shared = CacheDirectoryLock::shared($buildDir, 1);
    expect($shared)->toBeInstanceOf(CacheDirectoryLock::class);
    // The same shell form exec_background() uses to start the installer worker.
    exec('sleep 5 > /dev/null 2>&1 &');
    $shared->release();

    $exclusive = CacheDirectoryLock::exclusive($buildDir, 1);
    $exclusive->release();
    expect($this->directory . '/inherit/prod.lock')->toBeFile();
});

test('exclusive lock times out while reader is active', function (): void {
    $buildDir = $this->directory . '/reader/prod';
    $shared = CacheDirectoryLock::shared($buildDir, 1);
    expect($shared)->toBeInstanceOf(CacheDirectoryLock::class);
    $second = CacheDirectoryLock::shared($buildDir, 1);
    expect($second)->toBeInstanceOf(CacheDirectoryLock::class, 'readers share the lock');
    try {
        $started = microtime(true);
        expect(fn() => CacheDirectoryLock::exclusive($buildDir, 0.2))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('Cannot lock the Symfony cache');
        }, message: 'the exclusive lock was granted while readers held it');
        expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.2);
    } finally {
        $shared->release();
        $second->release();
    }
    CacheDirectoryLock::exclusive($buildDir, 1)->release();
});

test('web request answers 503 when refresh outlasts reader bound', function (): void {
    $address = startServer();
    $lock = CacheDirectoryLock::exclusive($this->cacheRoot . '/prod', 1);
    try {
        $started = microtime(true);
        $response = receive(send($address, '/'), 40);
        $waited = microtime(true) - $started;
    } finally {
        $lock->release();
    }
    expect(strtok($response, "\r\n"))->toInclude(' 503 ', $response)
        ->and($response)->toMatch('/^Retry-After: 5\r$/mi')
        ->and($waited)->toBeGreaterThanOrEqual(CacheDirectoryLock::SHARED_TIMEOUT_SECONDS - 0.5)
        ->toBeLessThan(CacheDirectoryLock::SHARED_TIMEOUT_SECONDS + 10)
        ->and(strtok(receive(send($address, '/'), 20), "\r\n"))->toContain(' 200 ');
});

test('refresh is not starved by overlapping readers', function (): void {
    $buildDir = $this->directory . '/busy/prod';
    $autoload = dirname(__DIR__, 2) . '/include/vendor/autoload.php';
    $readers = [];
    // Two readers whose shared locks always overlap: before writer
    // priority, flock() never granted the exclusive lock between them.
    foreach ([0, 1] as $reader) {
        $script = 'require ' . var_export($autoload, true) . ';'
            . 'usleep(' . (75000 * $reader) . '); $marker = ' . var_export($this->directory . '/reader' . $reader, true) . ';'
            . 'while (!is_file(' . var_export($this->directory . '/stop', true) . ')) {'
            . ' try { $lock = \\Kadupul\\Platform\\Infrastructure\\Symfony\\CacheDirectoryLock::shared(' . var_export($buildDir, true) . ', 0.2); } catch (\RuntimeException) { continue; }'
            . ' touch($marker); usleep(150000); $lock->release(); }';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->start();
        $readers[] = $process;
    }
    try {
        waitFor(fn(): bool => is_file($this->directory . '/reader0') && is_file($this->directory . '/reader1'), 'readers hold the lock');
        $started = microtime(true);
        $lock = CacheDirectoryLock::exclusive($buildDir, 5);
        $waited = microtime(true) - $started;
        try {
            expect(fn() => CacheDirectoryLock::shared($buildDir, 0.3))->toThrow(CacheRefreshInProgress::class, message: 'a reader passed the gate during the refresh');
        } finally {
            $lock->release();
        }
        expect($waited)->toBeLessThan(2, 'the refresh waited for more than the running readers');
        $shared = CacheDirectoryLock::shared($buildDir, 2);
        expect($shared)->toBeInstanceOf(CacheDirectoryLock::class);
        $shared->release();
    } finally {
        touch($this->directory . '/stop');
        foreach ($readers as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        }
    }
});

test('lock files are private to the application', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX modes do not apply on Windows.');
    }
    $parent = $this->directory . '/fresh/cache';
    CacheDirectoryLock::shared($parent . '/prod', 1)?->release();
    $mask = umask();
    expect(fileperms($this->directory . '/fresh/cache') & 0o777)->toBe(0o750 & ~$mask)
        ->and(fileperms($this->directory . '/fresh') & 0o777)->toBe(0o750 & ~$mask);
    foreach ([CacheDirectoryLock::path($parent . '/prod'), CacheDirectoryLock::gatePath($parent . '/prod')] as $file) {
        expect(fileperms($file) & 0o777)->toBe(0o640 & ~$mask, $file);
    }

    // Files another local user could open are refused by both sides.
    chmod(CacheDirectoryLock::path($parent . '/prod'), 0o644);
    expect(CacheDirectoryLock::shared($parent . '/prod', 1))->toBeNull();
    expect(fn() => CacheDirectoryLock::exclusive($parent . '/prod', 0.2))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toContain('Cannot create private Symfony cache lock files');
    }, message: 'a refresh locked a lock file readable by other users');

    $target = $this->directory . '/elsewhere';
    expect(touch($target) && chmod($target, 0o600))->toBeTrue()
        ->and(symlink($target, CacheDirectoryLock::gatePath($parent . '/other')))->toBeTrue()
        ->and(CacheDirectoryLock::shared($parent . '/other', 1))->toBeNull();
});

test('over permissive directory is refused', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX modes do not apply on Windows.');
    }
    foreach ([0o777, 0o757] as $mode) {
        $parent = $this->directory . '/shared-' . decoct($mode);
        expect(mkdir($parent, 0o700) && chmod($parent, $mode))->toBeTrue()
            ->and(CacheDirectoryLock::shared($parent . '/prod', 1))->toBeNull(decoct($mode));
        expect(fn() => CacheDirectoryLock::exclusive($parent . '/prod', 0.2))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('must be owned by the application user and not writable by other users');
        }, message: 'a refresh used lock files in a directory other users can write: ' . decoct($mode));
        expect(CacheDirectoryLock::path($parent . '/prod'))->not->toBeFile()
            ->and(CacheDirectoryLock::gatePath($parent . '/prod'))->not->toBeFile();
    }
});

test('creation restores the process umask', function (): void {
    $mask = umask();
    CacheDirectoryLock::shared($this->directory . '/mask/prod', 1)?->release();
    expect(umask())->toBe($mask);
});

test('refused lock file is logged once and requests continue', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX modes do not apply on Windows.');
    }
    $lockFile = CacheDirectoryLock::path($this->cacheRoot . '/prod');
    expect(touch($lockFile) && chmod($lockFile, 0o644))->toBeTrue();
    $address = startServer();
    foreach ([1, 2] as $attempt) {
        $response = receive(send($address, '/'), 20);
        expect(strtok($response, "\r\n"))->toInclude(' 200 ', $attempt . ': ' . $response);
    }
    $log = (string) $this->server?->getErrorOutput();
    expect(substr_count($log, 'web requests are running without the Symfony cache lock'))->toBe(1, $log)
        ->and($log)->toContain($lockFile)
        ->and(strstr($response, "\r\n\r\n") ?: '')->not->toInclude('Kadupul: ', 'the warning reached the response');
});

test('root uses application owned lock files but does not create them', function (): void {
    $application = 33;
    $directory = ['mode' => 0o040755, 'uid' => $application];
    $lockFile = ['mode' => 0o100640, 'uid' => $application];

    // Root (a privileged CLI upgrade) in the application user's directory.
    expect(CacheLockPolicy::directoryUsable($directory, 0))->toBeTrue()
        ->and(CacheLockPolicy::fileUsable($lockFile, false, 0, $application))->toBeTrue()
        ->and(CacheLockPolicy::mayCreate(0, $application))->toBeFalse('root would create a lock file the web user cannot open')
        ->and(CacheLockPolicy::mayCreate(0, 0))->toBeTrue();
    // The application user itself.
    expect(CacheLockPolicy::mayCreate($application, $application))->toBeTrue()
        ->and(CacheLockPolicy::fileUsable($lockFile, false, $application, $application))->toBeTrue();

    // Another unprivileged user's directory or file, other access, symlinks.
    expect(CacheLockPolicy::directoryUsable(['mode' => 0o040755, 'uid' => 1001], $application))->toBeFalse()
        ->and(CacheLockPolicy::directoryUsable(['mode' => 0o040757, 'uid' => $application], $application))->toBeFalse()
        ->and(CacheLockPolicy::directoryUsable(['mode' => 0o040775, 'uid' => $application], $application))->toBeTrue()
        ->and(CacheLockPolicy::fileUsable(['mode' => 0o100640, 'uid' => 1001], false, 0, $application))->toBeFalse()
        ->and(CacheLockPolicy::fileUsable(['mode' => 0o100644, 'uid' => $application], false, 0, $application))->toBeFalse()
        ->and(CacheLockPolicy::fileUsable($lockFile, true, 0, $application))->toBeFalse()
        ->and(CacheLockPolicy::fileUsable(['mode' => 0o040750, 'uid' => $application], false, 0, $application))->toBeFalse();
});

function console(string $command, string ...$options): Process
{
    $root = dirname(__DIR__, 2);

    return new Process(
        [PHP_BINARY, '-d', 'memory_limit=-1', $root . '/bin/console', $command, ...$options, '--env=prod', '--no-debug', '--no-interaction'],
        $root,
        ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_CACHE_DIR' => test()->cacheRoot],
        null,
        120,
    );
}

function startServer(): string
{
    $root = dirname(__DIR__, 2);
    $router = test()->directory . '/front.php';
    // A minimal production front controller like install.php: handle a
    // route through lazily loaded container services, optionally booting
    // first and pausing while the test refreshes the cache.
    $source = '<?php $_SERVER["APP_CACHE_DIR"] = ' . var_export(test()->cacheRoot, true) . ';'
        . 'require ' . var_export($root . '/include/vendor/autoload.php', true) . ';'
        . '$kernel = new \Kadupul\Kernel("prod", false);'
        . 'if (isset($_GET["pause"])) { $kernel->boot(); touch(' . var_export(test()->directory . '/booted', true) . ');'
        . '$deadline = microtime(true) + 30; while (!is_file(' . var_export(test()->directory . '/release', true) . ') && microtime(true) < $deadline) { usleep(10000); } }'
        . '$request = \Symfony\Component\HttpFoundation\Request::create("/healthz");'
        . '$response = $kernel->handle($request); $response->send(); $kernel->terminate($request, $response);';
    expect(file_put_contents($router, $source))->not->toBeFalse();
    $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
    expect($socket)->toBeResource($message);
    $address = stream_socket_get_name($socket, false);
    expect($address)->toBeString();
    fclose($socket);
    test()->server = new Process([PHP_BINARY, '-S', $address, $router], $root, ['TMPDIR' => test()->directory]);
    test()->server->start();
    waitFor(static function () use ($address): bool {
        $connection = @stream_socket_client('tcp://' . $address, $error, $message, 0.1);
        if (!is_resource($connection)) {
            return false;
        }
        fclose($connection);

        return true;
    }, 'fixture server listens');

    return $address;
}

/** @return resource */
function send(string $address, string $path)
{
    $connection = stream_socket_client('tcp://' . $address, $error, $message, 5);
    expect($connection)->toBeResource($message);
    fwrite($connection, "GET {$path} HTTP/1.0\r\nHost: localhost\r\n\r\n");

    return $connection;
}

/** @param resource $connection */
function receive($connection, int $timeout): string
{
    stream_set_timeout($connection, $timeout);
    $response = stream_get_contents($connection);
    fclose($connection);
    expect($response)->toBeString()
        ->not->toBe('', (string) test()->server?->getErrorOutput());

    return $response;
}

function waitFor(\Closure $condition, string $description): void
{
    $deadline = microtime(true) + 15;
    while (!$condition()) {
        expect(microtime(true) < $deadline)->toBeTrue($description . ': ' . test()->server?->getErrorOutput());
        usleep(10000);
    }
}
