<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

test('filter form attributes preserve the supplied text without creating extra attributes', function (string $id, string $action): void {
    $program = <<<'PHP'
    [$root, $id, $action] = array_slice($argv, 1);
    require $root . '/tests/Helpers/PhpSource.php';
    require $root . '/lib/headers_secure.php';
    require $root . '/lib/html_filter.php';
    $html = file_get_contents($root . '/lib/html.php');
    foreach (['html_escape_charset', 'html_escape'] as $name) {
        eval(test_php_function_source($html, $name));
    }
    function __($value) { return $value; }
    function cacti_sizeof($value) { return count($value); }
    function html_start_box(...$args) {}
    function html_end_box(...$args) {}
    $filter = new CactiTableFilter('Fixture', $action, $id);
    $filter->set_filter_array(['rows' => []]);
    (new ReflectionMethod($filter, 'create_filter'))->invoke($filter);
    (new ReflectionMethod($filter, 'create_javascript'))->invoke($filter);
    PHP;
    $result = test_php_run([PHP_BINARY, '-d', 'default_charset=UTF-8', '-r', $program, '--', dirname(__DIR__, 2), $id, $action]);
    expect($result['status'])->toBe(0, $result['err'])->and($result['err'])->toBe('');
    $document = new DOMDocument();
    $document->loadHTML('<meta charset="UTF-8">' . $result['out']);
    $form = $document->getElementsByTagName('form')->item(0);
    expect($form->attributes->length)->toBe(2)
        ->and($form->getAttribute('id'))->toBe($id)
        ->and($form->getAttribute('action'))->toBe($action);
    $script = $document->getElementsByTagName('script')->item(0)->textContent;
    expect(preg_match('/getElementById\((.+?)\)\)\.on\(\'submit\'/', $script, $match))->toBe(1)
        ->and(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR))->toBe($id);
})->with([
    ['filters', 'devices.php'],
    ["site's", 'devices.php'],
    ['"group"', 'devices.php'],
    ['café & 地点', 'devices.php?view=all&site=Zürich'],
    ['filters', "devices.php?name=O'Reilly"],
]);
