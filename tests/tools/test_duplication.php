<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Exact clones of ten consecutive code lines, insensitive to indentation and comments.
// Compare token boundaries as well as contents so "a b" cannot match "ab".
$seen = [];
$duplicates = [];
$total = 0;
$files = explode("\0", trim((string) shell_exec("git ls-files -z --cached --others --exclude-standard -- 'tests/*.php'"), "\0"));
foreach ($files as $file) {
    if (!is_file($file) || str_starts_with($file, 'tests/vendor/')) {
        continue;
    }
    $lines = [];
    foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
        if ($token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG])) {
            continue;
        }
        foreach (explode("\n", $token->text) as $offset => $part) {
            if ($part !== '') {
                $number = $token->line + $offset;
                $lines[$number] = ($lines[$number] ?? '') . strlen($part) . ':' . $part;
            }
        }
    }
    $hashes = array_values(array_map(static fn(string $line): string => hash('sha256', $line, true), $lines));
    for ($start = 0; $start + 10 <= count($hashes); ++$start) {
        $key = hash('sha256', implode('', array_slice($hashes, $start, 10)), true);
        if (isset($seen[$key])) {
            for ($i = 0; $i < 10; ++$i) {
                $duplicates[$seen[$key] + $i] = true;
                $duplicates[$total + $start + $i] = true;
            }
        } else {
            $seen[$key] = $total + $start;
        }
    }
    $total += count($lines);
}
if ($total === 0) {
    throw new RuntimeException('Empty PHP test inventory');
}
print json_encode(['duplicated' => count($duplicates), 'lines' => $total], JSON_THROW_ON_ERROR) . "\n";
// Count a line once even when three or more files share a clone.
if (in_array('--check', $argv, true) && count($duplicates) * 259551 > 14978 * $total) {
    throw new RuntimeException('Duplicate share increased from the original main baseline.');
}
if (in_array('--target', $argv, true) && count($duplicates) * 100 >= 5 * $total) {
    throw new RuntimeException('Duplicate share must be below five percent.');
}
