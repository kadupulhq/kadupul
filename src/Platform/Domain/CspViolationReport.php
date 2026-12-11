<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Domain;

/**
 * A browser's Content Security Policy violation report, reduced to the one
 * log line an operator reads. Browsers send either the report-uri format
 * {"csp-report": {...}} or the Reporting API format {"type": ..., "body": {...}}.
 */
final readonly class CspViolationReport
{
    /** Large enough for any real report, small enough not to buffer an attacker's payload. */
    public const int MAX_BYTES = 16384;

    private const int MAX_FIELD_BYTES = 256;

    private function __construct(public bool $accepted, public string $reason, public string $summary) {}

    public static function parse(string $contentType, string $body, int $maxBytes = self::MAX_BYTES): self
    {
        $type = strtolower(trim($contentType));
        if (!str_starts_with($type, 'application/csp-report') && !str_starts_with($type, 'application/json')) {
            return self::rejected('Unsupported Content-Type');
        }
        if ($body === '') {
            return self::rejected('Empty body');
        }
        if (strlen($body) > $maxBytes) {
            return self::rejected('Body exceeds size limit');
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::rejected('Invalid JSON');
        }
        if (!is_array($decoded)) {
            return self::rejected('JSON root must be an object');
        }
        if (is_array($decoded['csp-report'] ?? null)) {
            $report = $decoded['csp-report'];
            [$directive, $blocked, $document] = ['violated-directive', 'blocked-uri', 'document-uri'];
        } elseif (is_array($decoded['body'] ?? null)) {
            $report = $decoded['body'];
            [$directive, $blocked, $document] = ['effectiveDirective', 'blockedURL', 'documentURL'];
        } else {
            return self::rejected('Missing csp-report or body field');
        }

        return new self(true, '', 'CSP violation: ' . self::field($report, $directive)
            . ' blocked ' . self::field($report, $blocked)
            . ' on ' . self::field($report, $document));
    }

    private static function rejected(string $reason): self
    {
        return new self(false, $reason, '');
    }

    /**
     * Control characters become spaces so a report cannot forge further log
     * lines, and the value is truncated to keep one line readable.
     *
     * @param array<array-key, mixed> $report
     */
    private static function field(array $report, string $name): string
    {
        $value = $report[$name] ?? '(unknown)';
        if (!is_string($value)) {
            return '(unknown)';
        }
        $value = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $value);

        return strlen($value) > self::MAX_FIELD_BYTES ? substr($value, 0, self::MAX_FIELD_BYTES - 3) . '...' : $value;
    }
}
