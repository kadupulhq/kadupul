<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\SymfonyClock;

use Kadupul\Telemetry\Application\Contract\Clock;
use Kadupul\Telemetry\Infrastructure\Clock\SymfonyClock;
use Symfony\Component\Clock\MockClock;

test('implements the module port', function (): void {
    expect(new SymfonyClock(new MockClock()))->toBeInstanceOf(Clock::class);
});

test('returns the instant the symfony clock reports', function (): void {
    $clock = new SymfonyClock(new MockClock('2026-10-23 12:34:56', 'UTC'));

    expect($clock->now()->format(\DATE_ATOM))->toBe('2026-10-23T12:34:56+00:00');
});

test('normalises another time zone to utc without moving the instant', function (): void {
    $clock = new SymfonyClock(new MockClock(new \DateTimeImmutable('2026-10-23 14:34:56', new \DateTimeZone('Europe/Stockholm'))));

    $now = $clock->now();

    expect($now->getTimezone()->getName())->toBe('UTC')
        ->and($now->format(\DATE_ATOM))->toBe('2026-10-23T12:34:56+00:00');
});

test('keeps microseconds', function (): void {
    $clock = new SymfonyClock(new MockClock('2026-10-23 12:34:56.123456', 'America/New_York'));

    expect($clock->now()->format('H:i:s.u'))->toBe('16:34:56.123456');
});

test('follows the symfony clock when it advances', function (): void {
    $mock = new MockClock('2026-10-23 12:34:56.000000', 'UTC');
    $clock = new SymfonyClock($mock);
    $before = $clock->now();

    $mock->sleep(1.5);

    expect($before->format('H:i:s.u'))->toBe('12:34:56.000000')
        ->and($clock->now()->format('H:i:s.u'))->toBe('12:34:57.500000');
});
