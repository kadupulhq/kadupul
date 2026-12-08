<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * The match budget for the log viewer's regular expressions: the viewer's
 * search pattern, which tail_file() applies to every line of the file, and
 * the administrator's exclusion pattern. A pattern that exceeds the budget
 * fails that one test instead of holding the worker.
 */
final class LogPatternBudget
{
    // validate_is_regex() compiles patterns under the same limits. PCRE2's JIT
    // honours the match limit too; pcre.jit exists only where PHP has a JIT.
    private const array LIMITS = ['pcre.backtrack_limit' => '10000', 'pcre.recursion_limit' => '100', 'pcre.jit' => '0'];

    /**
     * Runs $work with the budget applied to every preg_* call, then restores
     * the previous settings.
     *
     * @template T
     * @param callable(): T $work
     * @param array<string, string> $limits the settings to apply; the budget unless a test names others
     * @return T
     */
    public static function within(callable $work, array $limits = self::LIMITS): mixed
    {
        $previous = [];
        try {
            foreach ($limits as $name => $value) {
                $old = ini_set($name, $value);
                // pcre.jit is absent where PHP has no JIT; every other setting must apply.
                if ($old === false && ($name !== 'pcre.jit' || ini_get($name) !== false)) {
                    throw new \RuntimeException('The log pattern budget could not be applied.');
                }
                if ($old !== false) {
                    $previous[$name] = $old;
                }
            }

            return $work();
        } finally {
            foreach ($previous as $name => $value) {
                ini_set($name, $value);
            }
        }
    }

    /**
     * Tests a line against the administrator's exclusion pattern. clog.php
     * applied a pattern validate_is_regex() refused too, so this does; a
     * pattern that fails to compile or exceeds the budget returns null, and
     * the caller withholds the line rather than show what it was meant to hide.
     */
    /** Whether the exclusion pattern compiles; a budget overrun is not a compile failure. */
    public static function compiles(string $pattern): bool
    {
        return self::excluded($pattern, '') !== null;
    }

    public static function excluded(string $pattern, string $line): ?bool
    {
        $pattern = ltrim($pattern);
        if ($pattern === '' || ctype_alnum($pattern[0]) || $pattern[0] === '\\') {
            return null;
        }
        set_error_handler(static fn(int $severity, string $message): bool => str_starts_with($message, 'preg_match():'));
        try {
            $matched = preg_match($pattern[0] . '(*NO_JIT)(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)' . substr($pattern, 1), $line);
        } finally {
            restore_error_handler();
        }

        return $matched === false ? null : $matched === 1;
    }
}
