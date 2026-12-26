<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/InstallerProbeDiagnostics.php';

test('locked symfony basename only log retains an explicit fingerprint', function (): void {
    $stream = fopen('php://temp', 'w+');
    self::assertIsResource($stream);
    try {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                throw new \LogicException('This diagnostic does not execute a request.');
            }
        };
        $secret = 'probe-password-keep-private';
        $error = new \Error('SELECT credential; password=' . $secret);
        $listener = new ErrorListener(null, new Logger(output: $stream));
        $listener->logKernelException(new ExceptionEvent($kernel, Request::create('/?APP_SECRET=' . $secret), HttpKernelInterface::MAIN_REQUEST, $error));
        rewind($stream);
        $log = stream_get_contents($stream);
        expect($log)->toBeString();
        expect($log)->toContain(' at ' . basename(__FILE__) . ' line ' . $error->getLine());
        self::assertStringNotContainsString(__FILE__, $log);
        $data = InstallerProbeDiagnostics::server($log, dirname(__DIR__, 2));
        expect($data['exception_classes'])->toBe(['Error']);
        expect($data['frames'])->toBe([]);
        expect($data['unresolved_frames'])->toBe([]);
        expect($data['logged_locations'])->toBe([['basename_sha256' => hash('sha256', basename(__FILE__)), 'line' => $error->getLine()]]);
        foreach ([$secret, 'SELECT', 'credential', 'APP_SECRET', basename(__FILE__)] as $forbidden) {
            self::assertStringNotContainsString($forbidden, json_encode($data, JSON_THROW_ON_ERROR));
        }
        // An arbitrary path-shaped message cannot publish its text, even
        // when it resembles Symfony's otherwise valid location suffix.
        $untrusted = 'Uncaught PHP Exception Error: "private" at ' . $secret . '.php line 77';
        $data = InstallerProbeDiagnostics::server(str_repeat($untrusted . "\n", 80), dirname(__DIR__, 2));
        expect($data['logged_locations'])->toHaveCount(1);
        expect($data['logged_locations'][0]['basename_sha256'])->toBe(hash('sha256', $secret . '.php'));
        self::assertStringNotContainsString($secret, json_encode($data, JSON_THROW_ON_ERROR));
        $many = '';
        for ($line = 1; $line <= 80; ++$line) $many .= 'Uncaught PHP Exception Error: "private" at example.php line ' . $line . "\n";
        expect(InstallerProbeDiagnostics::server($many, dirname(__DIR__, 2))['logged_locations'])->toHaveCount(32);
    } finally {
        fclose($stream);
    }
});

test('only real exception classes and contained code frames survive', function (): void {
    $root = sys_get_temp_dir() . '/installer-diagnostic-frames-' . bin2hex(random_bytes(8));
    expect(mkdir($root . '/src', 0700, true))->toBeTrue();
    expect(mkdir($root . '/config', 0700))->toBeTrue();
    file_put_contents($root . '/src/Kernel.php', '<?php');
    file_put_contents($root . '/config/bootstrap.php', '<?php');
    $outside = sys_get_temp_dir() . '/installer-diagnostic-outside-' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($outside, '<?php');
    try {
        expect(symlink($outside, $root . '/src/Outside.php'))->toBeTrue();
        $secret = 'probe-password-keep-private';
        $log = "PHP Fatal error: Uncaught RuntimeException: password=$secret SELECT credential FROM users in $root/src/Kernel.php:42\n"
            . "#0 $root/config/bootstrap.php(12): invoke('$secret', 'SELECT credential')\n"
            . "#1 /outside/project/private.php(19): ignored()\n"
            . "#2 $root/../private.php(25): ignored()\n"
            . "#3 $root/src/$secret.php(30): ignored()\n"
            . "#4 $root/src/Outside.php(31): ignored()\n"
            . "GET /?APP_SECRET=$secret HTTP/1.1\n";
        $data = InstallerProbeDiagnostics::server($log, $root);
        expect($data['exception_classes'])->toBe(['RuntimeException']);
        expect($data['frames'])->toBe([['file' => 'src/Kernel.php', 'line' => 42], ['file' => 'config/bootstrap.php', 'line' => 12]]);
        expect($data['log_sha256'])->toBe(hash('sha256', $log));
        expect($data['unresolved_frames'])->toBe([['path_sha256' => hash('sha256', 'src/' . $secret . '.php'), 'line' => 30],
            ['path_sha256' => hash('sha256', 'src/Outside.php'), 'line' => 31]]);
        foreach ([$secret, 'SELECT', 'credential', 'APP_SECRET', $root, $outside, 'Outside.php', 'invoke('] as $forbidden) {
            self::assertStringNotContainsString($forbidden, json_encode($data, JSON_THROW_ON_ERROR));
        }
    } finally {
        unlink($root . '/src/Kernel.php');
        if (is_link($root . '/src/Outside.php')) unlink($root . '/src/Outside.php');
        unlink($outside);
        unlink($root . '/config/bootstrap.php');
        rmdir($root . '/src');
        rmdir($root . '/config');
        rmdir($root);
    }
});

