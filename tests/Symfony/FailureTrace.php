<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

/**
 * The trace of a failure up to the test that caused it. The frames above hold the
 * test runner with every loaded test, and printing those can use all the memory
 * of the machine.
 */
final class FailureTrace
{
    /** @return non-empty-list<array<string, mixed>> */
    public static function belowTheRunner(\Throwable $failure): array
    {
        $frames = [];
        foreach ($failure->getTrace() as $frame) {
            if (str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                break;
            }
            $frames[] = $frame;
        }

        return $frames !== [] ? $frames : throw new \LogicException('The failure was not thrown below a test.');
    }
}
