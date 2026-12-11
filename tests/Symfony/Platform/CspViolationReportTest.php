<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Platform\Domain\CspViolationReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CspViolationReportTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function rejected(): iterable
    {
        yield 'wrong content type' => ['text/plain', '{"csp-report":{}}', 'Unsupported Content-Type'];
        yield 'missing content type' => ['', '{"csp-report":{}}', 'Unsupported Content-Type'];
        yield 'empty body' => ['application/csp-report', '', 'Empty body'];
        yield 'one byte over the limit' => ['application/csp-report', str_repeat('a', CspViolationReport::MAX_BYTES + 1), 'Body exceeds size limit'];
        yield 'malformed JSON' => ['application/csp-report', 'not json{', 'Invalid JSON'];
        yield 'scalar root' => ['application/json', '"report"', 'JSON root must be an object'];
        yield 'null root' => ['application/json', 'null', 'JSON root must be an object'];
        yield 'no report field' => ['application/json', '{"type":"csp-violation"}', 'Missing csp-report or body field'];
        yield 'report field not an object' => ['application/csp-report', '{"csp-report":"x"}', 'Missing csp-report or body field'];
    }

    #[DataProvider('rejected')]
    public function testRejectsWithTheLegacyReason(string $type, string $body, string $reason): void
    {
        $report = CspViolationReport::parse($type, $body);
        self::assertFalse($report->accepted);
        self::assertSame($reason, $report->reason);
        self::assertSame('', $report->summary);
    }

    public function testSummarisesTheReportUriFormat(): void
    {
        $report = CspViolationReport::parse(' Application/CSP-Report; charset=utf-8', '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://x/y"}}');
        self::assertTrue($report->accepted);
        self::assertSame('CSP violation: script-src blocked inline on https://x/y', $report->summary);
    }

    public function testSummarisesTheReportingApiFormat(): void
    {
        $report = CspViolationReport::parse('application/json', '{"type":"csp-violation","body":{"effectiveDirective":"img-src","blockedURL":"https://evil.example/x","documentURL":"https://app.example/page"}}');
        self::assertSame('CSP violation: img-src blocked https://evil.example/x on https://app.example/page', $report->summary);
    }

    public function testMissingAndNonTextFieldsAreUnknown(): void
    {
        $report = CspViolationReport::parse('application/csp-report', '{"csp-report":{"violated-directive":["x"],"blocked-uri":null}}');
        self::assertSame('CSP violation: (unknown) blocked (unknown) on (unknown)', $report->summary);
    }

    public function testControlCharactersCannotForgeLogLinesAndLongFieldsAreTruncated(): void
    {
        $long = str_repeat('b', 300);
        $report = CspViolationReport::parse('application/csp-report', json_encode(['csp-report' => [
            'violated-directive' => "script-src\r\nFAKE: line\x00\x7f",
            'blocked-uri' => $long,
            'document-uri' => 'https://x/',
        ]], JSON_THROW_ON_ERROR));
        self::assertSame('CSP violation: script-src  FAKE: line   blocked ' . str_repeat('b', 253) . '... on https://x/', $report->summary);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $report->summary);
    }

    public function testAcceptsABodyExactlyAtTheLimit(): void
    {
        $prefix = '{"csp-report":{"violated-directive":"';
        $suffix = '"}}';
        $body = $prefix . str_repeat('d', CspViolationReport::MAX_BYTES - strlen($prefix) - strlen($suffix)) . $suffix;
        self::assertSame(CspViolationReport::MAX_BYTES, strlen($body));
        self::assertTrue(CspViolationReport::parse('application/csp-report', $body)->accepted);
    }
}
