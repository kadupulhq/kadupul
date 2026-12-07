<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Domain\CspViolationReport;
use Kadupul\Platform\Infrastructure\Csp\ErrorLogCspViolationLog;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Browsers post CSP violation reports here without credentials, so the route
 * is anonymous and reads no session, setting or database row. Every method is
 * routed so a non-POST request gets the same empty 405 as before rather than
 * an error page.
 */
final readonly class CspReportController
{
    #[Route('/csp-report', name: 'platform_csp_report')]
    public function __invoke(
        Request $request,
        ErrorLogCspViolationLog $log,
        #[Autowire(service: 'limiter.csp_report')]
        RateLimiterFactoryInterface $limiter,
        #[Autowire(service: 'cache.csp_report_rate_limiter')]
        PruneableInterface $counters,
    ): Response {
        // Methods are case-sensitive; only an exact POST was ever accepted.
        if ($request->server->get('REQUEST_METHOD') !== 'POST') {
            return new Response('', 405, ['Allow' => 'POST', 'Cache-Control' => 'no-store']);
        }
        $report = CspViolationReport::parse(
            self::serverString($request, 'CONTENT_TYPE') ?? self::serverString($request, 'HTTP_CONTENT_TYPE') ?? '',
            self::body($request),
        );
        if (!$report->accepted) {
            // Plain text: the reason is read by tooling, never rendered in a page.
            return new Response($report->reason, 400, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }
        // The reply is the same whether or not the report was logged, so a
        // client cannot probe the cap. The limiter keys on the peer address
        // the web server saw, not a forwarded header the client controls.
        if (self::admitted($limiter, self::serverString($request, 'REMOTE_ADDR') ?? 'unknown')) {
            $log->record($report->summary);
        }
        // Each address leaves a counter file that the filesystem pool removes
        // only when the same key is read again, so one report in twenty sweeps
        // expired counters, as the bucket directory sweep did before.
        if (random_int(1, 20) === 1) {
            try {
                $counters->prune();
            } catch (\Throwable) {
                // A failed sweep must not change the uniform 204.
            }
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /**
     * Read one byte past the limit, so an oversized body is rejected rather
     * than truncated into a valid one, and never buffer more than that.
     */
    private static function body(Request $request): string
    {
        $input = $request->getContent(true);
        $body = '';
        while (!feof($input) && strlen($body) <= CspViolationReport::MAX_BYTES) {
            $chunk = fread($input, min(8192, CspViolationReport::MAX_BYTES + 1 - strlen($body)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }

        return $body;
    }

    private static function serverString(Request $request, string $name): ?string
    {
        $value = $request->server->get($name);

        return is_string($value) ? $value : null;
    }

    /** An unavailable limiter drops the report rather than logging it uncapped. */
    private static function admitted(RateLimiterFactoryInterface $limiter, string $address): bool
    {
        try {
            return $limiter->create(hash('sha256', $address))->consume()->isAccepted();
        } catch (\Throwable) {
            return false;
        }
    }
}
