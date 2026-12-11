<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Csp\ErrorLogCspViolationLog;
use Kadupul\Platform\Infrastructure\Symfony\Controller\CspReportController;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Kadupul\Platform\Infrastructure\Symfony\LocaleSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** The CSP report sink through the kernel: anonymous, bounded, rate limited and silent about its cap. */
final class CspReportRouteTest extends TestCase
{
    private const string REPORT = '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://example.test/"}}';

    private Kernel $kernel;
    private string $log;
    private string|false $previousLog;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->log = tempnam(sys_get_temp_dir(), 'kadupul-csp-log');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        $this->kernel->shutdown();
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testOnlyPostIsAcceptedAndOtherMethodsGetAnEmpty405(): void
    {
        foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
            $response = $this->post(self::REPORT, method: $method);
            self::assertSame(405, $response->getStatusCode(), $method);
            self::assertSame('POST', $response->headers->get('Allow'));
            self::assertSame('', $response->getContent());
        }
        // Request::create() upper-cases the method; a web server passes it through as sent.
        $lowercase = new Request(server: ['REQUEST_METHOD' => 'post', 'REQUEST_URI' => '/csp-report', 'CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: self::REPORT);
        self::assertSame(405, $this->kernel->handle($lowercase)->getStatusCode());
        self::assertSame([], $this->logged());
    }

    public function testRejectsInvalidReportsWithPlainTextReasonsAndLogsNothing(): void
    {
        $response = $this->post(self::REPORT, 'text/html');
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Unsupported Content-Type', $response->getContent());
        self::assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));

