<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SqlLiteralIndent;

// SonarCloud php:S105 reports tab characters. The SQL strings in these files
// were re-indented with spaces; this keeps new continuation lines from
// reintroducing tabs inside a SQL literal. A tab inside a quoted SQL value is
// data, so only line-leading tabs outside quotes are rejected.

const SQL = '/\b(SELECT|FROM|WHERE|JOIN|INNER|LEFT|ORDER BY|GROUP BY|VALUES|CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|ENGINE|NOT NULL|DEFAULT|LIMIT|UNION|HAVING|COLUMN|INDEX|TABLE|SET)\b|`/i';

dataset('files', function (): iterable {
    $root = dirname(__DIR__, 2);
    $list = file($root . '/tests/Symfony/Fixtures/sql_literal_indent_files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    expect($list)->not->toBeFalse();
    expect($list)->not->toBe([]);
    foreach ($list as $file) {
        // Preserve the original dataset name when SQL moves out of the entry point.
        $source = $file === 'graph.php' ? 'src/Graphing/Infrastructure/Legacy/NativeGraphDetail.php' : $file;
        yield $file => [$root . '/' . $source];
    }
});

test('no leading tab inside sql string literals', function (string $path): void {
    $source = file_get_contents($path);
    expect($source)->not->toBeFalse($path);
    $checked = 0;
    foreach (token_get_all($source) as $token) {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || preg_match(SQL, $token[1]) !== 1) {
            continue;
        }
        $checked++;
        $delimiter = $token[1][0];
        $lines = explode("\n", $token[1]);
        $seen = $lines[0];
        for ($i = 1; $i < count($lines); $i++) {
            $quotes = $delimiter === "'"
                ? substr_count($seen, '"') + substr_count($seen, "\\'")
                : substr_count($seen, "'");
            if ($quotes % 2 === 0) {
                expect($lines[$i])->not->toMatch('/^ *\t/', $path . ': tab-indented SQL line ' . $lines[$i]);
            }
            $seen .= "\n" . $lines[$i];
        }
    }
    expect($checked)->toBeGreaterThan(0, $path . ' has no SQL literal; remove it from the list');
})->with('files');
