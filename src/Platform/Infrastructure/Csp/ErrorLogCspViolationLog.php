<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Csp;

/**
 * Writes a violation to PHP's error log with the prefix operators already
 * search for. The report endpoint never touches the Kadupul database, so a
 * report still lands somewhere readable before installation or while the
 * database is down.
 */
final readonly class ErrorLogCspViolationLog
{
    public function record(string $summary): void
    {
        // CspViolationReport has already replaced control characters in every field.
        error_log('CACTI CSP-REPORT: ' . $summary);
    }
}
