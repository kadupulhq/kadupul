<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BrowserAssetBoundary;

test('twig templates do not load remote browser assets', function (): void {
    $root = dirname(__DIR__, 2) . '/templates/';
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
    $patterns = [
        '/<script\b[^>]*\bsrc\s*=\s*["\']\s*(?:https?:)?\/\//i',
        '/<link\b[^>]*\bhref\s*=\s*["\']\s*(?:https?:)?\/\//i',
        '/<(?:img|iframe|audio|video|source|embed|object)\b[^>]*\b(?:src|srcset|poster|data)\s*=\s*["\']\s*(?:https?:)?\/\//i',
        '/(?:url\(|@import\s+(?:url\()?)\s*["\']?\s*(?:https?:)?\/\//i',
    ];
    $templates = 0;
    foreach ($files as $file) {
        if ($file->getExtension() !== 'twig') {
            continue;
        }
        ++$templates;
        $relative = substr($file->getPathname(), strlen($root));
        $source = file_get_contents($file->getPathname());
        foreach ($patterns as $pattern) {
            expect($source)->not->toMatch($pattern, $relative . ' loads a remote browser asset');
        }
    }
    expect($templates)->toBeGreaterThan(0);
});