test('logged class names are resolved without loading their files', function (): void {
    $directory = sys_get_temp_dir() . '/probe-classes-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $marker = $directory . '/loaded';
    file_put_contents($directory . '/LoggedFailure.php', '<?php namespace ProbeLogged; touch(' . var_export($marker, true) . '); final class LoggedFailure extends \\RuntimeException {}');
    $loader = new \Composer\Autoload\ClassLoader();
    $loader->addPsr4('ProbeLogged\\', $directory);
    $loader->register();
    try {
        $data = InstallerProbeDiagnostics::server("PHP Fatal error: Uncaught ProbeLogged\\LoggedFailure: x\n"
            . "PHP Fatal error: Uncaught ProbeLogged\\NotInstalled: y\nPHP Fatal error: Uncaught Countable: z\n", '/owned/project');
        expect($data['exception_classes'])->toBe(['ProbeLogged\\LoggedFailure']);
        self::assertFileDoesNotExist($marker);
        expect(class_exists('ProbeLogged\\LoggedFailure', false))->toBeFalse();
    } finally {
        $loader->unregister();
        if (is_file($marker)) unlink($marker);
        unlink($directory . '/LoggedFailure.php');
        rmdir($directory);
    }
});

test('unknown messages are digested and log processing is bounded', function (): void {
    $log = str_repeat('x', InstallerProbeDiagnostics::MAX_LOG_BYTES) . ' password=private SQL SELECT private';
    $data = InstallerProbeDiagnostics::server($log, '/owned/project');
    expect($data['kind'])->toBe('unclassified');
    expect($data['exception_classes'])->toBe([]);
    expect($data['frames'])->toBe([]);
    expect($data['truncated'])->toBeTrue();
    expect($data['log_sha256'])->toBe(hash('sha256', substr($log, -InstallerProbeDiagnostics::MAX_LOG_BYTES)));
    self::assertStringNotContainsString('private', json_encode($data, JSON_THROW_ON_ERROR));
    $frames = '';
    for ($line = 1; $line <= 80; ++$line) $frames .= "#0 /owned/project/src/Kernel.php($line): call()\n";
    expect(InstallerProbeDiagnostics::server($frames, '/owned/project')['unresolved_frames'])->toHaveCount(32);
});

