<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

test('RLIKE filters normalize the pattern before the database quotes it', function (string $pattern, string $expected): void {
    // Load the database helpers in isolation from suites that provide database doubles.
    $probe = <<<'CHILD'
        require $argv[1];
        $db = new PDO('sqlite::memory:');
        echo db_qstr_rlike(json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR), $db);
        CHILD;
    $result = test_php_run([PHP_BINARY, '-r', $probe, dirname(__DIR__, 2) . '/lib/database.php', json_encode($pattern, JSON_THROW_ON_ERROR)]);
    expect($result['status'])->toBe(0, $result['err'])
        ->and($result['err'])->toBe('')
        ->and($result['out'])->toBe("RLIKE '" . $expected . "'");
})->with([
    'alternation and braces' => ['ab|c{3}', 'abc3'],
    'embedded NUL' => ["abc\0def", 'abcdef'],
    'quote and anchors' => ["^O'Brien$", "^O''Brien$"],
    'byte limit' => [str_repeat('a', 255) . 'b', str_repeat('a', 255)],
]);
