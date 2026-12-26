<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Infrastructure\SymfonyClock;

use Kadupul\Alerting\Application\Port\Clock;
use Kadupul\Alerting\Infrastructure\Clock\SymfonyClock;
use Symfony\Component\Clock\MockClock;

test('returns the symfony instant in utc with microseconds', function (): void {
    $mock = new MockClock(new \DateTimeImmutable('2027-01-15 09:00:00.250000', new \DateTimeZone('Europe/Stockholm')));
    $clock = new SymfonyClock($mock);

    expect($clock)->toBeInstanceOf(Clock::class)
        ->and($clock->now()->format('Y-m-d\TH:i:s.uP'))->toBe('2027-01-15T08:00:00.250000+00:00')
        ->and($clock->now()->getTimestamp())->toBe(1_800_000_000);

    $mock->sleep(1.5);
    expect($clock->now()->format('H:i:s.u'))->toBe('08:00:01.750000');
});
