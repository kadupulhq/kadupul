<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportMailtime;

use Kadupul\Reporting\Domain\ReportMailtime;

// The next-send rule reports_form_save() applied, at a fixed clock in UTC.

/** 2026-12-07 12:00:00 UTC */
const NOW = 1796644800;

beforeEach(function (): void {
    $this->timezone = date_default_timezone_get();
    date_default_timezone_set('UTC');
});

afterEach(function (): void {
    date_default_timezone_set($this->timezone);
});

test('an unreadable time means now', function (): void {
    expect(ReportMailtime::resolve('not a time', NOW, 300))->toEqual(new ReportMailtime(NOW, false));
});

test('a time within one polling interval is kept', function (): void {
    // 11:55 plus a five-minute interval reaches now, so it is not yet past.
    expect(ReportMailtime::resolve('2026-12-07 11:55', NOW, 300))->toEqual(new ReportMailtime(1796644500, false))
        ->and(ReportMailtime::resolve('2026-12-08 11:00', NOW, 300))->toEqual(new ReportMailtime(1796727600, false));
});

test('a time past today moves to the same time tomorrow', function (): void {
    expect(ReportMailtime::resolve('2026-12-07 11:00', NOW, 300))->toEqual(new ReportMailtime(1796727600, true));
    // A minute outside the interval is already past.
    expect(ReportMailtime::resolve('2026-12-07 11:54', NOW, 300))->toEqual(new ReportMailtime(1796644500 + 86400 - 60, true));
});

test('an older time keeps only its clock time tomorrow', function (): void {
    expect(ReportMailtime::resolve('2026-11-01 09:30:15', NOW, 300))->toEqual(new ReportMailtime(1796722215, true))
        ->and(ReportMailtime::resolve('2001-01-01 09:30:15', NOW, 60))->toEqual(new ReportMailtime(1796722215, true));
});
