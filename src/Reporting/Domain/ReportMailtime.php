<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Domain;

/**
 * The next-send rule of reports_form_save(): an unreadable time means now,
 * and a time already past (allowing one polling interval) moves to the same
 * time tomorrow, or to that clock time tomorrow when it is further back.
 */
final readonly class ReportMailtime
{
    public function __construct(public int $timestamp, public bool $movedToTomorrow) {}

    public static function resolve(string $input, int $now, int $pollerInterval): self
    {
        $timestamp = strtotime($input, $now);
        if ($timestamp === false) {
            return new self($now, false);
        }
        if ($timestamp + $pollerInterval >= $now) {
            return new self($timestamp, false);
        }
        $timestamp += 86400;
        if ($timestamp + $pollerInterval < $now) {
            $timestamp = strtotime('12:00am', $now) + 86400
                + (int) date('H', $timestamp) * 3600 + (int) date('i', $timestamp) * 60 + (int) date('s', $timestamp);
        }
        return new self($timestamp, true);
    }
}
