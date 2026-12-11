<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Reporting\Domain\ReportMailtime;
use PHPUnit\Framework\TestCase;

/** The next-send rule reports_form_save() applied, at a fixed clock in UTC. */
final class ReportMailtimeTest extends TestCase
{
    /** 2026-12-07 12:00:00 UTC */
    private const int NOW = 1796644800;

    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testAnUnreadableTimeMeansNow(): void
    {
        self::assertEquals(new ReportMailtime(self::NOW, false), ReportMailtime::resolve('not a time', self::NOW, 300));
    }

    public function testATimeWithinOnePollingIntervalIsKept(): void
    {
        // 11:55 plus a five-minute interval reaches now, so it is not yet past.
        self::assertEquals(new ReportMailtime(1796644500, false), ReportMailtime::resolve('2026-12-07 11:55', self::NOW, 300));
        self::assertEquals(new ReportMailtime(1796727600, false), ReportMailtime::resolve('2026-12-08 11:00', self::NOW, 300));
    }

    public function testATimePastTodayMovesToTheSameTimeTomorrow(): void
    {
        self::assertEquals(new ReportMailtime(1796727600, true), ReportMailtime::resolve('2026-12-07 11:00', self::NOW, 300));
        // A minute outside the interval is already past.
        self::assertEquals(new ReportMailtime(1796644500 + 86400 - 60, true), ReportMailtime::resolve('2026-12-07 11:54', self::NOW, 300));
    }

    public function testAnOlderTimeKeepsOnlyItsClockTimeTomorrow(): void
    {
        self::assertEquals(new ReportMailtime(1796722215, true), ReportMailtime::resolve('2026-11-01 09:30:15', self::NOW, 300));
        self::assertEquals(new ReportMailtime(1796722215, true), ReportMailtime::resolve('2001-01-01 09:30:15', self::NOW, 60));
    }
}
