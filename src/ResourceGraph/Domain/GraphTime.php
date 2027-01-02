<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** Times on the wire are nanoseconds since the Unix epoch in UTC; zero means not set. */
final class GraphTime
{
    private const int NANOS = 1_000_000_000;

    /** RFC 3339 in UTC, with a fraction only when there is one, or null when not set. */
    public static function format(int $nanos): ?string
    {
        if ($nanos === 0) {
            return null;
        }
        $seconds = intdiv($nanos, self::NANOS);
        $fraction = $nanos % self::NANOS;
        if ($fraction < 0) {
            --$seconds;
            $fraction += self::NANOS;
        }
        $text = gmdate('Y-m-d\TH:i:s', $seconds);

        return $text . ($fraction === 0 ? '' : '.' . rtrim(sprintf('%09d', $fraction), '0')) . 'Z';
    }

    /** Nanoseconds for an RFC 3339 time after the epoch that fits the wire, or null when it is not one. */
    public static function parse(string $text): ?int
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?([Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/D', $text, $part) !== 1) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second] = array_map(intval(...), array_slice($part, 0, 7));
        // An offset can put the local date one year outside the UTC range checked below.
        if ($year < 1969 || $year > 2262 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $offset = 0;
        if (strtoupper($part[8]) !== 'Z') {
            $offset = ($part[8][0] === '-' ? -1 : 1) * ((int) substr($part[8], 1, 2) * 3600 + (int) substr($part[8], 4, 2) * 60);
        }
        $seconds = (int) gmmktime($hour, $minute, $second, $month, $day, $year) - $offset;
        $fraction = (int) str_pad($part[7], 9, '0');
        // The wire is a signed 64-bit count of nanoseconds. Compare before multiplying, which would overflow.
        $last = intdiv(PHP_INT_MAX, self::NANOS);
        if ($seconds < 0 || $seconds > $last || ($seconds === $last && $fraction > PHP_INT_MAX % self::NANOS)) {
            return null;
        }
        $nanos = $seconds * self::NANOS + $fraction;

        return $nanos > 0 ? $nanos : null;
    }

    private function __construct() {}
}
