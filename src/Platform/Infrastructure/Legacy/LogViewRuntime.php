<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * The data half of clog_view_logfile(), called only by the isolated,
 * authenticated browser worker so the session-remembered filters, tail_file(),
 * the clog_exclude setting and the clog_regex_array plugin hook behave as
 * they did. Regular expressions run under a bounded match budget.
 */
final class LogViewRuntime
{
    /**
     * @param array<string, string> $request the validated filters, rfilter as plain text
     * @return array<string, mixed>
     */
    public function view(bool $administrator, array $request, bool $clear): array
    {
        if ($administrator ? !\is_realm_allowed(18) : !\is_realm_allowed(18) && !\is_realm_allowed(19)) {
            throw new \RuntimeException('Log access was revoked.');
        }
        require_once __DIR__ . '/../../../../lib/clog_webapi.php';

        $regexError = null;
        if (($request['rfilter'] ?? '') !== '') {
            $regexError = \regex_usable_error($request['rfilter']);
            if ($regexError !== null) {
                $request['rfilter'] = '';
            } else {
                // validate_store_request_vars() decodes base64, as layout.js sent it.
                $request['rfilter'] = base64_encode($request['rfilter']);
            }
        }
        if ($clear) {
            $request['clear'] = 'true';
        }
        $GLOBALS['_CACTI_REQUEST'] = [];
        $_POST = [];
        $_GET = $_REQUEST = $request;

        \validate_store_request_vars([
            'page' => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
            'tail_lines' => ['filter' => FILTER_VALIDATE_INT, 'default' => \read_config_option('num_rows_log'), 'pageset' => true],
            'message_type' => ['filter' => FILTER_VALIDATE_INT, 'default' => '-1', 'pageset' => true],
            'filename' => ['filter' => FILTER_CALLBACK, 'default' => \read_config_option('path_cactilog'), 'pageset' => true, 'options' => ['options' => 'sanitize_search_string']],
            'refresh' => ['filter' => FILTER_VALIDATE_INT, 'default' => \read_config_option('log_refresh_interval')],
            'reverse' => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
            'matches' => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
            'rfilter' => ['filter' => FILTER_VALIDATE_IS_REGEX, 'default' => '', 'pageset' => true],
        ], 'sess_clog');
        \set_request_var('page_referrer', 'view_logfile');
        \load_current_session_value('page_referrer', 'page_referrer', 'view_logfile');

        $logfile = basename(self::str(\get_nfilter_request_var('filename')));
        if (!\clog_validate_filename($logfile, $logpath, $logname, true)) {
            $logfile = self::str(\read_config_option('path_cactilog'));
        } else {
            $logfile = self::str($logpath) . '/' . self::str($logfile);
        }
        $page = self::num(\get_request_var('page'));
        $tailLines = self::num(\get_request_var('tail_lines'));
        $lines = $tailLines < 0 ? self::num(\read_config_option('max_display_rows')) : $tailLines;
        $total = 0;
        $exclude = $administrator ? '' : self::str(\read_config_option('clog_exclude', true));
        $limited = false;
        $rows = [];

        LogPatternBudget::within(function () use ($logfile, $lines, &$page, &$total, $exclude, &$limited, &$rows): void {
            $rawContents = \tail_file($logfile, $lines, \get_request_var('message_type'), \get_request_var('rfilter'), $page, $total, \get_request_var('matches'));
            $contents = is_array($rawContents) ? $rawContents : [];
            if (self::num(\get_request_var('reverse')) === 1) {
                $contents = array_reverse($contents);
            }
            if ($exclude !== '' && !LogPatternBudget::compiles($exclude)) {
                self::reportInvalidExclusion($exclude);
            }
            $regex = \clog_get_regex_array();
            $completePattern = is_array($regex) && (is_string($regex['complete'] ?? null) || is_array($regex['complete'] ?? null)) ? $regex['complete'] : null;
            if (is_array($completePattern)) {
                $completePattern = array_values(array_map(self::str(...), $completePattern));
            }
            $even = false;
            foreach ($contents as $item) {
                $escaped = \html_escape(self::str($item));
                // A line too long for the link patterns' budget stays unlinked.
                $html = $completePattern === null || !function_exists('clog_regex_parser')
                    ? $escaped
                    : (preg_replace_callback($completePattern, static fn(array $matches): string => self::str(\clog_regex_parser($matches)), $escaped) ?? $escaped);
                if ($exclude !== '') {
                    $excluded = LogPatternBudget::excluded($exclude, $html);
                    if ($excluded === null) {
                        // Withhold what the administrator's filter could not decide.
                        $limited = true;
                        continue;
                    }
                    if ($excluded) {
                        continue;
                    }
                }
                $class = match (true) {
                    str_contains($html, 'ERROR') || str_contains($html, 'FATAL') => 'clogError',
                    str_contains($html, 'WARN') => 'clogWarning',
                    str_contains($html, ' SQL ') => 'clogSQL',
                    str_contains($html, 'DEBUG') => 'clogDebug',
                    str_contains($html, 'STATS') => 'clogStats',
                    default => ($even = !$even) ? 'even' : 'odd',
                };
                $rows[] = [$class, $html];
            }
        });

        $logfiles = \clog_get_logfiles();

        return [
            'files' => is_array($logfiles) ? array_values(array_map(self::str(...), $logfiles)) : [],
            'rows' => $rows,
            'total' => $total,
            'lines_per_page' => $lines,
            'filters' => [
                'page' => self::num($page),
                'tail_lines' => $tailLines,
                'message_type' => self::num(\get_request_var('message_type')),
                'filename' => basename($logfile),
                'refresh' => self::num(\get_request_var('refresh')),
                'reverse' => self::num(\get_request_var('reverse')),
                'matches' => self::num(\get_request_var('matches')),
                'rfilter' => self::str(\get_request_var('rfilter')),
            ],
            'threshold' => \api_plugin_is_enabled('thold'),
            'scope' => $administrator ? 'admin' : ($exclude !== '' ? 'filtered' : 'unfiltered'),
            'regex_error' => $regexError,
            'limited' => $limited,
        ];
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function num(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Logs a pattern that does not compile at most once an hour, so each view
     * does not repeat the entry. validate_is_regex() also refused long or
     * semicolon patterns that compile; those are not reported.
     */
    private static function reportInvalidExclusion(string $pattern): void
    {
        $key = hash('sha256', $pattern);
        $last = \read_config_option('clog_exclude_invalid_reported', true);
        [$reported, $at] = array_pad(explode(':', is_string($last) ? $last : '', 2), 2, '0');
        if ($reported === $key && time() - (int) $at < 3600) {
            return;
        }
        \set_config_option('clog_exclude_invalid_reported', $key . ':' . time());
        \cacti_log('Kadupul Log Exclude Regex "' . $pattern . '" is Invalid.  Update your Exclude Regex to be valid!');
    }
}
