<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\DataInput\Domain;

/** Builds data input command lines; also loaded before Composer by lib/functions.php. */
final class InputStringSubstitution
{
    /**
     * Replaces the <field> tokens of a data input command template in one pass
     * over the original template.
     *
     * Substituted values are never rescanned, so a field value that contains another
     * field's <token> cannot splice that field's escaped value into a new position.
     *
     * Field values arrive already wrapped in their own shell quotes by
     * cacti_escapeshellarg(). Placed inside a quote the template opened, those quotes
     * stop protecting the value: inside "..." the shell would still expand $(...) and
     * backticks from the value. The scanner therefore tracks the template's quoting.
     * A value the template wraps exactly ("<arg>" or '<arg>') replaces the pair, and a
     * value embedded anywhere else in a quoted word has the template's quote closed
     * before it and reopened after it. $(...) and backticks start a nested context
     * with fresh quoting, as the shell parses them.
     *
     * Values without their own quotes are the trusted path_* settings, which callers
     * do not escape. They are inserted as they are so a quoted "<path_php_binary>"
     * keeps its quotes and <path_cacti>/scripts/x.php stays one bare word for the
     * script server.
     *
     * Newlines, a # that starts a word, and << at the top level, any backslash
     * inside $(...), backticks or ${...}, and grouping, case patterns, comments,
     * redirections and here-documents inside a command substitution need more
     * grammar than this scanner models, so such a template yields an empty
     * string rather than a command that might expose a field to the outer quote.
     * The same applies to a field inside backticks, which the shell ends at the
     * next backtick, to a field inside ${...}, whose word has its own quoting
     * rules, and to bash's $'...' and $"..." quoting, where a backslash can escape
     * the closing quote.
     * A field directly after an unescaped $ is rejected for the same reason: the
     * value's opening quote would turn it into $'...'.
     *
     * Ported from Cacti 1.2.x (GHSA-5v3j-wcrr-jxjg, Cacti PR #8238 and #8359).
     *
     * @param string                   $template       the data input method's input string
     * @param array<int|string, mixed> $escaped_values field name => escaped value, plus raw path_* values
     *
     * @return string the command line, with tokens that have no value or an empty value removed
     */
    public static function substitute(string $template, array $escaped_values): string
    {
        // Remove the tokens that contribute no text first, so the scan below sees
        // the characters the shell will actually see next to each value. Removing
        // one can join its neighbours into another token, so repeat until stable.
        do {
            $previous = $template;
            $template = (string) preg_replace_callback(
                '/<([A-Za-z0-9_]+)>/',
                static fn(array $m): string => array_key_exists($m[1], $escaped_values) && self::valueText($escaped_values[$m[1]]) !== '' ? $m[0] : '',
                $template
            );
        } while ($template !== $previous);

        // A newline ends a comment and starts a new command or here-document
        // line, which this scanner does not model.
        if (strpbrk($template, "\r\n") !== false) {
            return '';
        }

        $out = '';
        $len = strlen($template);
        $i   = 0;

        // quote: the quote this frame has open; quoteEmpty: nothing emitted since it
        // opened; kind: top, cmdsub ($(...)), backtick or param (${...})
        /** @var list<array{quote: string, quoteEmpty: bool, kind: string}> $stack */
        $stack = [['quote' => '', 'quoteEmpty' => false, 'kind' => 'top']];

        while ($i < $len) {
            $top        = count($stack) - 1;
            $frame      = $stack[$top];
            $quote      = $frame['quote'];
            $quoteEmpty = $frame['quoteEmpty'];
            $frameKind  = $frame['kind'];
            $ch         = $template[$i];

            if ($ch === '<' && preg_match('/\G<([A-Za-z0-9_]+)>/', $template, $m, 0, $i) === 1) {
                // The pre-pass left only tokens with a non-empty value. The shell
                // ends a backtick substitution at the next backtick even inside
                // quotes, so no value is safe there or inside ${...}.
                $kinds = array_column($stack, 'kind');

                if (in_array('param', $kinds, true) || in_array('backtick', $kinds, true)) {
                    return '';
                }

                $token_len  = strlen($m[0]);
                $value      = self::valueText($escaped_values[$m[1]] ?? '');
                $value_len  = strlen($value);
                $self_quote = $value_len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$value_len - 1] === $value[0];
                $next_quote = $quote;

                if (!$self_quote) {
                    $out .= $value;
                } elseif ($quote === '') {
                    // An odd run of backslashes would escape the value's opening
                    // quote and leave its closing quote unmatched.
                    $out = self::shedOddBackslash($out);

                    if (self::endsWithDollar($out)) {
                        return '';
                    }

                    $out .= $value;
                } elseif ($quoteEmpty && ($i + $token_len) < $len && $template[$i + $token_len] === $quote) {
                    $out = self::shedOddBackslash(substr($out, 0, -1));

                    if (self::endsWithDollar($out)) {
                        return '';
                    }

                    $out .= $value;
                    $i++;
                    $next_quote = '';
                } else {
                    // Inside double quotes a trailing odd backslash would escape
                    // the closing quote; inside single quotes it is literal text.
                    if ($quote === '"') {
                        $out = self::shedOddBackslash($out);
                    }

                    if (self::endsWithDollar($out)) {
                        return '';
                    }

                    $out .= $quote . $value . $quote;
                }

                $i += $token_len;
                $stack[$top] = ['quote' => $next_quote, 'quoteEmpty' => false, 'kind' => $frameKind];

                continue;
            }

            $kinds = array_column($stack, 'kind');

            // Inside $(...), backticks and ${...} a backslash can escape a
            // character that would otherwise end the frame, so fail closed.
            if ($ch === '\\' && count($stack) > 1) {
                return '';
            }

            // At the top level a # starting a word comments out the rest of the
            // line, quotes included, and << starts a here-document.
            if ($quote === '' && count($stack) === 1
                && (($ch === '#' && ($out === '' || strpbrk(substr($out, -1), " \t;&|()<>") !== false))
                    || ($ch === '<' && $i + 1 < $len && $template[$i + 1] === '<'))) {
                return '';
            }

            if ($quote === "'") {
                $next_quote = $ch === "'" ? '' : $quote;
                $out .= $ch;
                $stack[$top] = ['quote' => $next_quote, 'quoteEmpty' => false, 'kind' => $frameKind];
                $i++;

                continue;
            }

            if ($quote === '' && ($frameKind === 'cmdsub' || $frameKind === 'backtick')
                && ($ch === '(' || $ch === '#' || $ch === '<' || $ch === '>'
                    || (preg_match('/\Gcase(?=\s|$)/', $template, $unused, 0, $i) === 1
                        && ($i === 0 || strpos(" \t\r\n;|&(", $template[$i - 1]) !== false)))) {
                return '';
            }

            if ($ch === '$' && $i + 1 < $len && $template[$i + 1] === '(') {
                $out .= '$(';
                $i += 2;
                $stack[] = ['quote' => '', 'quoteEmpty' => false, 'kind' => 'cmdsub'];

                continue;
            }

            if ($quote === '' && $ch === '$' && $i + 1 < $len && ($template[$i + 1] === "'" || $template[$i + 1] === '"')) {
                return '';
            }

            if ($ch === '$' && $i + 1 < $len && $template[$i + 1] === '{') {
                $out .= '${';
                $i += 2;
                $stack[] = ['quote' => '', 'quoteEmpty' => false, 'kind' => 'param'];

                continue;
            }

            if ($ch === '}' && $quote === '' && $frameKind === 'param') {
                array_pop($stack);
                $out .= '}';
                $i++;

                continue;
            }

            if ($ch === ')' && $quote === '' && $frameKind === 'cmdsub') {
                array_pop($stack);
                $out .= ')';
                $i++;

                continue;
            }

            if ($ch === '`') {
                // Inside backticks a bare backtick always ends the outer one, so a
                // nested context cannot open another.
                if ($frameKind !== 'backtick' && in_array('backtick', $kinds, true)) {
                    return '';
                }

                // Only an unquoted backtick inside a backtick frame closes it.
                if ($frameKind === 'backtick' && $quote === '') {
                    array_pop($stack);
                } else {
                    $stack[] = ['quote' => '', 'quoteEmpty' => false, 'kind' => 'backtick'];
                }

                $out .= '`';
                $i++;

                continue;
            }

            if ($ch === '\\' && $i + 1 < $len) {
                $next = $template[$i + 1];

                // Pair the backslash only with a character whose meaning it changes,
                // so \<arg> still substitutes.
                if ($next === '"' || $next === "'" || $next === '\\' || $next === '$' || $next === '`') {
                    $out .= $ch . $next;
                    $i += 2;
                } else {
                    $out .= $ch;
                    $i++;
                }

                if ($quote === '"') {
                    $stack[$top] = ['quote' => $quote, 'quoteEmpty' => false, 'kind' => $frameKind];
                }

                continue;
            }

            if ($quote === '' && ($ch === '"' || $ch === "'")) {
                $stack[$top] = ['quote' => $ch, 'quoteEmpty' => true, 'kind' => $frameKind];
                $out .= $ch;
                $i++;

                continue;
            }

            if ($quote === '"' && $ch === '"') {
                $stack[$top] = ['quote' => '', 'quoteEmpty' => $quoteEmpty, 'kind' => $frameKind];
                $out .= $ch;
                $i++;

                continue;
            }

            $out .= $ch;
            $stack[$top] = ['quote' => $quote, 'quoteEmpty' => false, 'kind' => $frameKind];
            $i++;
        }

        return $out;
    }

    /** Drops the last backslash when the text ends in an odd run of them. */
    private static function shedOddBackslash(string $text): string
    {
        return (strlen($text) - strlen(rtrim($text, '\\'))) % 2 === 1 ? substr($text, 0, -1) : $text;
    }

    /** True when the text ends in a $ that no backslash escapes. */
    private static function endsWithDollar(string $text): bool
    {
        if (!str_ends_with($text, '$')) {
            return false;
        }

        $before = substr($text, 0, -1);

        return (strlen($before) - strlen(rtrim($before, '\\'))) % 2 === 0;
    }

    private static function valueText(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }
}
