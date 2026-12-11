<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * db_qstr() escapes quotes, not LIKE metacharacters, so a filter of "%" matched
 * every row, and poller_automation.php concatenated a reverse-DNS name into a
 * LIKE clause. Upstream Cacti #7670. The Plugin Management list now filters
 * in PHP without SQL; PluginListTest covers its literal wildcard matching.
 */

namespace Kadupul\Tests\Security\LikeWildcardEscape;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

$root = dirname(__DIR__, 3);
$source = file_get_contents($root . '/lib/database.php');
if (!is_string($source)) {
    throw new \RuntimeException('Unable to read lib/database.php.');
}
eval('namespace ' . __NAMESPACE__ . '; ' . test_php_function_source($source, 'db_like_escape')); // nosemgrep: php.lang.security.eval-use.eval-use

test('db_like_escape makes wildcards and the escape character literal', function (string $input, string $expected) {
    expect(db_like_escape($input))->toBe($expected);
})->with([
    'percent' => ['%', '\\%'],
    'underscore' => ['a_b', 'a\\_b'],
    'backslash' => ['a\\b', 'a\\\\b'],
    'plain' => ['router-1', 'router-1'],
    'all three' => ['%_\\', '\\%\\_\\\\'],
]);

test('the discovery sysName check binds the reverse-DNS name as an escaped LIKE value', function () {
    $source = file_get_contents(dirname(__DIR__, 3) . '/poller_automation.php');

    expect($source)->toContain("hostname LIKE ?")
        ->and($source)->toContain("db_like_escape(\$hostname) . '%'")
        ->and($source)->not->toContain('hostname LIKE "');
});
