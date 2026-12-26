<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

/**
 * Prints the trace of a failure with its arguments, for a test that looks for a
 * secret in it. Only the frames below the test are printed: those above hold the
 * test runner with every test and event of the run, and that text can take all
 * the memory of the machine.
 */
final class FailureTrace
{
    public static function printed(\Throwable $failure): string
    {
        $frames = [];
        foreach ($failure->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (str_starts_with($class, 'PHPUnit\\') || str_starts_with($class, 'Pest\\') || str_starts_with($class, 'P\\')) {
                break;
            }
            $frames[] = $frame;
        }
        if ($frames === []) {
            throw new \LogicException('The failure was not thrown below a test.');
        }
        // A failure that wraps another one was given it as an argument, and PHP would print that one's whole trace.
        array_walk_recursive($frames, static function (mixed &$argument): void {
            if ($argument instanceof \Throwable) {
                $argument = $argument::class . ': ' . $argument->getMessage() . "\n" . self::printed($argument);
            }
        });
        $text = print_r($frames, true);
        if (preg_match('/PHPUnit\\\\(?:Event|TextUI|TestRunner|Framework\\\\TestSuite)\\\\/', $text) === 1) {
            throw new \LogicException('An argument in the trace holds the test runner.');
        }

        return $text;
    }
}