        self::assertSame('Empty body', $this->post('')->getContent());
        self::assertSame('Body exceeds size limit', $this->post(str_repeat(' ', 16385) . self::REPORT)->getContent());
        self::assertSame('Invalid JSON', $this->post('{')->getContent());
        self::assertSame([], $this->logged());
    }

    public function testAcceptedReportIsLoggedAndAnsweredWithoutSessionOrLegacyBootstrap(): void
    {
        $response = $this->post(self::REPORT);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame([], $response->headers->getCookies());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['CACTI CSP-REPORT: CSP violation: script-src blocked inline on https://example.test/'], $this->logged());
        self::assertFalse(defined('CACTI_VERSION'));
    }

    public function testHttpContentTypeFallbackIsHonoured(): void
    {
        $request = Request::create('/csp-report', 'POST', server: ['HTTP_CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: self::REPORT);
        $request->server->remove('CONTENT_TYPE');
        self::assertSame(204, $this->kernel->handle($request)->getStatusCode());
    }

    public function testEachAddressLogsThirtyReportsAMinuteAndTheReplyHidesTheCap(): void
    {
        $address = self::address();
        for ($i = 0; $i < 31; $i++) {
            self::assertSame(204, $this->post(self::REPORT, address: $address)->getStatusCode());
        }
        self::assertCount(30, $this->logged());
        self::assertSame(204, $this->post(self::REPORT, address: self::address())->getStatusCode());
        self::assertCount(31, $this->logged());
    }

    public function testAnUnavailableLimiterDropsTheReportInsteadOfLoggingUncapped(): void
    {
        $limiter = self::createStub(RateLimiterFactoryInterface::class);
        $limiter->method('create')->willThrowException(new \RuntimeException('storage unavailable'));
        $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: self::REPORT);

        $response = new CspReportController()($request, new ErrorLogCspViolationLog(), $limiter, self::counters());
        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->logged());

        $refused = self::createStub(LimiterInterface::class);
        $refused->method('consume')->willThrowException(new \RuntimeException('lock unavailable'));
        $factory = self::createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($refused);
        self::assertSame(204, new CspReportController()($request, new ErrorLogCspViolationLog(), $factory, self::counters())->getStatusCode());
        self::assertSame([], $this->logged());
    }

    public function testTheLegacyUrlForwardsToTheRouteUnderASubdirectory(): void
    {
        foreach (['/csp_report.php', '/cacti/csp_report.php'] as $path) {
            $original = Request::create($path, 'POST', server: [
                'CONTENT_TYPE' => 'application/csp-report',
                'REMOTE_ADDR' => self::address(),
                'SCRIPT_NAME' => dirname($path) === '/' ? '/csp_report.php' : dirname($path) . '/csp_report.php',
                'SCRIPT_FILENAME' => dirname(__DIR__, 3) . '/csp_report.php',
            ], content: self::REPORT);
            $request = LegacyPageForwarder::request($original, dirname(__DIR__, 3), '/csp-report');
            self::assertSame(204, $this->kernel->handle($request)->getStatusCode(), $path);
        }
        self::assertCount(2, $this->logged());
    }

    public function testTheBodyIsReadNoFurtherThanOneBytePastTheLimit(): void
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('a', 1048576));
        rewind($stream);
        $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: $stream);
        $limiter = self::createStub(RateLimiterFactoryInterface::class);

        $response = new CspReportController()($request, new ErrorLogCspViolationLog(), $limiter, self::counters());
        self::assertSame('Body exceeds size limit', $response->getContent());
        self::assertSame(16385, ftell($stream));
        fclose($stream);
    }

    public function testExpiredCountersAreSweptAsReportsArrive(): void
    {
        $counters = new class implements PruneableInterface {
            public int $sweeps = 0;

            public function prune(): bool
            {
                ++$this->sweeps;

                return true;
            }
        };
        $limiter = self::createStub(RateLimiterFactoryInterface::class);
        $limiter->method('create')->willThrowException(new \RuntimeException('not needed'));
        $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: self::REPORT);
        $controller = new CspReportController();
        // One report in twenty sweeps; 400 reports miss every sweep with probability 0.95^400.
        for ($i = 0; $i < 400; $i++) {
            $controller($request, new ErrorLogCspViolationLog(), $limiter, $counters);
        }
        self::assertGreaterThan(0, $counters->sweeps);
        self::assertLessThan(400, $counters->sweeps);
    }

    public function testAFailedCounterSweepStillGetsTheUniformReply(): void
    {
        $counters = new class implements PruneableInterface {
            public int $attempts = 0;

            public function prune(): bool
            {
                ++$this->attempts;
                throw new \RuntimeException('the counter directory is read-only');
            }
        };
        $limiter = self::createStub(RateLimiterFactoryInterface::class);
        $limiter->method('create')->willThrowException(new \RuntimeException('not needed'));
        $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report', 'REMOTE_ADDR' => self::address()], content: self::REPORT);
        $controller = new CspReportController();
        // One report in twenty sweeps; 400 reports miss every sweep with probability 0.95^400.
        for ($i = 0; $i < 400; $i++) {
            $response = $controller($request, new ErrorLogCspViolationLog(), $limiter, $counters);
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('', $response->getContent());
        }
        self::assertGreaterThan(0, $counters->attempts);
    }

    public function testTheShippedEntryPointForwardsToTheRoute(): void
    {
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

        self::assertSame('', $body);
        self::assertSame(405, http_response_code());
        http_response_code(200);
    }

    public function testCookiesDoNotMakeTheLocaleSubscriberReadTheDatabase(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects(self::never())->method('get');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->expects(self::never())->method('values');
        $request = Request::create('/csp-report', 'POST', cookies: ['Cacti' => 'session', 'cacti_remembers' => 'token']);
        $request->attributes->set('_route', 'platform_csp_report');

        new LocaleSubscriber(self::createStub(LocalePreference::class), $database, $configuration)
            ->onRequest(new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($request->attributes->has('_locale'));
    }

    private static function counters(): PruneableInterface
    {
        return self::createStub(PruneableInterface::class);
    }

    private function post(string $body, string $type = 'application/csp-report', string $method = 'POST', ?string $address = null): Response
    {
        return $this->kernel->handle(Request::create('/csp-report', $method, server: ['CONTENT_TYPE' => $type, 'REMOTE_ADDR' => $address ?? self::address()], content: $body));
    }

    /** A fresh documentation address, so the persistent test limiter never carries a count between runs. */
    private static function address(): string
    {
        return '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
    }

    /** @return list<string> */
    private function logged(): array
    {
        clearstatcache(true, $this->log);
        $lines = (file($this->log, FILE_IGNORE_NEW_LINES) ?: []);
        $reports = [];
        foreach ($lines as $line) {
            if (preg_match('/\] (CACTI CSP-REPORT: .*)\z/', $line, $match) === 1) {
                $reports[] = $match[1];
            }
        }

        return $reports;
    }
}
