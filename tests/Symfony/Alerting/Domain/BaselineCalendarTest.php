<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Domain\BaselineCalendar;

use Kadupul\Alerting\Domain\Rule\BaselineCalendar;
use Kadupul\Alerting\Domain\Rule\BaselineRule;

function at(string $local, string $zone): int
{
    return (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
}

test('the same hour of the week is the same wall clock hour across a daylight saving change', function (): void {
    $zone = 'America/New_York';
    $calendar = new BaselineCalendar(new \DateTimeZone($zone));
    // Clocks went forward at 02:00 on Sunday 8 March 2026.
    $before = at('2026-03-02 09:30:00', $zone); // Monday, EST (UTC-5)
    $after = at('2026-03-09 09:10:00', $zone);  // Monday, EDT (UTC-4)

    // Only 167 real hours apart, yet the same hour of the week.
    expect($after - $before)->toBe(167 * 3600 - 20 * 60)
        ->and($calendar->wallHour($after) - 168)->toBe($calendar->wallHour($before))
        ->and($calendar->priorWeeks($calendar->wallHour($after))[0])->toBe($calendar->wallHour($before))
        ->and($calendar->hourOfWeek($after))->toBe(9, 'Monday 09:00 is hour 9 of the week.')
        ->and($calendar->hourOfWeek($after))->toBe($calendar->hourOfWeek($before));

    // In UTC the two are different hours of the week: UTC would mix 09:00 and 10:00 local.
    $utc = new BaselineCalendar(new \DateTimeZone('UTC'));
    expect($utc->hourOfWeek($after))->not->toBe($utc->hourOfWeek($before));
});

test('the skipped and repeated hours of a daylight saving change', function (): void {
    $zone = 'America/New_York';
    $calendar = new BaselineCalendar(new \DateTimeZone($zone));

    // Spring forward: 01:59 EST is followed by 03:00 EDT, so wall hour 02 has no instant.
    $lastEst = at('2026-03-08 01:59:00', $zone);
    expect($calendar->wallHour($lastEst + 60))->toBe($calendar->wallHour($lastEst) + 2);

    // Fall back on 1 November 2026: both 01:xx hours are the same wall-clock hour and share one bucket.
    $firstOne = at('2026-11-01 01:30:00 EDT', $zone);
    $secondOne = $firstOne + 3600;
    expect((new \DateTimeImmutable('@' . $secondOne))->setTimezone(new \DateTimeZone($zone))->format('H:i T'))->toBe('01:30 EST')
        ->and($calendar->wallHour($secondOne))->toBe($calendar->wallHour($firstOne));
});

test('hour of week starts on monday', function (): void {
    $calendar = new BaselineCalendar(new \DateTimeZone('Europe/Berlin'));

    expect($calendar->hourOfWeek(at('2026-11-09 00:15:00', 'Europe/Berlin')))->toBe(0)
        ->and($calendar->hourOfWeek(at('2026-11-15 23:59:59', 'Europe/Berlin')))->toBe(167)
        ->and($calendar->hourOfWeek(at('2026-11-12 14:00:00', 'Europe/Berlin')))->toBe(24 * 3 + 14)
        ->and($calendar->timeZone->getName())->toBe('Europe/Berlin');
});

test('prior weeks are the history kept newest first', function (): void {
    $calendar = new BaselineCalendar(new \DateTimeZone('UTC'));

    $weeks = $calendar->priorWeeks(10_000);
    expect($weeks)->toHaveCount(BaselineRule::HISTORY_WEEKS)
        ->and(BaselineRule::HISTORY_WEEKS)->toBe(8)
        ->and($weeks)->toBe([9832, 9664, 9496, 9328, 9160, 8992, 8824, 8656])
        ->and($calendar->oldestKept(10_000))->toBe(10_000 - 168 * 8);
});