test('actual http helper admits 200 then retains 500 without secrets or masking cleanup', function (): void {
    $root = dirname(__DIR__, 2);
    require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
    $source = file_get_contents($root . '/tests/security/cdef_reference_web_installer_native_probe.php');
    expect($source)->toBeString();
    if (!function_exists(__NAMESPACE__ . '\\ProbeHttp\\webInstallerStatus')) {
        $functions = '';
        foreach (['webRequest', 'webInstallerStatus', 'webLifecycleDiagnostics'] as $name) $functions .= \test_php_function_source($source, $name);
        eval('namespace Kadupul\\Tests\\ProbeHttp; use PDO; use RuntimeException; use Throwable; ' . $functions);
    }
    /** @var callable(string,string):array<string,mixed> $readStatus */
    $readStatus = __NAMESPACE__ . '\\ProbeHttp\\webInstallerStatus';
    /** @var callable(\PDO,string,int,?string):void $lifecycle */
    $lifecycle = __NAMESPACE__ . '\\ProbeHttp\\webLifecycleDiagnostics';
    self::assertIsCallable($readStatus);
    self::assertIsCallable($lifecycle);
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    self::assertIsResource($listener);
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    expect($address)->toBeString();
    $directory = sys_get_temp_dir() . '/installer-diagnostics-' . bin2hex(random_bytes(8));
    $router = $directory . '/router.php';
    $cookies = $directory . '/cookies';
    $serverLog = $directory . '/server.log';
    $installerLog = $directory . '/installer.log';
    $cleanup = $directory . '/owned-cleanup';
    $body = 'password=probe-password-keep-private; SELECT credential; APP_SECRET=do-not-log';
    $script = '<?php if (str_starts_with($_SERVER["REQUEST_URI"], "/ok/")) { header("Content-Type: application/json"); echo "{\"state\":\"running\",\"progress\":0,\"schema\":\"1.2.31\"}"; return; } http_response_code(500); error_log("PHP Fatal error: Uncaught RuntimeException: password=probe-password-keep-private SELECT credential in " . getenv("PROBE_PROJECT_ROOT") . "/src/Kernel.php:42"); echo ' . var_export($body, true) . ';';
    $server = null;
    unset($GLOBALS['nativeInstallerStatusFailure']);
    try {
        expect(mkdir($directory, 0700))->toBeTrue();
        expect(file_put_contents($router, $script))->toBe(strlen($script));
        foreach ([$cookies, $installerLog, $cleanup] as $file) expect(file_put_contents($file, ''))->toBe(0);
        expect(chmod($cookies, 0600))->toBeTrue();
        $server = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'zend.exception_ignore_args=1', '-S', $address, $router], $root, ['PROBE_PROJECT_ROOT' => $root], timeout: 20);
        $server->start();
        $ready = false;
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
            if (is_resource($connection)) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(10000);
        }
        expect($ready)->toBeTrue($server->getErrorOutput());
        expect($readStatus('http://' . $address . '/ok/', $cookies)['state'])->toBe('running');
        self::assertArrayNotHasKey('nativeInstallerStatusFailure', $GLOBALS);
        $failure = null;
        try {
            $readStatus('http://' . $address . '/failure/', $cookies);
            self::fail('The unexpected HTTP500 must retain its original refusal.');
        } catch (\RuntimeException $exception) {
            $failure = $exception;
            expect($exception->getMessage())->toBe('The actual readonly installer status did not return its JSON contract: HTTP 500.');
        }
        expect($failure)->toBeInstanceOf(\RuntimeException::class);
        expect($GLOBALS['nativeInstallerStatusFailure']['http_status'])->toBe(500);
        expect($GLOBALS['nativeInstallerStatusFailure']['response_sha256'])->toBe(hash('sha256', $body));
        self::assertLessThanOrEqual($GLOBALS['nativeInstallerStatusFailure']['request_finished_us'], $GLOBALS['nativeInstallerStatusFailure']['request_started_us']);
        $GLOBALS['nativeInstallerStatusFailure']['injected_secret'] = 'probe-password-keep-private';
        expect(file_put_contents($serverLog, $server->getErrorOutput()))->toBeGreaterThan(0);
        $database = new \PDO('sqlite::memory:');
        $database->exec('CREATE TABLE settings (name TEXT, value TEXT); CREATE TABLE processes (tasktype TEXT, taskname TEXT, taskid INT, pid INT, timeout INT, started TEXT, last_update TEXT)');
        ob_start();
        $lifecycle($database, $installerLog, 0, $serverLog);
        $output = ob_get_clean();
        expect($output)->toBeString();
        expect(preg_match('/^WEB_STATUS_FAILURE (.+)$/m', $output, $matches))->toBe(1);
        $diagnostic = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual($diagnostic['request']['request_finished_us'], $diagnostic['captured_at_us']);
        expect($diagnostic['server']['exception_classes'])->toBe(['RuntimeException']);
        self::assertContains(['file' => 'src/Kernel.php', 'line' => 42], $diagnostic['server']['frames']);
        foreach (['probe-password-keep-private', 'SELECT credential', 'APP_SECRET', '?view=status'] as $forbidden) self::assertStringNotContainsString($forbidden, $output);
        // Inject a diagnostic serialization failure after the real HTTP500.
        // Finally must preserve that original error and still clean owned work.
        $GLOBALS['nativeInstallerStatusFailure']['request_started_us'] = INF;
        ob_start();
        try {
            try {
                throw $failure;
            } finally {
                $lifecycle($database, $installerLog, 0, $serverLog);
                expect(unlink($cleanup))->toBeTrue();
            }
        } catch (\RuntimeException $preserved) {
            expect($preserved)->toBe($failure);
        }
        $failedDiagnostic = ob_get_clean();
        expect($failedDiagnostic)->toContain('WEB_STATUS_FAILURE {"kind":"diagnostics_unavailable"}');
        self::assertFileDoesNotExist($cleanup);
    } finally {
        unset($GLOBALS['nativeInstallerStatusFailure']);
        try {
            $server?->stop(1);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) unlink($file);
            if (is_dir($directory)) rmdir($directory);
        }
    }
});
