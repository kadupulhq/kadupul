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
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use PHPUnit\Framework\TestCase;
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

        $response = new CspReportController()($request, new ErrorLogCspViolationLog(), $limiter);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->logged());

        $refused = self::createStub(LimiterInterface::class);
        $refused->method('consume')->willThrowException(new \RuntimeException('lock unavailable'));
        $factory = self::createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($refused);
        self::assertSame(204, new CspReportController()($request, new ErrorLogCspViolationLog(), $factory)->getStatusCode());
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
