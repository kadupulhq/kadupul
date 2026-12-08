<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * Reduces one log line as the log viewer marked it up (the escaped line, with
 * clog_regex_array links from core and plugins) to text and links, so the
 * template escapes every character itself and no markup passes through.
 * Links keep a relative or http(s) target; any other element keeps only its text.
 */
final class LogLineMarkup
{
    /** @return list<array{text: string, href: ?string}> */
    public static function segments(string $html): array
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"?><body><div>' . $html . '</div></body>', LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        // The HTML parser always builds the fixed wrapper before the line, so a
        // missing one means libxml itself failed; the view is then refused.
        $root = ($loaded ? $document->getElementsByTagName('div')->item(0) : null) ?? throw new \RuntimeException('A log line could not be read.');
        $segments = [];
        self::walk($root, $segments);

        return self::merge($segments);
    }

    /** @param list<array{text: string, href: ?string}> $segments */
    private static function walk(\DOMNode $node, array &$segments): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $segments[] = ['text' => $child->data, 'href' => null];
            } elseif ($child instanceof \DOMElement && strtolower($child->tagName) === 'a') {
                $href = self::href($child->getAttribute('href'));
                $segments[] = ['text' => $child->textContent, 'href' => $href];
            } elseif ($child instanceof \DOMElement && !in_array(strtolower($child->tagName), ['script', 'style', 'template'], true)) {
                self::walk($child, $segments);
            }
        }
    }

    private static function href(string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $href) === 1 || str_starts_with($href, '//')) {
            return null;
        }
        $scheme = parse_url($href, PHP_URL_SCHEME);

        return $scheme === null || $scheme === 'http' || $scheme === 'https' ? $href : null;
    }

    /**
     * @param list<array{text: string, href: ?string}> $segments
     * @return list<array{text: string, href: ?string}>
     */
    private static function merge(array $segments): array
    {
        $merged = [];
        foreach ($segments as $segment) {
            $last = array_key_last($merged);
            if ($segment['href'] === null && $last !== null && $merged[$last]['href'] === null) {
                $merged[$last]['text'] .= $segment['text'];
            } elseif ($segment['text'] !== '' || $segment['href'] !== null) {
                $merged[] = $segment;
            }
        }

        return $merged;
    }
}
