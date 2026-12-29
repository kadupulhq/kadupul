<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\CspReportRoute;

use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Csp\ErrorLogCspViolationLog;
use Kadupul\Platform\Infrastructure\Symfony\Controller\CspReportController;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Kadupul\Platform\Infrastructure\Symfony\LocaleSubscriber;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

// The CSP report sink through the kernel: anonymous, bounded, rate limited and silent about its cap.

const REPORT = '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://example.test/"}}';

beforeEach(function (): void {
    $this->kernel = new Kernel('test', false);
    $this->log = tempnam(sys_get_temp_dir(), 'kadupul-csp-log');
    $this->previousLog = ini_set('error_log', $this->log);
});

afterEach(function (): void {
    ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
    $this->kernel->shutdown();
    if (is_file($this->log)) {
        unlink($this->log);
    }
});

test('only post is accepted and other methods get an empty 405', function (): void {
    foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
        $response = post(REPORT, method: $method);
        expect($response->getStatusCode())->toBe(405, $method)
            ->and($response->headers->get('Allow'))->toBe('POST')
            ->and($response->getContent())->toBe('');
    }
    // Request::create() upper-cases the method; a web server passes it through as sent.
    $lowercase = new Request(server: ['REQUEST_METHOD' => 'post', 'REQUEST_URI' => '/csp-report', 'CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: REPORT);
    expect($this->kernel->handle($lowercase)->getStatusCode())->toBe(405)
        ->and(logged())->toBe([]);
});

test('rejects invalid reports with plain text reasons and logs nothing', function (): void {
    $response = post(REPORT, 'text/html');
    expect($response->getStatusCode())->toBe(400)
        ->and($response->getContent())->toBe('Unsupported Content-Type')
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; charset=UTF-8');

    expect(post('')->getContent())->toBe('Empty body')
        ->and(post(str_repeat(' ', 16385) . REPORT)->getContent())->toBe('Body exceeds size limit')
        ->and(post('{')->getContent())->toBe('Invalid JSON')
        ->and(logged())->toBe([]);
});

test('accepted report is logged and answered without session or legacy bootstrap', function (): void {
    $response = post(REPORT);
    expect($response->getStatusCode())->toBe(204)
        ->and($response->getContent())->toBe('')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(logged())->toBe(['CACTI CSP-REPORT: CSP violation: script-src blocked inline on https://example.test/'])
        ->and(defined('CACTI_VERSION'))->toBeFalse();
});

test('http content type fallback is honoured', function (): void {
    $request = Request::create('/csp-report', 'POST', server: ['HTTP_CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: REPORT);
    $request->server->remove('CONTENT_TYPE');
    expect($this->kernel->handle($request)->getStatusCode())->toBe(204);
});

test('each address logs thirty reports a minute and the reply hides the cap', function (): void {
    $address = address();
    for ($i = 0; $i < 31; $i++) {
        expect(post(REPORT, address: $address)->getStatusCode())->toBe(204);
    }
    expect(logged())->toHaveCount(30)
        ->and(post(REPORT, address: address())->getStatusCode())->toBe(204)
        ->and(logged())->toHaveCount(31);
});

test('an unavailable limiter drops the report instead of logging uncapped', function (): void {
    $limiter = $this->createStub(RateLimiterFactoryInterface::class);
    $limiter->method('create')->willThrowException(new \RuntimeException('storage unavailable'));
    $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: REPORT);

    $response = new CspReportController()($request, new ErrorLogCspViolationLog(), $limiter, counters());
    expect($response->getStatusCode())->toBe(204)
        ->and(logged())->toBe([]);

    $refused = $this->createStub(LimiterInterface::class);
    $refused->method('consume')->willThrowException(new \RuntimeException('lock unavailable'));
    $factory = $this->createStub(RateLimiterFactoryInterface::class);
    $factory->method('create')->willReturn($refused);
    expect(new CspReportController()($request, new ErrorLogCspViolationLog(), $factory, counters())->getStatusCode())->toBe(204)
        ->and(logged())->toBe([]);
});

test('the legacy url forwards to the route under a subdirectory', function (): void {
    foreach (['/csp_report.php', '/cacti/csp_report.php'] as $path) {
        $original = Request::create($path, 'POST', server: [
            'CONTENT_TYPE' => 'application/csp-report',
            'REMOTE_ADDR' => address(),
            'SCRIPT_NAME' => dirname($path) === '/' ? '/csp_report.php' : dirname($path) . '/csp_report.php',
            'SCRIPT_FILENAME' => dirname(__DIR__, 3) . '/csp_report.php',
        ], content: REPORT);
        $request = LegacyPageForwarder::request($original, dirname(__DIR__, 3), '/csp-report');
        expect($this->kernel->handle($request)->getStatusCode())->toBe(204, $path);
    }
    expect(logged())->toHaveCount(2);
});

test('the body is read no further than one byte past the limit', function (): void {
    $stream = fopen('php://temp', 'w+b');
    expect($stream)->toBeResource();
    fwrite($stream, str_repeat('a', 1048576));
    rewind($stream);
    $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: $stream);
    $limiter = $this->createStub(RateLimiterFactoryInterface::class);

    $response = new CspReportController()($request, new ErrorLogCspViolationLog(), $limiter, counters());
    expect($response->getContent())->toBe('Body exceeds size limit')
        ->and(ftell($stream))->toBe(16385);
    fclose($stream);
});

test('expired counters are swept as reports arrive', function (): void {
    $counters = new class implements PruneableInterface {
        public int $sweeps = 0;

        public function prune(): bool
        {
            ++$this->sweeps;

            return true;
        }
    };
    $limiter = $this->createStub(RateLimiterFactoryInterface::class);
    $limiter->method('create')->willThrowException(new \RuntimeException('not needed'));
    $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: REPORT);
    $controller = new CspReportController();
    // One report in twenty sweeps; 400 reports miss every sweep with probability 0.95^400.
    for ($i = 0; $i < 400; $i++) {
        $controller($request, new ErrorLogCspViolationLog(), $limiter, $counters);
    }
    expect($counters->sweeps)->toBeGreaterThan(0)
        ->toBeLessThan(400);
});

