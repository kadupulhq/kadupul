<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/** Collects what trusted System Utilities plugins print, inside the browser worker only. */
final class UtilityFragments
{
    /** The most a single fragment may hold; the worker transport caps the whole reply at 8 MiB. */
    public const int LIMIT = 1048576;

    /** Runs $render and returns what it printed, leaving the caller's output buffers as they were. */
    public static function capture(\Closure $render): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $render();
            if (ob_get_level() <= $level) {
                throw new \RuntimeException('A utilities plugin closed its output boundary.');
            }
            while (ob_get_level() > $level + 1) {
                if (!ob_end_flush()) {
                    throw new \RuntimeException('Utilities plugin output could not be collected.');
                }
            }
            $output = (string) ob_get_contents();
            if (strlen($output) > self::LIMIT) {
                throw new \RuntimeException('Utilities plugin output exceeds its limit.');
            }

            return $output;
        } finally {
            while (ob_get_level() > $level) {
                if (!ob_end_clean()) {
                    break;
                }
            }
        }
    }

    /**
     * Runs the legacy CSRF form rewriter once over all fragments, as the
     * legacy page's output handler did over the whole page, so local POST
     * forms that span fragments get their token. Random boundaries mark the
     * fragments without parsing the plugin markup.
     *
     * @param array<string, string> $fragments
     * @param \Closure(string): string $rewrite csrf_ob_handler for the finished document
     * @return array<string, string>
     */
    public static function protect(array $fragments, \Closure $rewrite): array
    {
        $boundary = bin2hex(random_bytes(24));
        $mark = static fn(string $part, string $edge): string => '<!--' . $boundary . ':' . $part . ':' . $edge . '-->';
        $document = '<html><head></head><body>';
        foreach ($fragments as $part => $fragment) {
            $document .= $mark($part, 'start') . $fragment . $mark($part, 'end');
        }
        $document = $rewrite($document . '</body></html>');
        $result = [];
        foreach (array_keys($fragments) as $part) {
            $from = strpos($document, $mark($part, 'start'));
            $to = strpos($document, $mark($part, 'end'));
            if ($from === false || $to === false || $to < $from) {
                throw new \RuntimeException('Utilities CSRF rewriting could not be confirmed.');
            }
            $from += strlen($mark($part, 'start'));
            $result[$part] = substr($document, $from, $to - $from);
        }

        return $result;
    }
}
