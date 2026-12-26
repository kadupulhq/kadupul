<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\CspViolationReport;

use Kadupul\Platform\Domain\CspViolationReport;

dataset('rejected', function (): iterable {
    yield 'wrong content type' => ['text/plain', '{"csp-report":{}}', 'Unsupported Content-Type'];
    yield 'missing content type' => ['', '{"csp-report":{}}', 'Unsupported Content-Type'];
    yield 'empty body' => ['application/csp-report', '', 'Empty body'];
    yield 'one byte over the limit' => ['application/csp-report', str_repeat('a', CspViolationReport::MAX_BYTES + 1), 'Body exceeds size limit'];
    yield 'malformed JSON' => ['application/csp-report', 'not json{', 'Invalid JSON'];
    yield 'scalar root' => ['application/json', '"report"', 'JSON root must be an object'];
    yield 'null root' => ['application/json', 'null', 'JSON root must be an object'];
    yield 'no report field' => ['application/json', '{"type":"csp-violation"}', 'Missing csp-report or body field'];
    yield 'report field not an object' => ['application/csp-report', '{"csp-report":"x"}', 'Missing csp-report or body field'];
});

test('rejects with the legacy reason', function (string $type, string $body, string $reason): void {
    $report = CspViolationReport::parse($type, $body);
    expect($report->accepted)->toBeFalse()
        ->and($report->reason)->toBe($reason)
        ->and($report->summary)->toBe('');
})->with('rejected');

test('summarises the report uri format', function (): void {
    $report = CspViolationReport::parse(' Application/CSP-Report; charset=utf-8', '{"csp-report":{"violated-directive":"script-src","blocked-uri":"inline","document-uri":"https://x/y"}}');
    expect($report->accepted)->toBeTrue()
        ->and($report->summary)->toBe('CSP violation: script-src blocked inline on https://x/y');
});

test('summarises the reporting api format', function (): void {
    $report = CspViolationReport::parse('application/json', '{"type":"csp-violation","body":{"effectiveDirective":"img-src","blockedURL":"https://evil.example/x","documentURL":"https://app.example/page"}}');
    expect($report->summary)->toBe('CSP violation: img-src blocked https://evil.example/x on https://app.example/page');
});

test('missing and non text fields are unknown', function (): void {
    $report = CspViolationReport::parse('application/csp-report', '{"csp-report":{"violated-directive":["x"],"blocked-uri":null}}');
    expect($report->summary)->toBe('CSP violation: (unknown) blocked (unknown) on (unknown)');
});

test('control characters cannot forge log lines and long fields are truncated', function (): void {
    $long = str_repeat('b', 300);
    $report = CspViolationReport::parse('application/csp-report', json_encode(['csp-report' => [
        'violated-directive' => "script-src\r\nFAKE: line\x00\x7f",
        'blocked-uri' => $long,
        'document-uri' => 'https://x/',
    ]], JSON_THROW_ON_ERROR));
    expect($report->summary)->toBe('CSP violation: script-src  FAKE: line   blocked ' . str_repeat('b', 253) . '... on https://x/')
        ->not->toMatch('/[\x00-\x1f\x7f]/');
});

test('accepts a body exactly at the limit', function (): void {
    $prefix = '{"csp-report":{"violated-directive":"';
    $suffix = '"}}';
    $body = $prefix . str_repeat('d', CspViolationReport::MAX_BYTES - strlen($prefix) - strlen($suffix)) . $suffix;
    expect(strlen($body))->toBe(CspViolationReport::MAX_BYTES)
        ->and(CspViolationReport::parse('application/csp-report', $body)->accepted)->toBeTrue();
});
