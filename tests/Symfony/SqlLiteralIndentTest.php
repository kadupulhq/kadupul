<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SonarCloud php:S105 reports tab characters. The SQL strings in these files
 * were re-indented with spaces; this keeps new continuation lines from
 * reintroducing tabs inside a SQL literal. A tab inside a quoted SQL value is
 * data, so only line-leading tabs outside quotes are rejected.
 */
final class SqlLiteralIndentTest extends TestCase
{
    private const SQL = '/\b(SELECT|FROM|WHERE|JOIN|INNER|LEFT|ORDER BY|GROUP BY|VALUES|CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|ENGINE|NOT NULL|DEFAULT|LIMIT|UNION|HAVING|COLUMN|INDEX|TABLE|SET)\b|`/i';

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        $root = dirname(__DIR__, 2);
        $list = file($root . '/tests/Symfony/Fixtures/sql_literal_indent_files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($list);
        self::assertNotSame([], $list);
        foreach ($list as $file) {
            yield $file => [$root . '/' . $file];
        }
    }

    #[DataProvider('files')]
    public function testNoLeadingTabInsideSqlStringLiterals(string $path): void
    {
        $source = file_get_contents($path);
        self::assertNotFalse($source, $path);
        $checked = 0;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || preg_match(self::SQL, $token[1]) !== 1) {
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
                    self::assertDoesNotMatchRegularExpression('/^ *\t/', $lines[$i], $path . ': tab-indented SQL line ' . $lines[$i]);
                }
                $seen .= "\n" . $lines[$i];
            }
        }
        self::assertGreaterThan(0, $checked, $path . ' has no SQL literal; remove it from the list');
    }
}