test('a failed counter sweep still gets the uniform reply', function (): void {
    $counters = new class implements PruneableInterface {
        public int $attempts = 0;

        public function prune(): bool
        {
            ++$this->attempts;
            throw new \RuntimeException('the counter directory is read-only');
        }
    };
    $limiter = $this->createStub(RateLimiterFactoryInterface::class);
    $limiter->method('create')->willThrowException(new \RuntimeException('not needed'));
    $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => address()], content: REPORT);
    $controller = new CspReportController();
    // One report in twenty sweeps; 400 reports miss every sweep with probability 0.95^400.
    for ($i = 0; $i < 400; $i++) {
        $response = $controller($request, new ErrorLogCspViolationLog(), $limiter, $counters);
        expect($response->getStatusCode())->toBe(204)
            ->and($response->getContent())->toBe('');
    }
    expect($counters->attempts)->toBeGreaterThan(0);
});

test('the shipped entry point forwards to the route', function (): void {
    $previous = [$_SERVER, $_GET, $_POST];
    $_SERVER = array_replace($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/csp_report.php', 'SCRIPT_NAME' => '/csp_report.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 3) . '/csp_report.php', 'APP_ENV' => 'test', 'APP_DEBUG' => '0']);
    $_GET = [];
    $_POST = [];
    ob_start();
    try {
        include dirname(__DIR__, 3) . '/csp_report.php';
        $body = ob_get_clean();
    } finally {
        [$_SERVER, $_GET, $_POST] = $previous;
    }

    expect($body)->toBe('')
        ->and(http_response_code())->toBe(405);
    // Only this form also clears the status line the script sent. PHP 8.5 warns when a later test sets a code over one.
    header('Content-Type: text/html', true, 200);
});

test('cookies do not make the locale subscriber read the database', function (): void {
    $database = $this->createMock(DatabaseConnection::class);
    $database->expects($this->never())->method('get');
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->expects($this->never())->method('values');
    $request = Request::create('/csp-report', 'POST', cookies: ['Cacti' => 'session', 'cacti_remembers' => 'token']);
    $request->attributes->set('_route', 'platform_csp_report');

    new LocaleSubscriber($this->createStub(LocalePreference::class), $database, $configuration)
        ->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    expect($request->attributes->has('_locale'))->toBeFalse();
});

function counters(): PruneableInterface
{
    return test()->createStub(PruneableInterface::class);
}

function post(string $body, string $type = 'application/csp-report', string $method = 'POST', ?string $address = null): Response
{
    return test()->kernel->handle(Request::create('/csp-report', $method, server: ['CONTENT_TYPE' => $type, 'REMOTE_ADDR' => $address ?? address()], content: $body));
}

/** A fresh documentation address, so the persistent test limiter never carries a count between runs. */
function address(): string
{
    return '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
}

/** @return list<string> */
function logged(): array
{
    clearstatcache(true, test()->log);
    $lines = (file(test()->log, FILE_IGNORE_NEW_LINES) ?: []);
    $reports = [];
    foreach ($lines as $line) {
        if (preg_match('/\] (CACTI CSP-REPORT: .*)\z/', $line, $match) === 1) {
            $reports[] = $match[1];
        }
    }

    return $reports;
}
